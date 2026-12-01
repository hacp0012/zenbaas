<?php

namespace App\Services;

use App\Models\App;
use App\Modules\Realtime\Services\RealtimePublisherService;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Centralizes non-blocking, strictly isolated Realtime notifications for Zenbase's
 * internal Dashboard & Admin Live views (Support, Supervision, DB, Push, Logs, Auth).
 */
class DashboardRealtimeService
{
    public const ADMIN_SCOPE = '__zenbase_admin__';

    public function __construct(
        public RealtimePublisherService $publisher,
    ) {}

    public static function userScope(int $userId): string
    {
        return "__zenbase_user_{$userId}__";
    }

    public static function appDashboardScope(App|string $app): string
    {
        $appId = $app instanceof App ? $app->id : $app;

        return "__zenbase_app_dash_{$appId}__";
    }

    /**
     * Notify both the admin support inbox and the owning client thread of a support update.
     */
    public function notifySupportUpdated(int $clientUserId, int $messageId, string $action): void
    {
        if (! $this->publisher->isServerConfigured()) {
            return;
        }

        $payload = [
            'message_id' => $messageId,
            'action' => $action,
        ];

        try {
            $this->publisher->publishScopedBroadcast(
                scopeId: self::ADMIN_SCOPE,
                channel: 'support',
                event: "support.{$action}",
                payload: $payload,
                useDefer: true,
            );

            $this->publisher->publishScopedBroadcast(
                scopeId: self::userScope($clientUserId),
                channel: 'support',
                event: "support.{$action}",
                payload: $payload,
                useDefer: true,
            );
        } catch (Throwable) {
            // Never disrupt normal HTTP responses if Realtime is temporarily unreachable
        }
    }

    /**
     * Notify the global Admin Dashboard supervision view of significant platform changes.
     *
     * @param  array<string, mixed>  $payload
     */
    public function notifyAdminSupervision(string $event, array $payload = [], int $throttleSeconds = 2): void
    {
        if (! $this->publisher->isServerConfigured()) {
            return;
        }

        if ($throttleSeconds > 0 && ! $this->acquireThrottleLock("admin:{$event}", $throttleSeconds)) {
            return;
        }

        try {
            $this->publisher->publishScopedBroadcast(
                scopeId: self::ADMIN_SCOPE,
                channel: 'supervision',
                event: $event,
                payload: $payload,
                useDefer: true,
            );
        } catch (Throwable) {
            // Non-blocking
        }
    }

    /**
     * Notify an application owner's Dashboard Live views (DB, Push, Logs, Auth, Overview),
     * even when public Realtime is disabled on the application.
     *
     * @param  array<string, mixed>  $payload
     */
    public function notifyAppDashboard(
        App|string $app,
        string $topic,
        string $event,
        array $payload = [],
        int $throttleSeconds = 1,
    ): void {
        if (! $this->publisher->isServerConfigured()) {
            return;
        }

        $appId = $app instanceof App ? $app->id : $app;
        $cleanTopic = trim($topic);

        if ($cleanTopic === '') {
            return;
        }

        if ($throttleSeconds > 0 && ! $this->acquireThrottleLock("app:{$appId}:{$cleanTopic}", $throttleSeconds)) {
            return;
        }

        try {
            $this->publisher->publishScopedBroadcast(
                scopeId: self::appDashboardScope($appId),
                channel: $cleanTopic,
                event: $event,
                payload: $payload,
                useDefer: true,
            );
        } catch (Throwable) {
            // Non-blocking
        }
    }

    /**
     * Prevent burst writes from triggering excessive `/internal/publish` calls on the VPS.
     */
    private function acquireThrottleLock(string $key, int $seconds): bool
    {
        try {
            return Cache::add("zb_dash_rt:{$key}", 1, now()->addSeconds($seconds));
        } catch (Throwable) {
            return true;
        }
    }
}
