<?php

namespace App\Http\Controllers;

use App\Http\Requests\ContactFormRequest;
use App\Mail\ContactMessageMail;
use App\Models\PlatformSetting;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class PublicPagesController extends Controller
{
    /**
     * Display the public Pricing page populated with the platform's active default quotas.
     */
    public function pricing(): Response
    {
        $settings = PlatformSetting::allSettings();

        return Inertia::render('pricing', [
            'quotas' => [
                'max_apps' => $settings['default_user_max_apps'],
                'max_storage_mb' => $settings['default_user_max_storage_mb'],
                'max_upload_mb' => (int) config('zenbase.storage.max_upload_mb', 100),
                'max_functions_per_app' => $settings['default_user_max_functions_per_app'],
                'max_push_devices_per_app' => $settings['default_push_max_devices'],
                'max_realtime_connections_per_app' => $settings['default_user_max_connections_per_app'],
                'realtime_max_payload_kb' => $settings['default_realtime_max_payload_kb'],
                'api_rate_limit' => $settings['default_api_rate_limit'],
                'auth_rate_limit' => $settings['default_auth_rate_limit'],
                'functions_rate_limit' => $settings['default_functions_rate_limit'],
                'storage_rate_limit' => $settings['default_storage_rate_limit'],
                'mcp_rate_limit' => $settings['default_mcp_rate_limit'],
                'function_mail_per_minute' => $settings['default_function_mail_per_minute'],
                'user_expiration_days' => $settings['default_user_expiration_days'],
            ],
        ]);
    }

    /**
     * Display the public Contact page.
     */
    public function contact(Request $request): Response
    {
        $initialSubject = trim((string) $request->query('subject', ''));

        return Inertia::render('contact', [
            'supportEmail' => PlatformSetting::supportEmail(),
            'initialSubject' => mb_substr($initialSubject, 0, 160),
        ]);
    }

    /**
     * Validate and deliver a public contact form submission to the platform administrator.
     */
    public function sendContact(ContactFormRequest $request): RedirectResponse
    {
        /** @var array{name: string, email: string, subject: string, message: string} $validated */
        $validated = $request->validated();

        $recipient = $this->resolveAdminRecipient();

        if ($recipient === null) {
            return back()
                ->withInput()
                ->with('error', "Aucune adresse e-mail de support n'est configurée pour le moment. Veuillez réessayer ultérieurement.");
        }

        try {
            Mail::to($recipient)->send(new ContactMessageMail(
                senderName: trim($validated['name']),
                senderEmail: trim($validated['email']),
                subjectLine: trim($validated['subject']),
                bodyText: trim($validated['message']),
                ipAddress: $request->ip(),
            ));
        } catch (Throwable $exception) {
            Log::error('Failed to deliver public contact form email.', [
                'recipient' => $recipient,
                'sender_email' => $validated['email'],
                'error' => $exception->getMessage(),
            ]);

            return back()
                ->withInput()
                ->with('error', "L'envoi de votre message a échoué pour le moment. Veuillez réessayer dans quelques instants.");
        }

        return redirect()
            ->route('contact')
            ->with('success', 'Merci ! Votre message a bien été envoyé à notre équipe. Nous vous répondrons dans les plus brefs délais.');
    }

    /**
     * Resolve the administrator e-mail address that receives public contact submissions.
     */
    private function resolveAdminRecipient(): ?string
    {
        $supportEmail = PlatformSetting::supportEmail();
        if ($supportEmail !== null && filter_var($supportEmail, FILTER_VALIDATE_EMAIL) !== false) {
            return $supportEmail;
        }

        $adminEmail = User::query()
            ->where('is_admin', true)
            ->orderBy('id')
            ->value('email');

        if (is_string($adminEmail) && filter_var($adminEmail, FILTER_VALIDATE_EMAIL) !== false) {
            return $adminEmail;
        }

        $fallbackFrom = trim((string) config('mail.from.address', ''));
        if ($fallbackFrom !== '' && filter_var($fallbackFrom, FILTER_VALIDATE_EMAIL) !== false) {
            return $fallbackFrom;
        }

        return null;
    }
}
