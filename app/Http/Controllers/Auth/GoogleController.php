<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Models\AdminInvite;
use App\Models\User;
use App\Services\AdminInviteAcceptanceService;
use App\Services\BookingService;
use App\Support\EmailIdentity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\InvalidStateException;

/**
 * "Sign in with Google" — `users` table / `web` guard only.
 *
 * Browser redirect flow: /auth/google/redirect → Google → /auth/google/callback
 * → redirect to SPA with a one-time ticket → SPA POSTs /auth/google/exchange
 * (via same-origin proxy) to establish the session cookie.
 *
 * Exception: if this Google email has a pending staff invite, or already
 * belongs to an active admin, we hand the SPA an *admin* ticket
 * (/admin/auth/google/complete) so the person lands on the admin dashboard
 * instead of a guest account on the public site.
 */
class GoogleController extends Controller
{
    public function __construct(
        private readonly BookingService $bookings,
        private readonly AdminInviteAcceptanceService $inviteAcceptance,
    ) {}

    /**
     * Send the guest to Google's consent screen.
     */
    public function redirect(): mixed
    {
        return Socialite::driver('google')->redirect();
    }

    /**
     * Google sends the browser back here. We create/link the user, stash a
     * short-lived ticket, and redirect to the SPA to finish the session.
     */
    public function callback(Request $request): RedirectResponse|JsonResponse
    {
        $frontend = rtrim((string) config('app.frontend_url', env('FRONTEND_URL', 'http://localhost:9400')), '/');

        if ($request->missing('code')) {
            return redirect("{$frontend}/sign-in?error=google_code");
        }

        try {
            $googleUser = Socialite::driver('google')->user();
        } catch (InvalidStateException $e) {
            return redirect("{$frontend}/sign-in?error=google_state");
        } catch (\Throwable $e) {
            return redirect("{$frontend}/sign-in?error=google_failed");
        }

        $googleEmail = strtolower(trim((string) $googleUser->getEmail()));
        $verified = ($googleUser->user['email_verified'] ?? true) !== false;

        if ($googleEmail === '' || ! $verified) {
            return redirect("{$frontend}/sign-in?error=google_unverified");
        }

        // Existing Google-signed-in guest (or anyone using the public Google
        // button) who has a pending staff invite → promote to admin seats.
        $pendingInvite = AdminInvite::pending()
            ->latest('id')
            ->get()
            ->first(fn (AdminInvite $invite) => EmailIdentity::matches($invite->email, $googleEmail));

        if ($pendingInvite) {
            $admin = $this->inviteAcceptance->accept($pendingInvite, $googleEmail, [
                'googleId' => $googleUser->getId(),
                'name' => $googleUser->getName() ?: $googleUser->getNickname(),
            ]);

            return $this->redirectAdminTicket($frontend, $admin);
        }

        // Active staff who hit the public Google button must never become guests.
        $admin = $this->findActiveAdmin($googleUser->getId(), $googleEmail);
        if ($admin) {
            if (! $admin->google_id) {
                $admin->forceFill(['google_id' => $googleUser->getId()])->save();
            }

            return $this->redirectAdminTicket($frontend, $admin);
        }

        $user = User::where('google_id', $googleUser->getId())->first();

        if (! $user) {
            $user = User::whereRaw('LOWER(email) = ?', [$googleEmail])->first();

            if ($user) {
                $user->forceFill(['google_id' => $googleUser->getId()])->save();
            } else {
                $user = User::create([
                    'name' => $googleUser->getName() ?: $googleUser->getNickname() ?: 'Google User',
                    'email' => $googleEmail,
                    'google_id' => $googleUser->getId(),
                    'password' => null,
                    'role' => 'guest',
                    'status' => 'active',
                    'email_verified_at' => now(),
                ]);
            }
        }

        if (! $user->isActive()) {
            return redirect("{$frontend}/sign-in?error=inactive");
        }

        $this->bookings->claimForUser($user);

        $ticket = Str::random(64);
        Cache::put($this->ticketKey($ticket), $user->id, now()->addMinutes(2));

        return redirect("{$frontend}/auth/google/complete?ticket={$ticket}");
    }

    /**
     * SPA exchanges the one-time ticket for a web-guard session cookie
     * (works through the Vite /engine proxy on localhost).
     */
    public function exchange(Request $request): JsonResponse
    {
        $data = $request->validate([
            'ticket' => ['required', 'string', 'min:20', 'max:128'],
        ]);

        $userId = Cache::pull($this->ticketKey($data['ticket']));

        if (! $userId) {
            return response()->json([
                'statusCode' => 419,
                'message' => 'Google sign-in expired. Please try again.',
                'error' => 'Page Expired',
            ], 419);
        }

        $user = User::query()->find($userId);

        if (! $user || ! $user->isActive()) {
            return response()->json([
                'statusCode' => 403,
                'message' => 'This account is not active.',
                'error' => 'Forbidden',
            ], 403);
        }

        Auth::guard('web')->login($user, remember: true);
        $request->session()->regenerate();
        $this->bookings->claimForUser($user);

        return response()->json(['user' => $user]);
    }

    private function findActiveAdmin(string $googleId, string $email): ?Admin
    {
        $admin = Admin::where('google_id', $googleId)->first();
        if ($admin?->isActive()) {
            return $admin;
        }

        $byEmail = Admin::whereRaw('LOWER(email) = ?', [strtolower(trim($email))])->first();
        if ($byEmail?->isActive()) {
            return $byEmail;
        }

        if (! str_ends_with(EmailIdentity::normalize($email), '@gmail.com')) {
            return null;
        }

        return Admin::query()
            ->where('status', 'active')
            ->where(function ($query) {
                $query->whereRaw("LOWER(email) LIKE '%@gmail.com'")
                    ->orWhereRaw("LOWER(email) LIKE '%@googlemail.com'");
            })
            ->get()
            ->first(fn (Admin $candidate) => EmailIdentity::matches($candidate->email, $email));
    }

    private function redirectAdminTicket(string $frontend, Admin $admin): RedirectResponse
    {
        $ticket = Str::random(64);
        Cache::put($this->adminTicketKey($ticket), $admin->id, now()->addMinutes(2));

        return redirect("{$frontend}/admin/auth/google/complete?ticket={$ticket}");
    }

    private function ticketKey(string $ticket): string
    {
        return "google_login_ticket:{$ticket}";
    }

    private function adminTicketKey(string $ticket): string
    {
        return "admin_google_login_ticket:{$ticket}";
    }
}
