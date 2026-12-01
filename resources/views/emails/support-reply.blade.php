@extends('emails.layouts.zenbase', [
    'emailTitle' => "Réponse du support Zenbase — {$subjectText}",
    'preheader' => "{$adminName} a répondu à votre demande : {$subjectText}",
    'badgeLabel' => 'Support Zenbase',
    'badgeTone' => 'emerald',
])

@section('content')
    <p style="margin:0 0 6px 0;font-size:12px;font-weight:600;text-transform:uppercase;letter-spacing:0.06em;color:#059669;">
        Réponse à votre demande
    </p>
    <h1 class="zb-heading" style="margin:0 0 10px 0;font-family:'Space Grotesk',-apple-system,BlinkMacSystemFont,'Segoe UI',sans-serif;font-size:21px;font-weight:700;line-height:1.35;letter-spacing:-0.02em;color:#111827;">
        {{ $subjectText }}
    </h1>

    <p style="margin:0 0 20px 0;font-size:13px;line-height:1.5;color:#6b7280;">
        Répondu par <strong style="color:#111827;">{{ $adminName }}</strong> · Équipe Support Zenbase
    </p>

    <!-- Reply Card -->
    <table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="margin:0 0 24px 0;">
        <tr>
            <td style="background-color:#f9fafb;border:1px solid #e5e7eb;border-left:3px solid #059669;border-radius:12px;padding:18px 20px;font-size:14px;line-height:1.65;color:#1f2937;">
                {!! nl2br(e($replyBody)) !!}
            </td>
        </tr>
    </table>

    <!-- Action Button -->
    <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:0 0 18px 0;">
        <tr>
            <td align="center" style="border-radius:10px;background-color:#141619;">
                <a href="{{ $threadUrl }}" target="_blank" style="display:inline-block;padding:12px 24px;font-size:14px;font-weight:600;color:#ffffff;text-decoration:none;border-radius:10px;">
                    Consulter la discussion sur Zenbase
                </a>
            </td>
        </tr>
    </table>

    <p style="margin:0;font-size:12px;line-height:1.5;color:#6b7280;">
        Retrouvez l'historique complet de cet échange et poursuivez la conversation depuis votre espace Support.
    </p>
@endsection
