@php
    $categoryTone = match ($categoryKey) {
        'bug_report' => 'rose',
        'feature_request' => 'indigo',
        'quota_billing' => 'amber',
        default => 'emerald',
    };

    $priorityStyles = match ($priorityKey) {
        'high', 'urgent' => 'background-color:#fff1f2;color:#be123c;border:1px solid #fecdd3;',
        'low' => 'background-color:#f3f4f6;color:#4b5563;border:1px solid #e5e7eb;',
        default => 'background-color:#ecfdf5;color:#047857;border:1px solid #a7f3d0;',
    };
@endphp

@extends('emails.layouts.zenbase', [
    'emailTitle' => "[Zenbase Support · {$categoryLabel}] {$subjectText}",
    'preheader' => "Nouveau ticket support de {$senderName} ({$categoryLabel}) : {$subjectText}",
    'badgeLabel' => $categoryLabel,
    'badgeTone' => $categoryTone,
])

@section('content')
    <p style="margin:0 0 6px 0;font-size:12px;font-weight:600;text-transform:uppercase;letter-spacing:0.06em;color:#059669;">
        Nouveau message support
    </p>
    <h1 class="zb-heading" style="margin:0 0 20px 0;font-family:'Space Grotesk',-apple-system,BlinkMacSystemFont,'Segoe UI',sans-serif;font-size:21px;font-weight:700;line-height:1.35;letter-spacing:-0.02em;color:#111827;">
        {{ $subjectText }}
    </h1>

    <!-- Metadata Summary Box -->
    <table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="margin:0 0 20px 0;background-color:#f9fafb;border:1px solid #e5e7eb;border-radius:12px;">
        <tr>
            <td style="padding:16px 18px;font-size:13px;line-height:1.6;color:#374151;">
                <p style="margin:0 0 6px 0;">
                    <strong style="color:#111827;">Expéditeur :</strong> {{ $senderName }}
                    <span style="color:#6b7280;">({{ $senderEmail }})</span>
                </p>
                <p style="margin:0 0 {{ $appName ? '6px' : '0' }} 0;">
                    <strong style="color:#111827;">Priorité :</strong>
                    <span style="display:inline-block;padding:2px 8px;border-radius:9999px;font-size:11px;font-weight:600;{{ $priorityStyles }}">
                        {{ strtoupper($priorityKey) }}
                    </span>
                </p>
                @if(! empty($appName))
                    <p style="margin:0;">
                        <strong style="color:#111827;">Application :</strong>
                        <span style="font-family:'Geist Mono',ui-monospace,SFMono-Regular,Menlo,monospace;font-size:12px;color:#047857;">{{ $appName }}</span>
                    </p>
                @endif
            </td>
        </tr>
    </table>

    <!-- Message Body -->
    <table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="margin:0 0 24px 0;">
        <tr>
            <td style="background-color:#ffffff;border:1px solid #e5e7eb;border-left:3px solid #059669;border-radius:10px;padding:18px 20px;font-size:14px;line-height:1.65;color:#1f2937;">
                {!! nl2br(e($bodyText)) !!}
            </td>
        </tr>
    </table>

    <!-- Action Button -->
    <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:0 0 18px 0;">
        <tr>
            <td align="center" style="border-radius:10px;background-color:#141619;">
                <a href="{{ $inboxUrl }}" target="_blank" style="display:inline-block;padding:12px 24px;font-size:14px;font-weight:600;color:#ffffff;text-decoration:none;border-radius:10px;">
                    Ouvrir dans Zenbase Admin
                </a>
            </td>
        </tr>
    </table>

    <p style="margin:0;font-size:12px;line-height:1.5;color:#6b7280;">
        Vous pouvez également répondre directement à cet e-mail (adresse <span style="font-family:'Geist Mono',monospace;">Reply-To</span> configurée sur l'expéditeur).
    </p>
@endsection
