<?php

namespace App\Mail;

use App\Models\SupportMessage;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class SupportMessageMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public SupportMessage $supportMessage,
        public string $senderName,
        public string $senderEmail,
        public ?string $appName = null,
    ) {}

    /**
     * Get the message envelope.
     */
    public function envelope(): Envelope
    {
        $fromAddress = (string) config('mail.from.address', 'hello@example.com');
        $fromName = (string) config('mail.from.name', 'Zenbase');
        $category = SupportMessage::categoryLabel($this->supportMessage->category);

        return new Envelope(
            from: new Address($fromAddress, $fromName),
            replyTo: [new Address($this->senderEmail, $this->senderName)],
            subject: "[Zenbase Support · {$category}] {$this->supportMessage->subject}",
        );
    }

    /**
     * Get the message content definition.
     */
    public function content(): Content
    {
        return new Content(
            view: 'emails.support-message',
            with: [
                'categoryKey' => $this->supportMessage->category,
                'categoryLabel' => SupportMessage::categoryLabel($this->supportMessage->category),
                'subjectText' => $this->supportMessage->subject,
                'senderName' => $this->senderName,
                'senderEmail' => $this->senderEmail,
                'priorityKey' => $this->supportMessage->priority,
                'bodyText' => $this->supportMessage->body,
                'appName' => $this->appName,
                'inboxUrl' => url('/admin/support?message='.$this->supportMessage->id),
            ],
        );
    }
}
