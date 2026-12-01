@extends('emails.layouts.zenbase', [
    'emailTitle' => "Réinitialisation du mot de passe — {$appName}",
    'preheader' => "Votre code de réinitialisation pour {$appName} : {$resetCode} (valable {$expiresInMinutes} minutes).",
    'badgeLabel' => 'Réinitialisation',
    'badgeTone' => 'emerald',
])

@section('content')
    <h1 class="zb-heading" style="margin:0 0 10px 0;font-family:'Space Grotesk',-apple-system,BlinkMacSystemFont,'Segoe UI',sans-serif;font-size:22px;font-weight:700;line-height:1.3;letter-spacing:-0.02em;color:#111827;">
        Réinitialisez votre mot de passe
    </h1>

    <p style="margin:0 0 22px 0;font-size:15px;line-height:1.65;color:#4b5563;">
        Vous avez demandé à réinitialiser le mot de passe de votre compte <strong>{{ $appName }}</strong>.
        @if ($resetUrl)
            Cliquez sur le bouton ci-dessous ou saisissez le code à 6 chiffres dans l'application :
        @else
            Saisissez le code à 6 chiffres ci-dessous dans l'application pour définir un nouveau mot de passe :
        @endif
    </p>

    @if ($resetUrl)
        <table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="margin:0 0 22px 0;">
            <tr>
                <td align="center">
                    <a href="{{ $resetUrl }}" style="display:inline-block;background-color:#059669;color:#ffffff;font-family:'Space Grotesk',-apple-system,BlinkMacSystemFont,'Segoe UI',sans-serif;font-size:14px;font-weight:600;text-decoration:none;padding:13px 26px;border-radius:10px;">
                        Définir un nouveau mot de passe
                    </a>
                </td>
            </tr>
        </table>
    @endif

    <!-- High-Contrast Monospace Reset Code Card -->
    <table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="margin:0 0 24px 0;">
        <tr>
            <td align="center" style="background-color:#f9fafb;border:1px solid #e5e7eb;border-radius:14px;padding:24px 16px;">
                <div class="zb-otp-code" style="font-family:'Geist Mono',ui-monospace,SFMono-Regular,Menlo,monospace;font-size:34px;font-weight:700;letter-spacing:10px;color:#111827;line-height:1.2;padding-left:10px;">
                    {{ $resetCode }}
                </div>
                <p style="margin:12px 0 0 0;font-size:12px;font-weight:500;color:#059669;">
                    Valable {{ $expiresInMinutes }} minutes · Usage unique
                </p>
            </td>
        </tr>
    </table>

    <!-- Security Tip -->
    <table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%">
        <tr>
            <td style="background-color:#f9fafb;border:1px solid #e5e7eb;border-radius:12px;padding:14px 16px;">
                <p style="margin:0;font-size:13px;line-height:1.55;color:#6b7280;">
                    <strong style="color:#374151;">Sécurité :</strong> ne partagez jamais ce code ni ce lien. Si vous n'êtes pas à l'origine de cette demande sur <strong>{{ $appName }}</strong>, vous pouvez ignorer cet e-mail en toute sécurité : votre mot de passe actuel reste inchangé.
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
