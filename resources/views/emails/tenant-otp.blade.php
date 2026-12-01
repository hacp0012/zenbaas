@extends('emails.layouts.zenbase', [
    'emailTitle' => "Votre code de connexion OTP — {$appName}",
    'preheader' => "Votre code à usage unique pour {$appName} : {$otpCode} (valable 10 minutes).",
    'badgeLabel' => 'Code OTP',
    'badgeTone' => 'emerald',
])

@section('content')
    <h1 class="zb-heading" style="margin:0 0 10px 0;font-family:'Space Grotesk',-apple-system,BlinkMacSystemFont,'Segoe UI',sans-serif;font-size:22px;font-weight:700;line-height:1.3;letter-spacing:-0.02em;color:#111827;">
        Connexion à {{ $appName }}
    </h1>

    <p style="margin:0 0 24px 0;font-size:15px;line-height:1.65;color:#4b5563;">
        Utilisez le code de vérification à usage unique ci-dessous pour finaliser votre connexion :
    </p>

    <!-- High-Contrast Monospace OTP Card -->
    <table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="margin:0 0 24px 0;">
        <tr>
            <td align="center" style="background-color:#f9fafb;border:1px solid #e5e7eb;border-radius:14px;padding:24px 16px;">
                <div class="zb-otp-code" style="font-family:'Geist Mono',ui-monospace,SFMono-Regular,Menlo,monospace;font-size:34px;font-weight:700;letter-spacing:10px;color:#111827;line-height:1.2;padding-left:10px;">
                    {{ $otpCode }}
                </div>
                <p style="margin:12px 0 0 0;font-size:12px;font-weight:500;color:#059669;">
                    Valable 10 minutes · Usage unique
                </p>
            </td>
        </tr>
    </table>

    <!-- Security Tip -->
    <table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%">
        <tr>
            <td style="background-color:#f9fafb;border:1px solid #e5e7eb;border-radius:12px;padding:14px 16px;">
                <p style="margin:0;font-size:13px;line-height:1.55;color:#6b7280;">
                    <strong style="color:#374151;">Sécurité :</strong> ne partagez jamais ce code. Si vous n'avez pas initié cette tentative de connexion sur <strong>{{ $appName }}</strong>, vous pouvez ignorer cet e-mail.
                </p>
            </td>
        </tr>
    </table>
@endsection

@section('footer')
    <p style="margin:0 0 6px 0;font-size:12px;line-height:1.5;color:#6b7280;">
        Authentification sécurisée pour <strong style="color:#374151;">{{ $appName }}</strong> · Propulsé par <strong style="color:#059669;">Zenbase Auth</strong>.
    </p>
@endsection
