<?php

namespace App\Mail;

use App\Models\NotificationDraft;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * A notification the lead prepared and sent manually. Replies go to the lead.
 * Below the text, each recipient finds what concerns only them — e.g. their
 * own amount or the votes still missing from them.
 */
class RoundNotificationMail extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param  array<int, string>  $personal  Markdown lines for this recipient only.
     */
    public function __construct(
        public NotificationDraft $draft,
        public string $roundUrl,
        public User $sender,
        public ?User $recipient = null,
        public array $personal = [],
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            replyTo: [new Address($this->sender->email, $this->sender->fullName())],
            subject: $this->draft->subject,
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'mail.round-notification',
            with: [
                'body' => $this->draft->body,
                'personal' => $this->personal,
                'recipientName' => $this->recipient?->first_name,
                'roundUrl' => $this->roundUrl,
                'roundTitle' => $this->draft->round->title,
            ],
        );
    }
}
