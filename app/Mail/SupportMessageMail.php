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
        $category = e(SupportMessage::categoryLabel($this->supportMessage->category));
        $subject = e($this->supportMessage->subject);
        $senderName = e($this->senderName);
        $senderEmail = e($this->senderEmail);
        $priority = e(strtoupper($this->supportMessage->priority));
        $bodyHtml = nl2br(e($this->supportMessage->body));
        $appRow = $this->appName !== null && $this->appName !== ''
            ? '<p style="margin:4px 0;"><strong>Application :</strong> '.e($this->appName).'</p>'
            : '';
        $inboxUrl = e(url('/admin/support?message='.$this->supportMessage->id));

        return new Content(
            htmlString: "
                <div style=\"font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif; max-width: 640px; margin: 0 auto; padding: 24px; color: #18181b;\">
                    <div style=\"border-bottom: 1px solid #e4e4e7; padding-bottom: 12px; margin-bottom: 16px;\">
                        <span style=\"display: inline-block; background: #ecfdf5; color: #047857; font-size: 12px; font-weight: 600; padding: 4px 10px; border-radius: 9999px;\">{$category}</span>
                        <h2 style=\"margin: 10px 0 4px; font-size: 18px;\">{$subject}</h2>
                    </div>
                    <div style=\"background: #f4f4f5; border-radius: 8px; padding: 12px 16px; font-size: 13px; margin-bottom: 16px;\">
                        <p style=\"margin:4px 0;\"><strong>Expéditeur :</strong> {$senderName} ({$senderEmail})</p>
                        <p style=\"margin:4px 0;\"><strong>Priorité :</strong> {$priority}</p>
                        {$appRow}
                    </div>
                    <div style=\"font-size: 14px; line-height: 1.6; padding: 8px 0;\">
                        {$bodyHtml}
                    </div>
                    <div style=\"margin-top: 24px; padding-top: 16px; border-top: 1px solid #e4e4e7; font-size: 12px; color: #71717a;\">
                        <p>Vous pouvez répondre directement à cet e-mail ou consulter la conversation dans la messagerie interne : <a href=\"{$inboxUrl}\" style=\"color: #059669;\">Ouvrir dans Zenbase Admin</a>.</p>
                    </div>
                </div>
            ",
        );
    }
}
