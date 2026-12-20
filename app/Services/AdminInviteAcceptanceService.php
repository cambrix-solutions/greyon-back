<?php

namespace App\Services;

use App\Models\Admin;
use App\Models\AdminInvite;
use App\Models\Package;
use App\Support\EmailIdentity;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Applies a pending invite onto an admin account (create or attach seats).
 * Shared by the admin Google invite callback and the guest Google path when
 * the signed-in email has a pending staff invite.
 */
class AdminInviteAcceptanceService
{
    /**
     * @param  array{googleId?: ?string, name?: ?string}  $identity
     */
    public function accept(AdminInvite $invite, string $email, array $identity = []): Admin
    {
        $email = strtolower(trim($email));
        $googleId = $identity['googleId'] ?? null;
        $name = $identity['name'] ?? null;

        $admin = Admin::whereRaw('LOWER(email) = ?', [$email])->first();

        if (! $admin && str_ends_with(EmailIdentity::normalize($email), '@gmail.com')) {
            $admin = Admin::query()
                ->where(function ($query) {
                    $query->whereRaw("LOWER(email) LIKE '%@gmail.com'")
                        ->orWhereRaw("LOWER(email) LIKE '%@googlemail.com'");
                })
                ->get()
                ->first(fn (Admin $candidate) => EmailIdentity::matches($candidate->email, $email));
        }

        if (! $admin) {
            $admin = Admin::create([
                'name' => $invite->name ?: ($name ?: $email),
                'email' => $email,
                'google_id' => $googleId,
                'password' => Hash::make(Str::password(32)),
                'status' => 'active',
                'created_by_admin_id' => $invite->invited_by_admin_id,
            ]);
            $admin->forceFill(['email_verified_at' => now()])->save();
        } else {
            $updates = [];
            if ($googleId && ! $admin->google_id) {
                $updates['google_id'] = $googleId;
            }
            if ($admin->status !== 'active') {
                $updates['status'] = 'active';
            }
            if ($updates !== []) {
                $admin->forceFill($updates)->save();
            }
        }

        $this->applyPackages($admin, $invite->packages ?? []);

        $invite->update(['accepted_at' => now(), 'admin_id' => $admin->id]);

        return $admin->fresh(['packages.roles', 'packages.features', 'packages.permissions']);
    }

    /**
     * @param  list<array{packageId: int, locationIds?: list<int>, hotelIds?: list<int>}>  $entries
     */
    public function applyPackages(Admin $admin, array $entries): void
    {
        $existing = Package::whereIn('id', array_column($entries, 'packageId'))->pluck('id')->all();
        $sync = [];

        foreach ($entries as $entry) {
            $packageId = (int) ($entry['packageId'] ?? 0);
            if (! in_array($packageId, $existing, true)) {
                continue;
            }

            $locationIds = array_values(array_unique(array_map('intval', $entry['locationIds'] ?? [])));
            $hotelIds = array_values(array_unique(array_map('intval', $entry['hotelIds'] ?? [])));

            $sync[$packageId] = [
                'location_ids' => $locationIds !== [] ? $locationIds : null,
                'hotel_ids' => $hotelIds !== [] ? $hotelIds : null,
            ];
        }

        if ($sync !== []) {
            $admin->packages()->syncWithoutDetaching($sync);
        }
    }
}
