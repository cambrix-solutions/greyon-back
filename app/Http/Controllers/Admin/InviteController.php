<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Concerns\BuildsAdminAuthResponse;
use App\Http\Controllers\Controller;
use App\Mail\AdminInviteMail;
use App\Models\Admin;
use App\Models\AdminInvite;
use App\Models\Package;
use App\Services\SeatAssignmentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * People -> Add person. Two modes on the same endpoint:
 *
 *  (a) mode=invite (default): invite by email / Google. Creates a pending
 *      AdminInvite and emails the accept link (synchronous; see AdminInviteMail).
 *  (b) mode=create: create the admin account now with name/email/password and
 *      seats so they can sign in at /admin/login immediately.
 *
 * Seat rules match People/Team (SeatAssignmentService). Direct create is also
 * available at POST /admin/team (same payload shape minus mode).
 */
class InviteController extends Controller
{
    use BuildsAdminAuthResponse;

    private const PACKAGE_EAGER_LOAD = ['packages.roles', 'packages.features', 'packages.permissions'];

    public function __construct(private readonly SeatAssignmentService $seats) {}

    public function index(): JsonResponse
    {
        $invites = AdminInvite::with('inviter')->latest()->limit(200)->get();

        return response()->json(['invites' => $invites->map(fn (AdminInvite $i) => $this->present($i))]);
    }

    public function store(Request $request): JsonResponse
    {
        $actor = $request->user('admin');
        $data = $this->validated($request);
        $mode = $data['mode'] ?? 'invite';

        if (Admin::whereRaw('LOWER(email) = ?', [strtolower($data['email'])])->exists()) {
            throw ValidationException::withMessages(['email' => 'This person already has an account. Edit them in People instead.']);
        }

        $this->seats->assertWithinCreateLimit($actor);
        $packageSync = $this->seats->resolve($data['packages'], $actor);

        if ($mode === 'create') {
            return $this->createAccount($actor, $data, $packageSync);
        }

        return $this->createInvite($actor, $data);
    }

    /** New link + new expiry; the old link stops working. */
    public function resend(Request $request, int $id): JsonResponse
    {
        $invite = $this->findOpen($id);
        [$plain, $hash] = AdminInvite::newToken();

        $invite->update(['token_hash' => $hash, 'expires_at' => now()->addDays(AdminInvite::TTL_DAYS), 'revoked_at' => null]);

        return response()->json($this->withLink($invite, $plain, $request->user('admin')));
    }

    public function destroy(int $id): JsonResponse
    {
        $invite = $this->findOpen($id);
        $invite->update(['revoked_at' => now()]);

        return response()->json(['invite' => $this->present($invite->fresh('inviter'))]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<int, array{location_ids: ?list<int>, hotel_ids: ?list<int>}>  $packageSync
     */
    private function createAccount(Admin $actor, array $data, array $packageSync): JsonResponse
    {
        $admin = Admin::create([
            'name' => $data['name'],
            'email' => strtolower($data['email']),
            'password' => Hash::make($data['password']),
            'status' => 'active',
            'created_by_admin_id' => $actor->id,
        ]);
        $admin->forceFill(['email_verified_at' => now()])->save();
        $admin->packages()->sync($packageSync);

        return response()->json([
            'mode' => 'create',
            ...$this->adminAuthPayload($admin->load(self::PACKAGE_EAGER_LOAD)),
        ], 201);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function createInvite(Admin $actor, array $data): JsonResponse
    {
        // One live invite per email: a new one replaces any pending one.
        AdminInvite::pending()->whereRaw('LOWER(email) = ?', [strtolower($data['email'])])
            ->update(['revoked_at' => now()]);

        [$plain, $hash] = AdminInvite::newToken();

        $invite = AdminInvite::create([
            'email' => strtolower($data['email']),
            'name' => $data['name'] ?? null,
            'token_hash' => $hash,
            'packages' => $this->normalise($data['packages']),
            'invited_by_admin_id' => $actor->id,
            'expires_at' => now()->addDays(AdminInvite::TTL_DAYS),
        ]);

        return response()->json([
            'mode' => 'invite',
            ...$this->withLink($invite, $plain, $actor),
        ], 201);
    }

    private function findOpen(int $id): AdminInvite
    {
        $invite = AdminInvite::find($id);

        if (! $invite) {
            throw new HttpException(404, 'Invite not found.');
        }

        if ($invite->accepted_at !== null) {
            throw new HttpException(400, 'This invite was already accepted.');
        }

        return $invite;
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request): array
    {
        return $request->validate([
            'mode' => ['sometimes', Rule::in(['invite', 'create'])],
            'email' => ['required', 'email', 'max:255'],
            'name' => [
                Rule::requiredIf(fn () => ($request->input('mode') ?? 'invite') === 'create'),
                'nullable',
                'string',
                'max:255',
            ],
            'password' => [
                Rule::requiredIf(fn () => ($request->input('mode') ?? 'invite') === 'create'),
                'nullable',
                'string',
                'min:8',
            ],
            'packages' => ['required', 'array', 'min:1'],
            'packages.*.packageId' => ['required', 'integer'],
            'packages.*.locationIds' => ['array'],
            'packages.*.locationIds.*' => ['integer'],
            'packages.*.hotelIds' => ['array'],
            'packages.*.hotelIds.*' => ['integer'],
        ]);
    }

    /**
     * @param  list<array<string, mixed>>  $entries
     * @return list<array{packageId: int, locationIds: list<int>, hotelIds: list<int>}>
     */
    private function normalise(array $entries): array
    {
        return array_map(fn (array $e) => [
            'packageId' => (int) $e['packageId'],
            'locationIds' => array_values(array_unique(array_map('intval', $e['locationIds'] ?? []))),
            'hotelIds' => array_values(array_unique(array_map('intval', $e['hotelIds'] ?? []))),
        ], $entries);
    }

    /**
     * Create/resend response: invite + one-time link + whether mail went out.
     * Sending is synchronous (AdminInviteMail is not ShouldQueue) so a missing
     * queue worker cannot strand the email. The link is still returned so the
     * admin can copy it when mail is misconfigured.
     *
     * @return array<string, mixed>
     */
    private function withLink(AdminInvite $invite, string $plain, Admin $actor): array
    {
        $frontend = rtrim((string) config('app.frontend_url', env('FRONTEND_URL', 'http://localhost:9400')), '/');
        $url = "{$frontend}/admin/accept-invite?token={$plain}";

        $emailSent = true;
        try {
            // send() / sendNow — never queue. Prefer real SMTP via MAIL_* env.
            Mail::to($invite->email)->send(new AdminInviteMail($invite, $actor, $url));
        } catch (\Throwable $e) {
            report($e);
            $emailSent = false;
        }

        return [
            'invite' => $this->present($invite->loadMissing('inviter')),
            'inviteUrl' => $url,
            'emailSent' => $emailSent,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function present(AdminInvite $invite): array
    {
        $names = Package::whereIn('id', array_column($invite->packages, 'packageId'))->pluck('name', 'id');

        return [
            'id' => $invite->id,
            'email' => $invite->email,
            'name' => $invite->name,
            'status' => $invite->status(),
            'expiresAt' => $invite->expires_at?->toIso8601String(),
            'acceptedAt' => $invite->accepted_at?->toIso8601String(),
            'invitedBy' => $invite->inviter?->name,
            'packages' => collect($invite->packages)->map(fn ($p) => [
                'packageId' => $p['packageId'],
                'name' => $names[$p['packageId']] ?? null,
                'locationIds' => $p['locationIds'] ?? [],
                'hotelIds' => $p['hotelIds'] ?? [],
            ])->values(),
        ];
    }
}
