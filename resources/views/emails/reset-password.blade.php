@extends('emails.layouts.zenbase', [
    'emailTitle' => 'Réinitialisation de votre mot de passe — Zenbase',
    'preheader' => 'Demande de réinitialisation de mot de passe pour votre compte Zenbase.',
    'badgeLabel' => 'Sécurité',
    'badgeTone' => 'indigo',
])

@section('content')
    <h1 class="zb-heading" style="margin:0 0 12px 0;font-family:'Space Grotesk',-apple-system,BlinkMacSystemFont,'Segoe UI',sans-serif;font-size:22px;font-weight:700;line-height:1.3;letter-spacing:-0.02em;color:#111827;">
        Réinitialisez votre mot de passe
    </h1>

    <p style="margin:0 0 16px 0;font-size:15px;line-height:1.65;color:#4b5563;">
        Bonjour <strong style="color:#111827;">{{ $userName }}</strong>,
    </p>

    <p style="margin:0 0 24px 0;font-size:15px;line-height:1.65;color:#4b5563;">
        Nous avons reçu une demande de réinitialisation de mot de passe pour votre compte <strong style="color:#111827;">Zenbase</strong>. Cliquez sur le bouton ci-dessous pour définir un nouveau mot de passe.
    </p>

    <!-- Primary CTA Button -->
    <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:0 0 24px 0;">
        <tr>
            <td align="center" style="border-radius:10px;background-color:#141619;">
                <a href="{{ $resetUrl }}" target="_blank" style="display:inline-block;padding:13px 26px;font-size:14px;font-weight:600;color:#ffffff;text-decoration:none;border-radius:10px;letter-spacing:-0.01em;">
                    Réinitialiser mon mot de passe
                </a>
            </td>
        </tr>
    </table>

    <!-- Security Notice -->
    <table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="margin:0 0 24px 0;">
        <tr>
            <td style="background-color:#f9fafb;border:1px solid #e5e7eb;border-radius:12px;padding:14px 16px;">
                <p style="margin:0 0 6px 0;font-size:13px;line-height:1.55;color:#374151;">
                    <strong>Expiration :</strong> ce lien expirera automatiquement dans <strong>{{ $expireMinutes }} minutes</strong>.
                </p>
                <p style="margin:0;font-size:13px;line-height:1.55;color:#6b7280;">
                    Si vous n'avez pas demandé cette réinitialisation, aucune action n'est requise : votre mot de passe actuel reste inchangé.
                </p>
            </td>
        </tr>
    </table>

    <!-- Fallback URL -->
    <table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="border-top:1px solid #f3f4f6;">
        <tr>
            <td style="padding-top:18px;">
                <p style="margin:0 0 6px 0;font-size:12px;line-height:1.5;color:#6b7280;">
                    Si le bouton ne fonctionne pas, copiez et collez ce lien dans votre navigateur :
                </p>
                <p style="margin:0;font-family:'Geist Mono',ui-monospace,SFMono-Regular,Menlo,monospace;font-size:11px;line-height:1.5;color:#059669;word-break:break-all;">
                    <a href="{{ $resetUrl }}" style="color:#059669;text-decoration:underline;">{{ $resetUrl }}</a>
                </p>
            </td>
        </tr>
    </table>
@endsection
