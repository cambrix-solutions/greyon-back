<?php

namespace App\Mail;

use App\Models\Admin;
use App\Models\AdminInvite;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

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
        $name = e($this->inviter->name);
        $link = e($this->inviteUrl);
        $days = AdminInvite::TTL_DAYS;

        return new Content(
            htmlString: "<p>{$name} invited you to the Greyon admin panel.</p>"
                .'<p>Open this link and sign in with Google using this email address:</p>'
                ."<p><a href=\"{$link}\">{$link}</a></p>"
                ."<p>The link works once and expires in {$days} days.</p>",
        );
    }
}
