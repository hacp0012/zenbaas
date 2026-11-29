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
        $subject = e($this->supportMessage->subject);
        $adminName = e($this->adminName);
        $replyHtml = nl2br(e($this->replyBody));
        $threadUrl = e(url('/dashboard/support?message='.$this->supportMessage->id));

        return new Content(
            htmlString: "
                <div style=\"font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif; max-width: 640px; margin: 0 auto; padding: 24px; color: #18181b;\">
                    <h2 style=\"margin: 0 0 8px; font-size: 18px;\">Réponse du support Zenbase</h2>
                    <p style=\"margin: 0 0 16px; font-size: 13px; color: #71717a;\">Sujet : <strong>{$subject}</strong> · Répondu par {$adminName}</p>
                    <div style=\"background: #f4f4f5; border-radius: 8px; padding: 16px; font-size: 14px; line-height: 1.6;\">
                        {$replyHtml}
                    </div>
                    <div style=\"margin-top: 20px; font-size: 12px; color: #71717a;\">
                        <a href=\"{$threadUrl}\" style=\"color: #059669;\">Consulter la discussion sur Zenbase</a>
                    </div>
                </div>
            ",
        );
    }
}
