<?php

namespace App\Mail;

use App\Models\SupportMessage;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class SupportReplyMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public SupportMessage $supportMessage,
        public string $replyBody,
        public string $adminName,
        public ?string $replyToAddress = null,
    ) {}

    /**
     * Get the message envelope.
     */
    public function envelope(): Envelope
    {
        $fromAddress = (string) config('mail.from.address', 'hello@example.com');
        $fromName = (string) config('mail.from.name', 'Zenbase Support');
        $replyTo = $this->replyToAddress !== null && $this->replyToAddress !== ''
            ? [new Address($this->replyToAddress, $fromName)]
            : [];

        return new Envelope(
            from: new Address($fromAddress, $fromName),
            replyTo: $replyTo,
            subject: "Re: [Zenbase Support] {$this->supportMessage->subject}",
        );
    }

    /**
     * Get the message content definition.
     */
    public function content(): Content
    {
        return new Content(
            view: 'emails.support-reply',
            with: [
                'subjectText' => $this->supportMessage->subject,
                'adminName' => $this->adminName,
                'replyBody' => $this->replyBody,
                'threadUrl' => url('/dashboard/support?message='.$this->supportMessage->id),
            ],
        );
    }
}
