@extends('emails.layouts.zenbase', [
    'emailTitle' => "[Zenbase Contact] {$subjectText}",
    'preheader' => "Nouveau message depuis le formulaire de contact de {$senderName} : {$subjectText}",
    'badgeLabel' => 'Contact Public',
    'badgeTone' => 'emerald',
])

@section('content')
    <p style="margin:0 0 6px 0;font-size:12px;font-weight:600;text-transform:uppercase;letter-spacing:0.06em;color:#059669;">
        Formulaire de contact Zenbase
    </p>
    <h1 class="zb-heading" style="margin:0 0 20px 0;font-family:'Space Grotesk',-apple-system,BlinkMacSystemFont,'Segoe UI',sans-serif;font-size:21px;font-weight:700;line-height:1.35;letter-spacing:-0.02em;color:#111827;">
        {{ $subjectText }}
    </h1>

    <!-- Metadata Summary Box -->
    <table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="margin:0 0 20px 0;background-color:#f9fafb;border:1px solid #e5e7eb;border-radius:12px;">
        <tr>
            <td style="padding:16px 18px;font-size:13px;line-height:1.6;color:#374151;">
                <p style="margin:0 0 6px 0;">
                    <strong style="color:#111827;">Nom :</strong> {{ $senderName }}
                </p>
                <p style="margin:0 0 6px 0;">
                    <strong style="color:#111827;">Adresse e-mail :</strong>
                    <a href="mailto:{{ $senderEmail }}" style="color:#047857;text-decoration:underline;">{{ $senderEmail }}</a>
                </p>
                <p style="margin:0;">
                    <strong style="color:#111827;">Reçu le :</strong> {{ $submittedAt }}
                    @if(! empty($ipAddress))
                        <span style="color:#6b7280;"> · IP {{ $ipAddress }}</span>
                    @endif
                </p>
            </td>
        </tr>
    </table>

    <!-- Message Body -->
    <table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="margin:0 0 20px 0;">
        <tr>
            <td style="background-color:#ffffff;border:1px solid #e5e7eb;border-left:3px solid #059669;border-radius:10px;padding:18px 20px;font-size:14px;line-height:1.65;color:#1f2937;">
                {!! nl2br(e($bodyText)) !!}
            </td>
        </tr>
    </table>

    <p style="margin:0;font-size:12px;line-height:1.5;color:#6b7280;">
        Répondez directement à cet e-mail pour contacter l'expéditeur (en-tête <span style="font-family:'Geist Mono',monospace;">Reply-To</span> pré-configuré).
    </p>
@endsection
