<?php

namespace Tests\Feature;

use App\Mail\AdminInviteMail;
use App\Models\Admin;
use App\Models\AdminInvite;
use App\Models\Feature;
use App\Models\Hotel;
use App\Models\Location;
use App\Models\Package;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Laravel\Socialite\Contracts\Provider;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialUser;
use Tests\TestCase;

class AdminInviteTest extends TestCase
{
    private const JSON = ['Accept' => 'application/json'];

    // Full migration set is MySQL-only; build just the tables this feature touches.
    protected function setUp(): void
    {
        parent::setUp();

        // users migration's follow-up uses MySQL MODIFY; build a sqlite-safe
        // users table here so guest-Google + pending-invite can be tested.
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password')->nullable();
            $table->string('google_id')->nullable()->unique();
            $table->enum('role', ['guest', 'manager'])->default('guest');
            $table->string('phone')->nullable();
            $table->enum('status', ['active', 'inactive', 'suspended'])->default('active');
            $table->timestamp('email_verified_at')->nullable();
            $table->rememberToken();
            $table->timestamps();
        });

        foreach ([
            '0001_01_01_000003_create_admins_table',
            '2026_09_23_000001_add_created_by_admin_id_to_admins_table',
            '2026_11_15_000400_add_google_id_to_admins_table',
            '2026_09_14_000003_create_roles_table',
            '2026_09_14_000004_create_features_table',
            '2026_09_14_000005_create_packages_table',
            '2026_09_14_000006_create_package_role_table',
            '2026_09_14_000007_create_package_feature_table',
            '2026_11_20_000400_add_actions_to_package_feature_table',
            '2026_09_14_000008_create_admin_package_table',
            '2026_09_16_000001_create_package_limits_table',
            '2026_09_16_000003_create_permissions_table',
            '2026_09_16_000004_create_package_permission_table',
            '2026_11_15_000300_create_admin_invites_table',
        ] as $file) {
            (require database_path("migrations/$file.php"))->up();
        }

        Role::create(['name' => 'admin', 'is_global' => true, 'scope' => 'none']);
        Role::create(['name' => 'manager', 'is_global' => false, 'scope' => 'location']);
        Role::create(['name' => 'hotel_admin', 'is_global' => false, 'scope' => 'hotel']);
        Feature::create(['key' => 'users', 'label' => 'People', 'category' => 'admin', 'sort_order' => 0]);
        Feature::create(['key' => 'bookings', 'label' => 'Bookings', 'category' => 'admin', 'sort_order' => 1]);

        config(['app.frontend_url' => 'https://spa.test']);
    }

    private function orgAdmin(): Admin
    {
        $package = Package::create(['name' => 'Org admin', 'is_system' => true]);
        $package->roles()->sync([Role::where('name', 'admin')->value('id')]);
        $package->features()->sync(Feature::where('key', 'users')->pluck('id'));

        $admin = Admin::factory()->create();
        $admin->packages()->sync([$package->id => ['location_ids' => null, 'hotel_ids' => null]]);

        return $admin;
    }

    private function seat(): Package
    {
        $seat = Package::create(['name' => 'Front desk', 'is_system' => false]);
        $seat->roles()->sync([Role::where('name', 'hotel_admin')->value('id')]);
        $seat->features()->sync(Feature::where('key', 'bookings')->pluck('id'));

        return $seat;
    }

    private function managerSeat(): Package
    {
        $seat = Package::create(['name' => 'Manager', 'is_system' => true]);
        $seat->roles()->sync([Role::where('name', 'manager')->value('id')]);
        $seat->features()->sync(Feature::where('key', 'bookings')->pluck('id'));
        // Production Manager seats: locations=0 means "cannot create
        // destinations", not "cannot be assigned to any".
        $seat->limits()->create(['resource_key' => 'locations', 'max_count' => 0]);
        $seat->limits()->create(['resource_key' => 'hotels_per_location', 'max_count' => null]);

        return $seat;
    }

    private function invitePayload(Package $seat, array $over = []): array
    {
        return array_merge([
            'email' => 'Dara@Example.com',
            'name' => 'Dara',
            'packages' => [['packageId' => $seat->id, 'hotelIds' => [7]]],
        ], $over);
    }

    private function fakeGoogle(string $email, string $id = 'g-1', bool $verified = true): void
    {
        $user = (new SocialUser)->map(['id' => $id, 'name' => 'Dara G', 'email' => $email]);
        $user->user = ['email_verified' => $verified];

        $provider = \Mockery::mock(Provider::class);
        $provider->shouldReceive('user')->andReturn($user);
        $provider->shouldReceive('redirect')->andReturn(redirect('https://accounts.google.com'));
        Socialite::shouldReceive('driver')->with('google')->andReturn($provider);
    }

    public function test_admin_creates_an_invite_and_gets_a_link(): void
    {
        Mail::fake();
        $seat = $this->seat();

        $response = $this->actingAs($this->orgAdmin(), 'admin')
            ->postJson('/admin/invites', $this->invitePayload($seat), self::JSON)
            ->assertCreated()
            ->assertJsonPath('mode', 'invite')
            ->assertJsonPath('invite.email', 'dara@example.com')
            ->assertJsonPath('invite.status', 'pending')
            ->assertJsonPath('emailSent', true);

        $this->assertStringStartsWith('https://spa.test/admin/accept-invite?token=', $response->json('inviteUrl'));
        $token = substr($response->json('inviteUrl'), strlen('https://spa.test/admin/accept-invite?token='));

        // only the hash is stored
        $this->assertDatabaseMissing('admin_invites', ['token_hash' => $token]);
        $this->assertNotNull(AdminInvite::findByToken($token));

        Mail::assertSent(AdminInviteMail::class, function (AdminInviteMail $mail) {
            return $mail->hasTo('dara@example.com');
        });
    }

    public function test_invite_email_renders_branded_html_and_plain_text(): void
    {
        foreach ([
            '2026_09_15_000001_create_locations_table',
            '2026_09_15_000002_create_hotels_table',
        ] as $file) {
            (require database_path("migrations/$file.php"))->up();
        }

        $location = Location::create(['name' => 'Phnom Penh', 'slug' => 'phnom-penh', 'status' => 'published']);
        $hotel = Hotel::create([
            'location_id' => $location->id,
            'name' => 'Greyon Hotel & Serviced Apartment',
            'slug' => 'greyon-pp',
            'status' => 'published',
        ]);

        $admin = $this->orgAdmin();
        $admin->forceFill(['name' => 'Sophea Chan'])->save();
        $seat = $this->seat();

        [$plain, $hash] = AdminInvite::newToken();
        $invite = AdminInvite::create([
            'email' => 'dara@example.com',
            'name' => 'Dara',
            'token_hash' => $hash,
            'packages' => [['packageId' => $seat->id, 'locationIds' => [$location->id], 'hotelIds' => [$hotel->id]]],
            'invited_by_admin_id' => $admin->id,
            'expires_at' => now()->addDays(AdminInvite::TTL_DAYS),
        ]);

        $url = 'https://spa.test/admin/accept-invite?token='.$plain;
        $mail = new AdminInviteMail($invite, $admin, $url);
        $html = $mail->render();
        $text = view('emails.admin-invite-text', $mail->viewData())->render();

        $this->assertSame("You're invited to the Greyon admin panel", $mail->envelope()->subject);
        $this->assertStringContainsString('GREYON', $html);
        $this->assertStringContainsString("You're invited", $html);
        $this->assertStringContainsString('Sophea Chan invited you to the Greyon admin panel.', $html);
        $this->assertStringContainsString('Hello Dara,', $html);
        $this->assertStringContainsString('Front desk', $html);
        $this->assertStringContainsString('Phnom Penh', $html);
        $this->assertStringContainsString('Greyon Hotel &amp; Serviced Apartment', $html);
        $this->assertStringContainsString('Accept invitation', $html);
        $this->assertStringContainsString($url, $html);
        $this->assertStringContainsString('dara@example.com', $html);
        $this->assertStringContainsString('works once', $html);
        $this->assertStringContainsString($invite->expires_at->timezone(config('app.timezone'))->format('j F Y'), $html);
        $this->assertStringContainsString('no-reply', $html);
        $this->assertStringContainsString("If you didn't expect this invitation, you can ignore it.", $html);
        $this->assertStringNotContainsString('lorem', strtolower($html));

        $this->assertStringContainsString('Sophea Chan invited you to the Greyon admin panel.', $text);
        $this->assertStringContainsString('Seat: Front desk', $text);
        $this->assertStringContainsString('Destination: Phnom Penh', $text);
        $this->assertStringContainsString('Hotel: Greyon Hotel & Serviced Apartment', $text);
        $this->assertStringNotContainsString('&amp;', $text);
        $this->assertStringContainsString($url, $text);
        $this->assertStringContainsString('dara@example.com', $text);
        $this->assertStringContainsString('works once', $text);
    }

    public function test_invite_email_falls_back_when_the_inviter_has_no_name(): void
    {
        $admin = $this->orgAdmin();
        $admin->forceFill(['name' => ''])->save();
        $seat = $this->seat();

        $invite = AdminInvite::create([
            'email' => 'dara@example.com',
            'name' => null,
            'token_hash' => AdminInvite::newToken()[1],
            'packages' => [['packageId' => $seat->id, 'hotelIds' => [7]]],
            'invited_by_admin_id' => $admin->id,
            'expires_at' => now()->addDays(AdminInvite::TTL_DAYS),
        ]);

        $html = (new AdminInviteMail($invite, $admin->fresh(), 'https://spa.test/admin/accept-invite?token=abc'))->render();

        $this->assertStringContainsString('You were invited to the Greyon admin panel.', $html);
        $this->assertStringNotContainsString('Hello ', $html);
        $this->assertStringContainsString('Front desk', $html);
    }

    public function test_create_mode_makes_a_login_ready_admin(): void
    {
        Mail::fake();
        $seat = $this->seat();

        $response = $this->actingAs($this->orgAdmin(), 'admin')
            ->postJson('/admin/invites', $this->invitePayload($seat, [
                'mode' => 'create',
                'password' => 'secret-pass',
            ]), self::JSON)
            ->assertCreated()
            ->assertJsonPath('mode', 'create')
            ->assertJsonPath('admin.email', 'dara@example.com')
            ->assertJsonPath('redirectTo', '/admin')
            ->assertJsonPath('access.roles.0', 'hotel_admin');

        Mail::assertNothingSent();

        $admin = Admin::where('email', 'dara@example.com')->first();
        $this->assertNotNull($admin);
        $this->assertSame([$seat->id], $admin->packages()->pluck('packages.id')->all());
        $this->assertSame([7], $admin->packages->first()->pivot->hotel_ids);

        Auth::guard('admin')->logout();

        $this->postJson('/admin/login', [
            'email' => 'dara@example.com',
            'password' => 'secret-pass',
        ], self::JSON)
            ->assertOk()
            ->assertJsonPath('redirectTo', '/admin')
            ->assertJsonPath('access.roles.0', 'hotel_admin');
    }

    public function test_manager_with_locations_create_cap_zero_can_be_invited_to_a_destination(): void
    {
        Mail::fake();
        $seat = $this->managerSeat();

        $this->actingAs($this->orgAdmin(), 'admin')
            ->postJson('/admin/invites', $this->invitePayload($seat, [
                'packages' => [['packageId' => $seat->id, 'locationIds' => [3], 'hotelIds' => [7]]],
            ]), self::JSON)
            ->assertCreated()
            ->assertJsonPath('mode', 'invite')
            ->assertJsonPath('invite.email', 'dara@example.com');

        $invite = AdminInvite::where('email', 'dara@example.com')->first();
        $this->assertSame([['packageId' => $seat->id, 'locationIds' => [3], 'hotelIds' => [7]]], $invite->packages);
    }

    public function test_manager_with_locations_create_cap_zero_can_be_created_scoped_to_a_destination(): void
    {
        Mail::fake();
        $seat = $this->managerSeat();

        $this->actingAs($this->orgAdmin(), 'admin')
            ->postJson('/admin/invites', $this->invitePayload($seat, [
                'mode' => 'create',
                'password' => 'secret-pass',
                'packages' => [['packageId' => $seat->id, 'locationIds' => [3], 'hotelIds' => [7]]],
            ]), self::JSON)
            ->assertCreated()
            ->assertJsonPath('mode', 'create')
            ->assertJsonPath('access.roles.0', 'manager')
            ->assertJsonPath('admin.packages.0.locationIds', [3])
            ->assertJsonPath('admin.packages.0.hotelIds', [7]);

        $admin = Admin::where('email', 'dara@example.com')->first();
        $this->assertNotNull($admin);
        $this->assertSame([3], $admin->packages->first()->pivot->location_ids);
        $this->assertSame([7], $admin->packages->first()->pivot->hotel_ids);
    }

    public function test_create_mode_requires_password_and_name(): void
    {
        $seat = $this->seat();

        $this->actingAs($this->orgAdmin(), 'admin')
            ->postJson('/admin/invites', [
                'mode' => 'create',
                'email' => 'dara@example.com',
                'packages' => [['packageId' => $seat->id, 'hotelIds' => [7]]],
            ], self::JSON)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['password', 'name']);
    }

    public function test_invite_needs_a_scope_for_a_scoped_seat(): void
    {
        $seat = $this->seat();

        $this->actingAs($this->orgAdmin(), 'admin')
            ->postJson('/admin/invites', $this->invitePayload($seat, ['packages' => [['packageId' => $seat->id]]]), self::JSON)
            ->assertStatus(422);
    }

    public function test_a_custom_role_takes_destinations_or_hotels_but_needs_one(): void
    {
        $seat = Package::create(['name' => 'Night desk', 'is_system' => false]);
        $seat->roles()->sync(Role::whereIn('name', ['manager', 'hotel_admin'])->pluck('id'));
        $seat->features()->sync(Feature::where('key', 'bookings')->pluck('id'));

        $this->actingAs($this->orgAdmin(), 'admin');

        $this->postJson('/admin/invites', $this->invitePayload($seat, ['packages' => [['packageId' => $seat->id]]]), self::JSON)
            ->assertStatus(422);

        $this->postJson('/admin/invites', $this->invitePayload($seat, ['packages' => [['packageId' => $seat->id, 'locationIds' => [3]]]]), self::JSON)
            ->assertCreated();

        $this->postJson('/admin/invites', $this->invitePayload($seat, ['packages' => [['packageId' => $seat->id, 'hotelIds' => [7]]]]), self::JSON)
            ->assertCreated();
    }

    public function test_cannot_invite_someone_who_already_has_an_account(): void
    {
        $admin = $this->orgAdmin();
        Admin::factory()->create(['email' => 'dara@example.com']);

        $this->actingAs($admin, 'admin')
            ->postJson('/admin/invites', $this->invitePayload($this->seat()), self::JSON)
            ->assertStatus(422)
            ->assertJsonValidationErrors('email');
    }

    public function test_new_invite_replaces_the_pending_one_and_revoke_works(): void
    {
        $admin = $this->orgAdmin();
        $seat = $this->seat();
        $this->actingAs($admin, 'admin');

        $first = $this->postJson('/admin/invites', $this->invitePayload($seat), self::JSON)->json('invite.id');
        $second = $this->postJson('/admin/invites', $this->invitePayload($seat), self::JSON)->json('invite.id');

        $this->assertSame('revoked', AdminInvite::find($first)->status());
        $this->assertSame('pending', AdminInvite::find($second)->status());

        $this->deleteJson("/admin/invites/{$second}", [], self::JSON)->assertOk()->assertJsonPath('invite.status', 'revoked');
    }

    public function test_preview_shows_a_valid_invite_and_hides_a_bad_one(): void
    {
        $this->actingAs($this->orgAdmin(), 'admin');
        $url = $this->postJson('/admin/invites', $this->invitePayload($this->seat()), self::JSON)->json('inviteUrl');
        $token = substr($url, strpos($url, 'token=') + 6);

        $this->getJson("/admin/invites/{$token}/preview", self::JSON)->assertOk()->assertJsonPath('valid', true)->assertJsonPath('email', 'dara@example.com');
        $this->getJson('/admin/invites/not-a-real-token/preview', self::JSON)->assertNotFound()->assertJsonPath('valid', false);
    }

    public function test_google_callback_creates_the_admin_with_the_invited_seat(): void
    {
        $this->actingAs($this->orgAdmin(), 'admin');
        $seat = $this->seat();
        $url = $this->postJson('/admin/invites', $this->invitePayload($seat), self::JSON)->json('inviteUrl');
        $token = substr($url, strpos($url, 'token=') + 6);

        $this->fakeGoogle('dara@example.com');

        $response = $this->withSession(['admin_google_invite' => $token])->get('/admin/auth/google/callback?code=abc');

        $response->assertRedirectContains('https://spa.test/admin/auth/google/complete?ticket=');

        $admin = Admin::where('email', 'dara@example.com')->first();
        $this->assertNotNull($admin);
        $this->assertSame('g-1', $admin->google_id);
        $this->assertSame('active', $admin->status);
        $this->assertSame([$seat->id], $admin->packages()->pluck('packages.id')->all());
        $this->assertSame([7], $admin->packages->first()->pivot->hotel_ids);
        $this->assertSame('accepted', AdminInvite::findByToken($token)->status());
    }

    public function test_google_exchange_returns_roles_and_redirect_hint(): void
    {
        $this->actingAs($this->orgAdmin(), 'admin');
        $seat = $this->managerSeat();
        $url = $this->postJson('/admin/invites', $this->invitePayload($seat, [
            'packages' => [['packageId' => $seat->id, 'locationIds' => [2]]],
        ]), self::JSON)->json('inviteUrl');
        $token = substr($url, strpos($url, 'token=') + 6);

        $this->fakeGoogle('dara@example.com');
        $redirect = $this->withSession(['admin_google_invite' => $token])
            ->get('/admin/auth/google/callback?code=abc')
            ->headers->get('Location');

        $ticket = substr($redirect, strpos($redirect, 'ticket=') + 7);

        $this->postJson('/admin/auth/google/exchange', ['ticket' => $ticket], self::JSON)
            ->assertOk()
            ->assertJsonPath('redirectTo', '/admin')
            ->assertJsonPath('access.roles.0', 'manager')
            ->assertJsonPath('admin.packages.0.locationIds', [2]);

        $admin = Admin::where('email', 'dara@example.com')->first();
        $this->assertSame([2], $admin->packages->first()->pivot->location_ids);
    }

    public function test_existing_admin_accepting_invite_gets_the_seat(): void
    {
        $this->actingAs($this->orgAdmin(), 'admin');
        $seat = $this->seat();
        $existing = Admin::factory()->create(['email' => 'dara@example.com', 'google_id' => null]);

        $url = $this->postJson('/admin/invites', $this->invitePayload($seat), self::JSON);
        // Can't invite existing — so seed the invite row directly for this case.
        $this->assertTrue($url->status() === 422);

        [$plain, $hash] = AdminInvite::newToken();
        $invite = AdminInvite::create([
            'email' => 'dara@example.com',
            'name' => 'Dara',
            'token_hash' => $hash,
            'packages' => [['packageId' => $seat->id, 'locationIds' => [], 'hotelIds' => [7]]],
            'invited_by_admin_id' => $this->orgAdmin()->id,
            'expires_at' => now()->addDay(),
        ]);

        $this->fakeGoogle('dara@example.com', 'g-existing');
        $this->withSession(['admin_google_invite' => $plain])->get('/admin/auth/google/callback?code=abc')
            ->assertRedirectContains('/admin/auth/google/complete?ticket=');

        $existing->refresh();
        $this->assertSame('g-existing', $existing->google_id);
        $this->assertSame([$seat->id], $existing->packages()->pluck('packages.id')->all());
        $this->assertSame('accepted', $invite->fresh()->status());
    }

    public function test_guest_google_with_pending_invite_lands_on_admin_complete(): void
    {
        $this->actingAs($this->orgAdmin(), 'admin');
        $seat = $this->seat();
        $this->postJson('/admin/invites', $this->invitePayload($seat), self::JSON)->assertCreated();

        // Pre-existing guest Google user (public site).
        User::factory()->create([
            'email' => 'dara@example.com',
            'google_id' => 'g-guest',
            'role' => 'guest',
        ]);

        $this->fakeGoogle('dara@example.com', 'g-guest');

        $this->get('/auth/google/callback?code=abc')
            ->assertRedirectContains('https://spa.test/admin/auth/google/complete?ticket=');

        $admin = Admin::where('email', 'dara@example.com')->first();
        $this->assertNotNull($admin);
        $this->assertSame([$seat->id], $admin->packages()->pluck('packages.id')->all());
        $this->assertSame('accepted', AdminInvite::where('email', 'dara@example.com')->latest('id')->first()->status());
    }

    public function test_google_email_must_match_the_invite(): void
    {
        $this->actingAs($this->orgAdmin(), 'admin');
        $url = $this->postJson('/admin/invites', $this->invitePayload($this->seat()), self::JSON)->json('inviteUrl');
        $token = substr($url, strpos($url, 'token=') + 6);

        $this->fakeGoogle('someone-else@example.com');

        $this->withSession(['admin_google_invite' => $token])->get('/admin/auth/google/callback?code=abc')
            ->assertRedirectContains('/admin/accept-invite?token='.urlencode($token).'&error=invite_email_mismatch');

        $this->assertDatabaseMissing('admins', ['email' => 'someone-else@example.com']);
        $this->assertSame('pending', AdminInvite::findByToken($token)->status());
    }

    public function test_gmail_alias_invite_accepted_via_primary_address(): void
    {
        $this->actingAs($this->orgAdmin(), 'admin');
        $seat = $this->seat();
        $url = $this->postJson('/admin/invites', $this->invitePayload($seat, [
            'email' => 'rernvirak5+greyon-prod@gmail.com',
        ]), self::JSON)->json('inviteUrl');
        $token = substr($url, strpos($url, 'token=') + 6);

        $this->fakeGoogle('rernvirak5@gmail.com', 'g-alias');

        $this->withSession(['admin_google_invite' => $token])->get('/admin/auth/google/callback?code=abc')
            ->assertRedirectContains('https://spa.test/admin/auth/google/complete?ticket=');

        $admin = Admin::where('email', 'rernvirak5@gmail.com')->first();
        $this->assertNotNull($admin);
        $this->assertSame('g-alias', $admin->google_id);
        $this->assertSame([$seat->id], $admin->packages()->pluck('packages.id')->all());
        $this->assertSame('accepted', AdminInvite::findByToken($token)->status());
    }

    public function test_gmail_dotted_variant_matches_invite(): void
    {
        $this->actingAs($this->orgAdmin(), 'admin');
        $seat = $this->seat();
        $url = $this->postJson('/admin/invites', $this->invitePayload($seat, [
            'email' => 'rer.n.virak5@gmail.com',
        ]), self::JSON)->json('inviteUrl');
        $token = substr($url, strpos($url, 'token=') + 6);

        $this->fakeGoogle('rernvirak5@gmail.com', 'g-dots');

        $this->withSession(['admin_google_invite' => $token])->get('/admin/auth/google/callback?code=abc')
            ->assertRedirectContains('/admin/auth/google/complete?ticket=');

        $this->assertSame('accepted', AdminInvite::findByToken($token)->status());
        $this->assertNotNull(Admin::where('email', 'rernvirak5@gmail.com')->first());
    }

    public function test_email_mismatch_with_invite_token_returns_to_accept_invite(): void
    {
        $this->actingAs($this->orgAdmin(), 'admin');
        $url = $this->postJson('/admin/invites', $this->invitePayload($this->seat(), [
            'email' => 'rernvirak5+greyon-prod@gmail.com',
        ]), self::JSON)->json('inviteUrl');
        $token = substr($url, strpos($url, 'token=') + 6);

        $this->fakeGoogle('other.person@gmail.com');

        $location = $this->withSession(['admin_google_invite' => $token])
            ->get('/admin/auth/google/callback?code=abc')
            ->headers->get('Location');

        $this->assertSame(
            'https://spa.test/admin/accept-invite?token='.urlencode($token).'&error=invite_email_mismatch',
            $location
        );
        $this->assertSame('pending', AdminInvite::findByToken($token)->status());
        $this->assertDatabaseMissing('admins', ['email' => 'other.person@gmail.com']);
    }

    public function test_existing_admin_using_guest_google_lands_on_admin_ticket_flow(): void
    {
        $admin = Admin::factory()->create([
            'email' => 'staff@example.com',
            'google_id' => null,
            'status' => 'active',
        ]);

        $this->fakeGoogle('staff@example.com', 'g-staff');

        $this->get('/auth/google/callback?code=abc')
            ->assertRedirectContains('https://spa.test/admin/auth/google/complete?ticket=');

        $admin->refresh();
        $this->assertSame('g-staff', $admin->google_id);
        $this->assertDatabaseMissing('users', ['email' => 'staff@example.com']);
        $this->assertDatabaseMissing('users', ['google_id' => 'g-staff']);
    }

    public function test_guest_google_with_gmail_alias_pending_invite_lands_on_admin(): void
    {
        $this->actingAs($this->orgAdmin(), 'admin');
        $seat = $this->seat();
        $this->postJson('/admin/invites', $this->invitePayload($seat, [
            'email' => 'rernvirak5+greyon-prod@gmail.com',
        ]), self::JSON)->assertCreated();

        $this->fakeGoogle('rernvirak5@gmail.com', 'g-guest-alias');

        $this->get('/auth/google/callback?code=abc')
            ->assertRedirectContains('https://spa.test/admin/auth/google/complete?ticket=');

        $this->assertNotNull(Admin::where('email', 'rernvirak5@gmail.com')->first());
        $this->assertDatabaseMissing('users', ['email' => 'rernvirak5@gmail.com']);
        $this->assertSame(
            'accepted',
            AdminInvite::where('email', 'rernvirak5+greyon-prod@gmail.com')->latest('id')->first()->status()
        );
    }

    public function test_non_gmail_plus_tag_is_not_folded(): void
    {
        $this->actingAs($this->orgAdmin(), 'admin');
        $url = $this->postJson('/admin/invites', $this->invitePayload($this->seat(), [
            'email' => 'dara+hotel@example.com',
        ]), self::JSON)->json('inviteUrl');
        $token = substr($url, strpos($url, 'token=') + 6);

        $this->fakeGoogle('dara@example.com');
        $this->withSession(['admin_google_invite' => $token])->get('/admin/auth/google/callback?code=abc')
            ->assertRedirectContains('/admin/accept-invite?token='.urlencode($token).'&error=invite_email_mismatch');
        $this->assertSame('pending', AdminInvite::findByToken($token)->status());
    }

    public function test_non_gmail_domains_still_match_case_insensitively(): void
    {
        $this->actingAs($this->orgAdmin(), 'admin');
        $url = $this->postJson('/admin/invites', $this->invitePayload($this->seat(), [
            'email' => 'dara+hotel@example.com',
        ]), self::JSON)->json('inviteUrl');
        $token = substr($url, strpos($url, 'token=') + 6);

        $this->fakeGoogle('Dara+Hotel@Example.com', 'g-exact');
        $this->withSession(['admin_google_invite' => $token])->get('/admin/auth/google/callback?code=abc')
            ->assertRedirectContains('/admin/auth/google/complete?ticket=');
        $this->assertSame('accepted', AdminInvite::findByToken($token)->status());
        $this->assertNotNull(Admin::where('email', 'dara+hotel@example.com')->first());
    }

    public function test_google_sign_in_without_an_invite_needs_an_existing_admin(): void
    {
        $this->fakeGoogle('stranger@example.com');

        $this->get('/admin/auth/google/callback?code=abc')->assertRedirectContains('error=no_invite');
    }

    public function test_ticket_exchange_logs_the_admin_in(): void
    {
        $admin = $this->orgAdmin();
        Cache::put('admin_google_login_ticket:'.str_repeat('a', 64), $admin->id, now()->addMinute());

        $this->postJson('/admin/auth/google/exchange', ['ticket' => str_repeat('a', 64)], self::JSON)
            ->assertOk()
            ->assertJsonPath('admin.id', $admin->id)
            ->assertJsonPath('redirectTo', '/admin')
            ->assertJsonPath('access.roles.0', 'admin');

        $this->postJson('/admin/auth/google/exchange', ['ticket' => str_repeat('a', 64)], self::JSON)->assertStatus(419);
    }
}
