@php
    $appName = $brandName ?? (string) config('app.name', 'Zenbase');
    $appUrl = rtrim((string) config('app.url', url('/')), '/');
    $badgeTone = $badgeTone ?? 'emerald';

    $badgeStyles = match ($badgeTone) {
        'indigo' => 'background-color:#eef2ff;color:#4338ca;border:1px solid #c7d2fe;',
        'rose' => 'background-color:#fff1f2;color:#be123c;border:1px solid #fecdd3;',
        'amber' => 'background-color:#fffbeb;color:#b45309;border:1px solid #fde68a;',
        'neutral' => 'background-color:#f3f4f6;color:#374151;border:1px solid #e5e7eb;',
        default => 'background-color:#ecfdf5;color:#047857;border:1px solid #a7f3d0;',
    };
@endphp
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="x-apple-disable-message-reformatting">
    <meta name="color-scheme" content="light only">
    <title>{{ $emailTitle ?? $appName }}</title>
    <style>
        @media only screen and (max-width: 620px) {
            .zb-shell {
                padding: 16px 10px !important;
            }
            .zb-card-body {
                padding: 24px 20px !important;
            }
            .zb-card-header {
                padding: 20px 20px 16px 20px !important;
            }
            .zb-heading {
                font-size: 20px !important;
            }
            .zb-otp-code {
                font-size: 28px !important;
                letter-spacing: 6px !important;
            }
        }
    </style>
</head>
<body style="margin:0;padding:0;background-color:#f9fafb;color:#111827;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;-webkit-font-smoothing:antialiased;">
    @if(! empty($preheader))
        <div style="display:none;max-height:0;overflow:hidden;opacity:0;mso-hide:all;font-size:1px;line-height:1px;color:#f9fafb;">
            {{ $preheader }}
        </div>
    @endif

    <table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="background-color:#f9fafb;margin:0;padding:0;">
        <tr>
            <td align="center" class="zb-shell" style="padding:36px 16px;">
                <table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="max-width:600px;margin:0 auto;">
                    <!-- Main Card -->
                    <tr>
                        <td style="background-color:#ffffff;border:1px solid #e5e7eb;border-radius:16px;overflow:hidden;box-shadow:0 10px 25px -5px rgba(17,24,39,0.06);">
                            <!-- Signature Emerald Top Accent Bar -->
                            <table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%">
                                <tr>
                                    <td style="height:4px;background-color:#059669;background-image:linear-gradient(90deg,#059669 0%,#10b981 100%);font-size:0;line-height:0;">&nbsp;</td>
                                </tr>
                            </table>

                            <!-- Brand Header -->
                            <table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%">
                                <tr>
                                    <td class="zb-card-header" style="padding:24px 32px 18px 32px;border-bottom:1px solid #f3f4f6;">
                                        <table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%">
                                            <tr>
                                                <td align="left" valign="middle">
                                                    <a href="{{ $appUrl }}" style="text-decoration:none;color:#111827;display:inline-block;">
                                                        <table role="presentation" cellpadding="0" cellspacing="0" border="0">
                                                            <tr>
                                                                <td valign="middle" style="width:32px;height:32px;background-color:#ecfdf5;border:1px solid #a7f3d0;border-radius:9px;text-align:center;">
                                                                    <span style="display:inline-block;font-family:'Space Grotesk',-apple-system,BlinkMacSystemFont,'Segoe UI',sans-serif;font-size:15px;font-weight:700;line-height:30px;color:#059669;letter-spacing:-0.03em;">Z</span>
                                                                </td>
                                                                <td valign="middle" style="padding-left:10px;">
                                                                    <span style="font-family:'Space Grotesk',-apple-system,BlinkMacSystemFont,'Segoe UI',sans-serif;font-size:17px;font-weight:700;color:#111827;letter-spacing:-0.02em;">{{ $appName }}</span>
                                                                </td>
                                                            </tr>
                                                        </table>
                                                    </a>
                                                </td>
                                                @if(! empty($badgeLabel))
                                                    <td align="right" valign="middle">
                                                        <span style="display:inline-block;padding:4px 11px;border-radius:9999px;font-size:11px;font-weight:600;letter-spacing:0.01em;{{ $badgeStyles }}">
                                                            {{ $badgeLabel }}
                                                        </span>
                                                    </td>
                                                @endif
                                            </tr>
                                        </table>
                                    </td>
                                </tr>
                            </table>

                            <!-- Card Body -->
                            <table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%">
                                <tr>
                                    <td class="zb-card-body" style="padding:32px;">
                                        @yield('content')
                                    </td>
                                </tr>
                            </table>
                        </td>
                    </tr>

                    <!-- Footer -->
                    <tr>
                        <td align="center" style="padding:22px 16px 8px 16px;">
                            @hasSection('footer')
                                @yield('footer')
                            @else
                                <p style="margin:0 0 6px 0;font-size:12px;line-height:1.5;color:#6b7280;">
                                    Cet e-mail a été envoyé automatiquement par
                                    <a href="{{ $appUrl }}" style="color:#059669;text-decoration:none;font-weight:500;">{{ $appName }}</a>.
                                </p>
                            @endif
                            <p style="margin:0;font-size:11px;line-height:1.5;color:#9ca3af;">
                                &copy; {{ date('Y') }} {{ $appName }} · Plateforme BaaS Souveraine
                            </p>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
