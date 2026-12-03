<?php

namespace App\Http\Controllers\Dashboard;

use App\Concerns\AuthorizesAppOwnership;
use App\Http\Controllers\Controller;
use App\Models\App;
use App\Modules\Push\Services\PushService;
use App\Modules\Push\Services\VapidKeyGenerator;
use App\Services\TenantManagerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class AppPushController extends Controller
{
    use AuthorizesAppOwnership;

    public function __construct(
        public PushService $pushService,
        public VapidKeyGenerator $vapidKeyGenerator,
        public TenantManagerService $tenantManager,
    ) {}

    /**
     * Update the per-application Zenbase Push settings (auto-generating VAPID keys on first enable).
     */
    public function update(Request $request, App $app): RedirectResponse
    {
        $this->ensureAppOwnership($request, $app);

        $ownerMaxDevices = $app->ownerMaxConnectionsLimit();

        $validated = $request->validate([
            'enabled' => ['required', 'boolean'],
            'require_auth_to_register' => ['required', 'boolean'],
            'allow_secret_key_send' => ['required', 'boolean'],
            'allow_public_key_send' => ['required', 'boolean'],
            'allow_web_push' => ['required', 'boolean'],
            'allow_ws_push' => ['required', 'boolean'],
            'allow_unifiedpush' => ['required', 'boolean'],
            'default_ttl_seconds' => ['required', 'integer', 'min:60', 'max:2419200'],
            'max_devices' => ['required', 'integer', 'min:1', "max:{$ownerMaxDevices}"],
            'vapid_subject' => ['required', 'string', 'max:160'],
        ], [
            'max_devices.max' => "Votre compte est limité à {$ownerMaxDevices} appareil(s) Push maximum par application.",
        ]);

        $app->ensurePushKey();

        $settings = is_array($app->settings) ? $app->settings : [];
        $existingPush = is_array($settings['push'] ?? null) ? $settings['push'] : [];

        $settings['push'] = [
            ...$existingPush,
            'enabled' => (bool) $validated['enabled'],
            'require_auth_to_register' => (bool) $validated['require_auth_to_register'],
            'allow_secret_key_send' => (bool) $validated['allow_secret_key_send'],
            'allow_public_key_send' => (bool) $validated['allow_public_key_send'],
            'allow_web_push' => (bool) $validated['allow_web_push'],
            'allow_ws_push' => (bool) $validated['allow_ws_push'],
            'allow_unifiedpush' => (bool) $validated['allow_unifiedpush'],
            'default_ttl_seconds' => (int) $validated['default_ttl_seconds'],
            'max_devices' => (int) $validated['max_devices'],
            'vapid_subject' => trim((string) $validated['vapid_subject']),
        ];

        $app->update(['settings' => $settings]);

        if ($settings['push']['enabled'] && $settings['push']['allow_web_push']) {
            $this->vapidKeyGenerator->ensureForApp($app);
        }

        $statusLabel = $settings['push']['enabled'] ? 'activé' : 'désactivé';

        return back()->with('success', "Configuration Zenbase Push enregistrée — module {$statusLabel}.");
    }

    /**
     * Rotate the dedicated Push Server Key (`zb_push_key_...`) independently from `zb_pub_` / `zb_sec_`.
     */
    public function regeneratePushKey(Request $request, App $app): RedirectResponse
    {
        $this->ensureAppOwnership($request, $app);

        $app->update(['push_key' => App::generatePushKey()]);

        return back()->with('success', 'La clé serveur Push dédiée (zb_push_key_...) a été régénérée.');
    }

    /**
     * Rotate the ECDSA P-256 VAPID key pair used for sovereign Web Push delivery.
     */
    public function regenerateVapidKeys(Request $request, App $app): RedirectResponse
    {
        $this->ensureAppOwnership($request, $app);

        $this->vapidKeyGenerator->ensureForApp($app, forceRegenerate: true);

        return back()->with('success', 'Nouvelle paire de clés VAPID ECDSA P-256 générée.');
    }

    /**
     * Download a ready-to-drop Service Worker (`zenbase-sw.js`) for browser & PWA Web Push notifications.
     */
    public function downloadServiceWorker(Request $request, App $app): SymfonyResponse
    {
        $this->ensureAppOwnership($request, $app);

        $appName = addslashes($app->name);
        $script = <<<JS
/* Zenbase Push Service Worker — {$appName} */
self.addEventListener('push', (event) => {
    let payload = {};
    try {
        payload = event.data ? event.data.json() : {};
    } catch {
        payload = { notification: { title: '{$appName}', body: event.data ? event.data.text() : '' } };
    }

    const notif = payload.notification || {};
    const title = notif.title || '{$appName}';
    const options = {
        body: notif.body || '',
        icon: notif.icon || undefined,
        data: {
            ...(payload.data || {}),
            click_action: notif.click_action || '/',
            zenbase_message_id: payload.id || null,
            zenbase_seq: payload.seq || null,
        },
    };

    event.waitUntil(
        self.registration.showNotification(title, options).then(async () => {
            const clientsList = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
            for (const client of clientsList) {
                client.postMessage({ type: 'ZENBASE_PUSH_RECEIVED', payload });
            }
        }),
    );
});

self.addEventListener('notificationclick', (event) => {
    event.notification.close();
    const targetUrl = (event.notification.data && event.notification.data.click_action) || '/';

    event.waitUntil(
        self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then((clientsList) => {
            for (const client of clientsList) {
                if (client.url.includes(targetUrl) && 'focus' in client) {
                    return client.focus();
                }
            }
            if (self.clients.openWindow) {
                return self.clients.openWindow(targetUrl);
            }
            return undefined;
        }),
    );
});
JS;

        return response($script, 200, [
            'Content-Type' => 'application/javascript; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="zenbase-sw.js"',
        ]);
    }

    /**
     * Send a test notification directly from the Dashboard Push Console.
     */
    public function sendTestNotification(Request $request, App $app): JsonResponse
    {
        $this->ensureAppOwnership($request, $app);

        if (! $app->pushSettings()['enabled']) {
            return response()->json([
                'data' => null,
                'error' => 'Activez d\'abord Zenbase Push pour cette application.',
            ], 403);
        }

        $validated = $request->validate([
            'target_type' => ['required', 'string', 'in:token,topic,user_id,all'],
            'target_value' => ['nullable', 'string', 'max:120'],
            'title' => ['required', 'string', 'max:255'],
            'body' => ['required', 'string', 'max:4000'],
            'icon' => ['nullable', 'string', 'max:512'],
            'click_action' => ['nullable', 'string', 'max:512'],
            'data' => ['nullable', 'array'],
            'priority' => ['nullable', 'string', 'in:normal,high'],
        ]);

        $to = match ($validated['target_type']) {
            'token' => ['token' => (string) ($validated['target_value'] ?? '')],
            'topic' => ['topic' => (string) ($validated['target_value'] ?? '')],
            'user_id' => ['user_id' => (string) ($validated['target_value'] ?? '')],
            default => ['all' => true],
        };

        $this->tenantManager->connect($app);

        try {
            $report = $this->pushService->send($app, [
                'to' => $to,
                'notification' => [
                    'title' => (string) $validated['title'],
                    'body' => (string) $validated['body'],
                    'icon' => $validated['icon'] ?? null,
                    'click_action' => $validated['click_action'] ?? null,
                ],
                'data' => is_array($validated['data'] ?? null) ? $validated['data'] : [],
                'priority' => (string) ($validated['priority'] ?? 'high'),
            ]);
        } catch (InvalidArgumentException $exception) {
            return response()->json([
                'data' => null,
                'error' => $exception->getMessage(),
            ], 422);
        }

        return response()->json([
            'data' => $report,
            'error' => null,
        ]);
    }

    /**
     * Revoke and delete a registered push device from the application's tenant database.
     */
    public function destroyDevice(Request $request, App $app, string $deviceId): RedirectResponse
    {
        $this->ensureAppOwnership($request, $app);

        $this->tenantManager->connect($app);
        $this->pushService->deleteDeviceById($deviceId);

        return back()->with('success', 'Appareil Push supprimé.');
    }
}
