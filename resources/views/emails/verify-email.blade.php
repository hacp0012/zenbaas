@extends('emails.layouts.zenbase', [
    'emailTitle' => 'Vérifiez votre adresse e-mail — Zenbase',
    'preheader' => 'Confirmez votre adresse e-mail pour activer votre espace Zenbase.',
    'badgeLabel' => 'Vérification',
    'badgeTone' => 'emerald',
])

@section('content')
    <h1 class="zb-heading" style="margin:0 0 12px 0;font-family:'Space Grotesk',-apple-system,BlinkMacSystemFont,'Segoe UI',sans-serif;font-size:22px;font-weight:700;line-height:1.3;letter-spacing:-0.02em;color:#111827;">
        Confirmez votre adresse e-mail
    </h1>

    <p style="margin:0 0 16px 0;font-size:15px;line-height:1.65;color:#4b5563;">
        Bonjour <strong style="color:#111827;">{{ $userName }}</strong>,
    </p>

    <p style="margin:0 0 24px 0;font-size:15px;line-height:1.65;color:#4b5563;">
        Merci d'avoir créé votre compte sur <strong style="color:#111827;">Zenbase</strong>. Cliquez sur le bouton ci-dessous pour vérifier votre adresse e-mail et accéder immédiatement à votre console d'applications.
    </p>

    <!-- Primary CTA Button (welcome.tsx neutral-dark style) -->
    <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:0 0 24px 0;">
        <tr>
            <td align="center" style="border-radius:10px;background-color:#141619;">
                <a href="{{ $verificationUrl }}" target="_blank" style="display:inline-block;padding:13px 26px;font-size:14px;font-weight:600;color:#ffffff;text-decoration:none;border-radius:10px;letter-spacing:-0.01em;">
                    Vérifier mon adresse e-mail
                </a>
            </td>
        </tr>
    </table>

    <!-- Info Box -->
    <table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="margin:0 0 24px 0;">
        <tr>
            <td style="background-color:#ecfdf5;border:1px solid #a7f3d0;border-radius:12px;padding:14px 16px;">
                <p style="margin:0;font-size:13px;line-height:1.55;color:#065f46;">
                    <strong>Validité du lien :</strong> ce lien de confirmation expire dans <strong>{{ $expireMinutes }} minutes</strong>. Si vous n'êtes pas à l'origine de cette inscription, vous pouvez ignorer cet e-mail en toute sécurité.
                </p>
            </td>
        </tr>
    </table>

    <!-- Fallback URL -->
    <table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="border-top:1px solid #f3f4f6;padding-top:18px;">
        <tr>
            <td style="padding-top:18px;">
                <p style="margin:0 0 6px 0;font-size:12px;line-height:1.5;color:#6b7280;">
                    Si le bouton ne fonctionne pas, copiez et collez ce lien dans votre navigateur :
                </p>
                <p style="margin:0;font-family:'Geist Mono',ui-monospace,SFMono-Regular,Menlo,monospace;font-size:11px;line-height:1.5;color:#059669;word-break:break-all;">
                    <a href="{{ $verificationUrl }}" style="color:#059669;text-decoration:underline;">{{ $verificationUrl }}</a>
                </p>
            </td>
        </tr>
    </table>
@endsection
