<?php

namespace App\Mail;

use App\Models\Admin;
use App\Models\AdminInvite;
use App\Models\Hotel;
use App\Models\Location;
use App\Models\Package;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Schema;

/**
 * Staff invite email. Not queued on purpose: production often has
 * QUEUE_CONNECTION=database with no worker, which would strand invites.
 * InviteController sends this with Mail::send() (synchronous).
 */
class AdminInviteMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly AdminInvite $invite,
        public readonly Admin $inviter,
        public readonly string $inviteUrl,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: "You're invited to the Greyon admin panel",
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.admin-invite',
            text: 'emails.admin-invite-text',
            with: $this->viewData(),
        );
    }

    /**
     * Presentation data for the HTML and plain-text views. Names come
     * from the invite, the inviter, and the seat / location / hotel
     * rows those ids point at — never from placeholder copy.
     *
     * @return array<string, mixed>
     */
    public function viewData(): array
    {
        $inviterName = trim((string) $this->inviter->name);
        $inviteeName = trim((string) ($this->invite->name ?? ''));
        $expiresAt = $this->invite->expires_at;

        return [
            'invite' => $this->invite,
            'inviter' => $this->inviter,
            'inviteUrl' => $this->inviteUrl,
            'inviterName' => $inviterName !== '' ? $inviterName : null,
            'inviteeName' => $inviteeName !== '' ? $inviteeName : null,
            'inviteeEmail' => (string) $this->invite->email,
            'seatNames' => $this->seatNames(),
            'locationNames' => $this->locationNames(),
            'hotelNames' => $this->hotelNames(),
            'expiresOn' => $expiresAt?->timezone(config('app.timezone'))->format('j F Y'),
        ];
    }

    /**
     * @return list<string>
     */
    private function seatNames(): array
    {
        $ids = $this->packageIds();

        if ($ids === [] || ! Schema::hasTable('packages')) {
            return [];
        }

        return Package::query()
            ->whereIn('id', $ids)
            ->orderBy('name')
            ->pluck('name')
            ->filter()
            ->values()
            ->all();
    }

    /**
     * Destination names from the invite's location ids, or from the
     * hotels the invite is scoped to when no destination ids were stored.
     *
     * @return list<string>
     */
    private function locationNames(): array
    {
        $ids = $this->scopeIds('locationIds');

        if ($ids !== [] && Schema::hasTable('locations')) {
            return Location::query()
                ->whereIn('id', $ids)
                ->orderBy('name')
                ->pluck('name')
                ->filter()
                ->values()
                ->all();
        }

        $hotelIds = $this->scopeIds('hotelIds');

        if ($hotelIds === [] || ! Schema::hasTable('hotels') || ! Schema::hasTable('locations')) {
            return [];
        }

        return Hotel::query()
            ->with('location')
            ->whereIn('id', $hotelIds)
            ->get()
            ->pluck('location.name')
            ->filter()
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    /**
     * @return list<string>
     */
    private function hotelNames(): array
    {
        $ids = $this->scopeIds('hotelIds');

        if ($ids === [] || ! Schema::hasTable('hotels')) {
            return [];
        }

        return Hotel::query()
            ->whereIn('id', $ids)
            ->orderBy('name')
            ->pluck('name')
            ->filter()
            ->values()
            ->all();
    }

    /**
     * @return list<int>
     */
    private function packageIds(): array
    {
        $ids = [];

        foreach ($this->invite->packages ?? [] as $entry) {
            $id = (int) ($entry['packageId'] ?? 0);
            if ($id > 0) {
                $ids[] = $id;
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * @return list<int>
     */
    private function scopeIds(string $key): array
    {
        $ids = [];

        foreach ($this->invite->packages ?? [] as $entry) {
            foreach ($entry[$key] ?? [] as $id) {
                $id = (int) $id;
                if ($id > 0) {
                    $ids[] = $id;
                }
            }
        }

        return array_values(array_unique($ids));
    }
}
