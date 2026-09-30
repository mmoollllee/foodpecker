<?php

namespace App\Mail;

use App\Models\GroupInvitation;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Invites somebody into a group. Replies go to whoever invited them.
 */
class GroupInvitationMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public GroupInvitation $invitation) {}

    public function envelope(): Envelope
    {
        $invitedBy = $this->invitation->invitedBy;

        return new Envelope(
            replyTo: $invitedBy ? [new Address($invitedBy->email, $invitedBy->fullName())] : [],
            subject: '🪶 Einladung zur Gruppe „'.$this->invitation->group->name.'“ bei Foodpecker',
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'mail.group-invitation',
            with: [
                'invitation' => $this->invitation,
                'group' => $this->invitation->group,
                'acceptUrl' => $this->invitation->acceptUrl(),
                'invitedBy' => $this->invitation->invitedBy?->fullName(),
            ],
        );
    }
}
