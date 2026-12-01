<?php

namespace App\Modules\Push\Services;

use App\Models\App;
use App\Modules\Auth\Models\TenantUser;
use App\Modules\Realtime\Services\RealtimePublisherService;
use App\Services\DashboardRealtimeService;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use stdClass;
use Throwable;

class PushService
{
    /**
     * Allowed device transport platforms.
     *
     * @var array<int, string>
     */
    public const ALLOWED_PLATFORMS = [
        'web',
        'ws',
        'sse',
        'android',
        'desktop',
        'unifiedpush',
    ];

    public function __construct(
        public VapidKeyGenerator $vapidKeyGenerator,
        public RealtimePublisherService $realtimePublisher,
    ) {}

    /**
     * Generate a sovereign Zenbase Push device token (`zb_push_...`).
     */
    public static function generateDeviceToken(): string
    {
        return 'zb_push_'.Str::random(44);
    }

    /**
     * Register or update a push device in the active tenant SQLite database.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function registerDevice(App $app, array $input, ?TenantUser $tenantUser = null): array
    {
        $settings = $app->pushSettings();
        $platform = strtolower(trim((string) ($input['platform'] ?? 'ws')));

        if (! in_array($platform, self::ALLOWED_PLATFORMS, true)) {
            throw new InvalidArgumentException("Plateforme Push non supportée : [{$platform}].");
        }

        if ($platform === 'web' && ! $settings['allow_web_push']) {
            throw new InvalidArgumentException('Web Push (VAPID) est désactivé pour cette application.');
        }

        if (in_array($platform, ['ws', 'sse', 'android', 'desktop'], true) && ! $settings['allow_ws_push']) {
            throw new InvalidArgumentException('Le transport Push WebSocket/SSE est désactivé pour cette application.');
        }

        if ($platform === 'unifiedpush' && ! $settings['allow_unifiedpush']) {
            throw new InvalidArgumentException('La passerelle UnifiedPush est désactivée pour cette application.');
        }

        $subscription = is_array($input['subscription'] ?? null) ? $input['subscription'] : null;

        if ($platform === 'web') {
            $endpoint = is_string($subscription['endpoint'] ?? null) ? trim($subscription['endpoint']) : '';
            $keys = is_array($subscription['keys'] ?? null) ? $subscription['keys'] : [];
            $p256dh = is_string($keys['p256dh'] ?? null) ? trim($keys['p256dh']) : '';
            $auth = is_string($keys['auth'] ?? null) ? trim($keys['auth']) : '';

            if ($endpoint === '' || ! str_starts_with($endpoint, 'https://') || $p256dh === '' || $auth === '') {
                throw new InvalidArgumentException(
                    'Un abonnement Web Push valide (endpoint HTTPS + keys.p256dh + keys.auth) est requis pour la plateforme "web".',
                );
            }

            $subscription = [
                'endpoint' => $endpoint,
                'keys' => [
                    'p256dh' => $p256dh,
                    'auth' => $auth,
                ],
            ];
        }

        $deviceName = is_string($input['device_name'] ?? null)
            ? mb_substr(trim($input['device_name']), 0, 160)
            : null;
        $metadata = is_array($input['metadata'] ?? null) ? $input['metadata'] : null;
        $existingToken = is_string($input['existing_token'] ?? null) ? trim($input['existing_token']) : '';

        $db = $this->tenantConnection();
        $now = now()->toIso8601String();

        $existing = $existingToken !== ''
            ? $db->table('push_devices')->where('token', $existingToken)->first()
            : null;

        if ($existing) {
            $deviceId = (string) $existing->id;
            $token = (string) $existing->token;

            $db->table('push_devices')
                ->where('id', $deviceId)
                ->update([
                    'user_id' => $tenantUser !== null ? $tenantUser->id : $existing->user_id,
                    'platform' => $platform,
                    'device_name' => $deviceName !== null && $deviceName !== '' ? $deviceName : $existing->device_name,
                    'subscription_json' => $subscription !== null ? json_encode($subscription, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) : $existing->subscription_json,
                    'metadata' => $metadata !== null ? json_encode($metadata, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) : $existing->metadata,
                    'last_seen_at' => $now,
                    'updated_at' => $now,
                ]);
        } else {
            $currentCount = (int) $db->table('push_devices')->count();

            if ($currentCount >= $settings['max_devices']) {
                throw new InvalidArgumentException(
                    "Quota maximal d'appareils Push atteint pour cette application ({$settings['max_devices']}).",
                );
            }

            $deviceId = (string) Str::uuid();
            $token = self::generateDeviceToken();

            $db->table('push_devices')->insert([
                'id' => $deviceId,
                'token' => $token,
                'user_id' => $tenantUser?->id,
                'platform' => $platform,
                'device_name' => $deviceName !== '' ? $deviceName : null,
                'subscription_json' => $subscription !== null ? json_encode($subscription, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) : null,
                'metadata' => $metadata !== null ? json_encode($metadata, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) : null,
                'last_seq_acked' => 0,
                'last_seen_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $topics = $db->table('push_topics')
            ->where('device_id', $deviceId)
            ->orderBy('topic')
            ->pluck('topic')
            ->all();

        $device = $db->table('push_devices')->where('id', $deviceId)->first();

        app(DashboardRealtimeService::class)->notifyAppDashboard(
            app: $app,
            topic: 'push',
            event: 'device.registered',
            payload: ['platform' => $platform],
            throttleSeconds: 1,
        );

        return [
            'device_id' => $deviceId,
            'token' => $token,
            'platform' => $platform,
            'device_name' => $device->device_name ?? null,
            'user_id' => $device->user_id ?? null,
            'topics' => array_values(array_map('strval', $topics)),
            'last_seq_acked' => (int) ($device->last_seq_acked ?? 0),
            'unifiedpush_endpoint' => $settings['allow_unifiedpush']
                ? url("/api/v1/push/up/{$app->id}/{$token}")
                : null,
        ];
    }

    /**
     * Unregister a device by its `zb_push_...` token and remove its topic subscriptions.
     */
    public function unregisterDevice(string $token): bool
    {
        $db = $this->tenantConnection();
        $device = $db->table('push_devices')->where('token', trim($token))->first();

        if (! $device) {
            return false;
        }

        $db->table('push_topics')->where('device_id', $device->id)->delete();
        $db->table('push_devices')->where('id', $device->id)->delete();

        return true;
    }

    /**
     * Delete a device by its UUID (used from Dashboard management).
     */
    public function deleteDeviceById(string $deviceId): bool
    {
        $db = $this->tenantConnection();
        $exists = $db->table('push_devices')->where('id', $deviceId)->exists();

        if (! $exists) {
            return false;
        }

        $db->table('push_topics')->where('device_id', $deviceId)->delete();
        $db->table('push_devices')->where('id', $deviceId)->delete();

        return true;
    }

    /**
     * Subscribe a registered device to one or more FCM-style topics.
     *
     * @param  array<int, string>  $topics
     * @return array<int, string>
     */
    public function subscribeTopics(string $token, array $topics): array
    {
        $db = $this->tenantConnection();
        $device = $db->table('push_devices')->where('token', trim($token))->first();

        if (! $device) {
            throw new InvalidArgumentException('Token d\'appareil Push introuvable.');
        }

        $now = now()->toIso8601String();

        foreach ($topics as $rawTopic) {
            $topic = $this->sanitizeTopic($rawTopic);
            $db->table('push_topics')->insertOrIgnore([
                'device_id' => $device->id,
                'topic' => $topic,
                'created_at' => $now,
            ]);
        }

        $all = $db->table('push_topics')
            ->where('device_id', $device->id)
            ->orderBy('topic')
            ->pluck('topic')
            ->all();

        return array_values(array_map('strval', $all));
    }

    /**
     * Unsubscribe a registered device from one or more topics.
     *
     * @param  array<int, string>  $topics
     * @return array<int, string>
     */
    public function unsubscribeTopics(string $token, array $topics): array
    {
        $db = $this->tenantConnection();
        $device = $db->table('push_devices')->where('token', trim($token))->first();

        if (! $device) {
            throw new InvalidArgumentException('Token d\'appareil Push introuvable.');
        }

        $cleanTopics = array_map(fn (string $t): string => $this->sanitizeTopic($t), $topics);

        $db->table('push_topics')
            ->where('device_id', $device->id)
            ->whereIn('topic', $cleanTopics)
            ->delete();

        $all = $db->table('push_topics')
            ->where('device_id', $device->id)
            ->orderBy('topic')
            ->pluck('topic')
            ->all();

        return array_values(array_map('strval', $all));
    }

    /**
     * Retrieve non-expired, unacknowledged Store & Forward messages for a device (`since_seq`).
     *
     * @return array<int, array<string, mixed>>
     */
    public function getPendingMessages(string $token, int $sinceSeq = 0, int $limit = 50): array
    {
        $db = $this->tenantConnection();
        $device = $db->table('push_devices')->where('token', trim($token))->first();

        if (! $device) {
            throw new InvalidArgumentException('Token d\'appareil Push introuvable.');
        }

        $now = now()->toIso8601String();
        $safeLimit = max(1, min(200, $limit));
        $effectiveSinceSeq = max($sinceSeq, 0);

        $db->table('push_devices')
            ->where('id', $device->id)
            ->update(['last_seen_at' => $now, 'updated_at' => $now]);

        // Mark expired queued rows cleanly
        $db->table('push_messages')
            ->where('device_id', $device->id)
            ->whereIn('status', ['queued', 'delivered'])
            ->where('expires_at', '<=', $now)
            ->update(['status' => 'expired']);

        $rows = $db->table('push_messages')
            ->where('device_id', $device->id)
            ->whereIn('status', ['queued', 'delivered'])
            ->where('seq', '>', $effectiveSinceSeq)
            ->where('expires_at', '>', $now)
            ->orderBy('seq')
            ->limit($safeLimit)
            ->get();

        return $rows->map(fn (stdClass $row): array => $this->formatMessageRow($row))->all();
    }

    /**
     * Acknowledge delivered push messages and advance `last_seq_acked` on the device.
     *
     * @param  array<int, string>  $messageIds
     */
    public function acknowledgeMessages(string $token, array $messageIds = [], ?int $upToSeq = null): int
    {
        $db = $this->tenantConnection();
        $device = $db->table('push_devices')->where('token', trim($token))->first();

        if (! $device) {
            throw new InvalidArgumentException('Token d\'appareil Push introuvable.');
        }

        $now = now()->toIso8601String();
        $query = $db->table('push_messages')
            ->where('device_id', $device->id)
            ->whereIn('status', ['queued', 'delivered']);

        if ($messageIds !== []) {
            $query->whereIn('id', $messageIds);
        } elseif ($upToSeq !== null && $upToSeq > 0) {
            $query->where('seq', '<=', $upToSeq);
        } else {
            return 0;
        }

        $maxSeq = (int) ((clone $query)->max('seq') ?? 0);
        $updated = $query->update([
            'status' => 'acked',
            'acked_at' => $now,
        ]);

        $newAckedSeq = max((int) ($device->last_seq_acked ?? 0), $maxSeq, $upToSeq ?? 0);

        $db->table('push_devices')
            ->where('id', $device->id)
            ->update([
                'last_seq_acked' => $newAckedSeq,
                'last_seen_at' => $now,
                'updated_at' => $now,
            ]);

        return $updated;
    }

    /**
     * Verify whether a `zb_push_...` token exists in the currently connected tenant database.
     */
    public function deviceTokenExists(string $token): bool
    {
        return $this->tenantConnection()
            ->table('push_devices')
            ->where('token', trim($token))
            ->exists();
    }

    /**
     * Send a push notification (FCM-like API) to a token, list of tokens, topic, user_id, or all devices.
     *
     * @param  array<string, mixed>  $payload
     * @return array{
     *     batch_id: string,
     *     targeted: int,
     *     delivered_live: int,
     *     dispatched_webpush: int,
     *     queued: int,
     *     failed: int,
     *     pruned_devices: int
     * }
     */
    public function send(App $app, array $payload): array
    {
        $settings = $app->pushSettings();

        if (! $settings['enabled']) {
            throw new InvalidArgumentException('Zenbase Push est désactivé pour cette application.');
        }

        $to = is_array($payload['to'] ?? null) ? $payload['to'] : [];
        $devices = $this->resolveTargetDevices($to);
        $batchId = (string) Str::uuid();

        if ($devices === []) {
            return [
                'batch_id' => $batchId,
                'targeted' => 0,
                'delivered_live' => 0,
                'dispatched_webpush' => 0,
                'queued' => 0,
                'failed' => 0,
                'pruned_devices' => 0,
            ];
        }

        $notification = is_array($payload['notification'] ?? null) ? $payload['notification'] : [];
        $title = is_string($notification['title'] ?? null) ? mb_substr(trim($notification['title']), 0, 255) : null;
        $body = is_string($notification['body'] ?? null) ? trim($notification['body']) : null;
        $icon = is_string($notification['icon'] ?? null) ? mb_substr(trim($notification['icon']), 0, 512) : null;
        $clickAction = is_string($notification['click_action'] ?? null) ? mb_substr(trim($notification['click_action']), 0, 512) : null;
        $data = is_array($payload['data'] ?? null) ? $payload['data'] : [];
        $priority = ($payload['priority'] ?? 'normal') === 'high' ? 'high' : 'normal';

        $ttl = isset($payload['ttl']) && is_numeric($payload['ttl'])
            ? max(60, min(2419200, (int) $payload['ttl']))
            : $settings['default_ttl_seconds'];

        if ($title === null && $body === null && $data === []) {
            throw new InvalidArgumentException('Une notification doit contenir au moins un titre, un corps ou un payload `data`.');
        }

        $db = $this->tenantConnection();
        $now = now();
        $nowIso = $now->toIso8601String();
        $expiresAtIso = $now->copy()->addSeconds($ttl)->toIso8601String();
        $currentMaxSeq = (int) ($db->table('push_messages')->max('seq') ?? 0);

        /** @var array<int, array<string, mixed>> $deliveryItems */
        $deliveryItems = [];
        $hasWebTargets = false;

        foreach ($devices as $device) {
            $currentMaxSeq++;
            $messageId = (string) Str::uuid();
            $platform = (string) $device->platform;
            $deviceToken = (string) $device->token;
            $subscription = is_string($device->subscription_json ?? null)
                ? json_decode($device->subscription_json, true)
                : null;

            $db->table('push_messages')->insert([
                'id' => $messageId,
                'seq' => $currentMaxSeq,
                'batch_id' => $batchId,
                'device_id' => (string) $device->id,
                'device_token' => $deviceToken,
                'title' => $title,
                'body' => $body,
                'icon' => $icon,
                'click_action' => $clickAction,
                'data' => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                'priority' => $priority,
                'status' => 'queued',
                'transport_used' => null,
                'error_message' => null,
                'expires_at' => $expiresAtIso,
                'delivered_at' => null,
                'acked_at' => null,
                'created_at' => $nowIso,
            ]);

            if ($platform === 'web' && is_array($subscription)) {
                $hasWebTargets = true;
            }

            $deliveryItems[] = [
                'message_id' => $messageId,
                'seq' => $currentMaxSeq,
                'device_token' => $deviceToken,
                'platform' => $platform,
                'subscription' => is_array($subscription) ? $subscription : null,
                'notification' => [
                    'title' => $title,
                    'body' => $body,
                    'icon' => $icon,
                    'click_action' => $clickAction,
                ],
                'data' => $data,
                'priority' => $priority,
                'ttl' => $ttl,
                'timestamp' => $nowIso,
            ];
        }

        $vapidPayload = null;
        if ($hasWebTargets && $settings['allow_web_push']) {
            $keys = $this->vapidKeyGenerator->ensureForApp($app);
            $vapidPayload = [
                'subject' => $settings['vapid_subject'],
                'public_key' => $keys['public_key'],
                'private_key' => $keys['private_key'],
            ];
        }

        $deliveryReport = $this->dispatchToNodeServer($app, $deliveryItems, $vapidPayload);

        $deliveredLiveIds = $deliveryReport['delivered_live_ids'];
        $webPushSentIds = $deliveryReport['webpush_sent_ids'];
        $failedMap = $deliveryReport['failed'];
        $goneTokens = $deliveryReport['gone_tokens'];

        if ($deliveredLiveIds !== []) {
            $db->table('push_messages')
                ->whereIn('id', $deliveredLiveIds)
                ->update([
                    'status' => 'delivered',
                    'transport_used' => 'ws',
                    'delivered_at' => $nowIso,
                ]);
        }

        if ($webPushSentIds !== []) {
            $db->table('push_messages')
                ->whereIn('id', $webPushSentIds)
                ->update([
                    'status' => 'delivered',
                    'transport_used' => 'webpush',
                    'delivered_at' => $nowIso,
                ]);
        }

        foreach ($failedMap as $msgId => $errorMsg) {
            $db->table('push_messages')
                ->where('id', $msgId)
                ->update([
                    'status' => 'failed',
                    'error_message' => mb_substr($errorMsg, 0, 500),
                ]);
        }

        $prunedDevices = 0;
        foreach ($goneTokens as $goneToken) {
            if ($this->unregisterDevice($goneToken)) {
                $prunedDevices++;
            }
        }

        $targeted = count($devices);
        $deliveredLive = count($deliveredLiveIds);
        $dispatchedWebPush = count($webPushSentIds);
        $failed = count($failedMap);
        $queued = max(0, $targeted - $deliveredLive - $dispatchedWebPush - $failed);

        app(DashboardRealtimeService::class)->notifyAppDashboard(
            app: $app,
            topic: 'push',
            event: 'message.sent',
            payload: ['batch_id' => $batchId, 'targeted' => $targeted],
            throttleSeconds: 1,
        );

        return [
            'batch_id' => $batchId,
            'targeted' => $targeted,
            'delivered_live' => $deliveredLive,
            'dispatched_webpush' => $dispatchedWebPush,
            'queued' => $queued,
            'failed' => $failed,
            'pruned_devices' => $prunedDevices,
        ];
    }

    /**
     * Deliver an incoming raw UnifiedPush HTTP POST payload to a registered device token.
     *
     * @return array<string, mixed>
     */
    public function deliverUnifiedPush(App $app, string $deviceToken, string $rawBody, string $contentType = 'application/octet-stream'): array
    {
        $settings = $app->pushSettings();

        if (! $settings['enabled'] || ! $settings['allow_unifiedpush']) {
            throw new InvalidArgumentException('La passerelle UnifiedPush est désactivée pour cette application.');
        }

        if (! $this->deviceTokenExists($deviceToken)) {
            throw new InvalidArgumentException('Appareil UnifiedPush introuvable.');
        }

        $decodedJson = json_decode($rawBody, true);
        $notification = [];
        $data = [
            'unifiedpush' => true,
            'content_type' => $contentType,
        ];

        if (is_array($decodedJson)) {
            if (is_string($decodedJson['title'] ?? null)) {
                $notification['title'] = $decodedJson['title'];
            }
            if (is_string($decodedJson['message'] ?? null)) {
                $notification['body'] = $decodedJson['message'];
            } elseif (is_string($decodedJson['body'] ?? null)) {
                $notification['body'] = $decodedJson['body'];
            }
            $data['payload'] = $decodedJson;
        } else {
            $data['raw_base64'] = base64_encode($rawBody);
            if (mb_check_encoding($rawBody, 'UTF-8') && trim($rawBody) !== '') {
                $notification['body'] = mb_substr(trim($rawBody), 0, 500);
            }
        }

        return $this->send($app, [
            'to' => ['token' => $deviceToken],
            'notification' => $notification,
            'data' => $data,
            'priority' => 'high',
        ]);
    }

    /**
     * Return dashboard overview metrics, devices, topics, and recent push messages for the connected tenant.
     *
     * @return array{
     *     stats: array{devices_count: int, topics_count: int, delivered_count: int, queued_count: int, failed_count: int},
     *     devices: array<int, array<string, mixed>>,
     *     topics: array<int, array{topic: string, subscribers_count: int}>,
     *     recent_messages: array<int, array<string, mixed>>
     * }
     */
    public function getDashboardOverview(): array
    {
        $db = $this->tenantConnection();

        $devicesCount = (int) $db->table('push_devices')->count();
        $topicsCount = (int) $db->table('push_topics')->distinct()->count('topic');
        $deliveredCount = (int) $db->table('push_messages')->whereIn('status', ['delivered', 'acked'])->count();
        $queuedCount = (int) $db->table('push_messages')->where('status', 'queued')->count();
        $failedCount = (int) $db->table('push_messages')->where('status', 'failed')->count();

        $deviceRows = $db->table('push_devices')
            ->orderByDesc('updated_at')
            ->limit(50)
            ->get();

        $deviceIds = $deviceRows->pluck('id')->all();
        $topicMap = [];

        if ($deviceIds !== []) {
            $topicRows = $db->table('push_topics')
                ->whereIn('device_id', $deviceIds)
                ->get();

            foreach ($topicRows as $row) {
                $topicMap[(string) $row->device_id][] = (string) $row->topic;
            }
        }

        $devices = $deviceRows->map(fn (object $row): array => [
            'id' => (string) $row->id,
            'token' => (string) $row->token,
            'user_id' => $row->user_id !== null ? (string) $row->user_id : null,
            'platform' => (string) $row->platform,
            'device_name' => $row->device_name !== null ? (string) $row->device_name : null,
            'topics' => $topicMap[(string) $row->id] ?? [],
            'last_seq_acked' => (int) ($row->last_seq_acked ?? 0),
            'last_seen_at' => $row->last_seen_at !== null ? (string) $row->last_seen_at : null,
            'created_at' => $row->created_at !== null ? (string) $row->created_at : null,
        ])->all();

        $topics = $db->table('push_topics')
            ->selectRaw('topic, COUNT(*) as subscribers_count')
            ->groupBy('topic')
            ->orderByDesc('subscribers_count')
            ->limit(30)
            ->get()
            ->map(static fn (object $row): array => [
                'topic' => (string) $row->topic,
                'subscribers_count' => (int) $row->subscribers_count,
            ])
            ->all();

        $recentMessages = $db->table('push_messages')
            ->orderByDesc('seq')
            ->limit(40)
            ->get()
            ->map(fn (stdClass $row): array => $this->formatMessageRow($row))
            ->all();

        return [
            'stats' => [
                'devices_count' => $devicesCount,
                'topics_count' => $topicsCount,
                'delivered_count' => $deliveredCount,
                'queued_count' => $queuedCount,
                'failed_count' => $failedCount,
            ],
            'devices' => $devices,
            'topics' => $topics,
            'recent_messages' => $recentMessages,
        ];
    }

    /**
     * Resolve deduplicated target device rows from an FCM-like `to` selector.
     *
     * @param  array<string, mixed>  $to
     * @return array<int, stdClass>
     */
    private function resolveTargetDevices(array $to): array
    {
        $db = $this->tenantConnection();

        if (! empty($to['all'])) {
            return $db->table('push_devices')->limit(5000)->get()->all();
        }

        $query = $db->table('push_devices');
        $hasSelector = false;

        if (is_string($to['token'] ?? null) && trim($to['token']) !== '') {
            $query->where('token', trim($to['token']));
            $hasSelector = true;
        } elseif (is_array($to['tokens'] ?? null) && $to['tokens'] !== []) {
            $tokens = array_slice(
                array_values(array_unique(array_filter(array_map('strval', $to['tokens'])))),
                0,
                500,
            );
            $query->whereIn('token', $tokens);
            $hasSelector = true;
        } elseif (is_string($to['topic'] ?? null) && trim($to['topic']) !== '') {
            $topic = $this->sanitizeTopic($to['topic']);
            $deviceIds = $db->table('push_topics')
                ->where('topic', $topic)
                ->pluck('device_id')
                ->all();

            if ($deviceIds === []) {
                return [];
            }

            $query->whereIn('id', $deviceIds);
            $hasSelector = true;
        } elseif (is_string($to['user_id'] ?? null) && trim($to['user_id']) !== '') {
            $query->where('user_id', trim($to['user_id']));
            $hasSelector = true;
        }

        if (! $hasSelector) {
            throw new InvalidArgumentException(
                'Cible `to` invalide : fournissez `token`, `tokens`, `topic`, `user_id` ou `all: true`.',
            );
        }

        return $query->get()->all();
    }

    /**
     * Dispatch a signed HMAC delivery batch to the Node.js Realtime/Push server.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @param  array{subject: string, public_key: string, private_key: string}|null  $vapid
     * @return array{
     *     delivered_live_ids: array<int, string>,
     *     webpush_sent_ids: array<int, string>,
     *     gone_tokens: array<int, string>,
     *     failed: array<string, string>
     * }
     */
    private function dispatchToNodeServer(App $app, array $items, ?array $vapid): array
    {
        $emptyResult = [
            'delivered_live_ids' => [],
            'webpush_sent_ids' => [],
            'gone_tokens' => [],
            'failed' => [],
        ];

        if (! $this->realtimePublisher->isServerConfigured()) {
            return $emptyResult;
        }

        $internalUrl = rtrim(trim((string) config('zenbase.realtime.internal_url', '')), '/');
        $secret = trim((string) config('zenbase.realtime.secret', ''));
        $timestamp = (string) now()->timestamp;

        $body = [
            'app_id' => $app->id,
            'vapid' => $vapid,
            'items' => $items,
        ];

        $rawBody = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $signature = $this->realtimePublisher->signInternalPayload($secret, $timestamp, $rawBody);

        try {
            $response = Http::timeout(5.0)
                ->acceptJson()
                ->withHeaders([
                    'X-Zenbase-Timestamp' => $timestamp,
                    'X-Zenbase-Signature' => "sha256={$signature}",
                ])
                ->withBody($rawBody, 'application/json')
                ->post("{$internalUrl}/internal/push/deliver");

            if (! $response->successful()) {
                Log::warning('Zenbase Push internal delivery returned non-2xx.', [
                    'status' => $response->status(),
                    'app_id' => $app->id,
                ]);

                return $emptyResult;
            }

            $json = $response->json();

            if (! is_array($json)) {
                return $emptyResult;
            }

            $failed = [];
            if (is_array($json['failed'] ?? null)) {
                foreach ($json['failed'] as $msgId => $err) {
                    if (is_string($msgId)) {
                        $failed[$msgId] = is_string($err) ? $err : 'Delivery error';
                    }
                }
            }

            return [
                'delivered_live_ids' => array_values(array_filter(
                    is_array($json['delivered_live_ids'] ?? null) ? $json['delivered_live_ids'] : [],
                    'is_string',
                )),
                'webpush_sent_ids' => array_values(array_filter(
                    is_array($json['webpush_sent_ids'] ?? null) ? $json['webpush_sent_ids'] : [],
                    'is_string',
                )),
                'gone_tokens' => array_values(array_filter(
                    is_array($json['gone_tokens'] ?? null) ? $json['gone_tokens'] : [],
                    'is_string',
                )),
                'failed' => $failed,
            ];
        } catch (Throwable $exception) {
            Log::warning('Zenbase Push internal delivery failed.', [
                'message' => $exception->getMessage(),
                'app_id' => $app->id,
            ]);

            return $emptyResult;
        }
    }

    /**
     * Format a raw `push_messages` database row into a clean API response shape.
     *
     * @return array<string, mixed>
     */
    private function formatMessageRow(stdClass $row): array
    {
        $decodedData = is_string($row->data ?? null)
            ? (json_decode($row->data, true) ?? [])
            : [];

        return [
            'id' => (string) $row->id,
            'seq' => (int) $row->seq,
            'batch_id' => (string) $row->batch_id,
            'device_token' => (string) $row->device_token,
            'notification' => [
                'title' => $row->title !== null ? (string) $row->title : null,
                'body' => $row->body !== null ? (string) $row->body : null,
                'icon' => $row->icon !== null ? (string) $row->icon : null,
                'click_action' => $row->click_action !== null ? (string) $row->click_action : null,
            ],
            'data' => is_array($decodedData) ? $decodedData : [],
            'priority' => (string) ($row->priority ?? 'normal'),
            'status' => (string) ($row->status ?? 'queued'),
            'transport_used' => $row->transport_used !== null ? (string) $row->transport_used : null,
            'error_message' => $row->error_message !== null ? (string) $row->error_message : null,
            'expires_at' => $row->expires_at !== null ? (string) $row->expires_at : null,
            'delivered_at' => $row->delivered_at !== null ? (string) $row->delivered_at : null,
            'acked_at' => $row->acked_at !== null ? (string) $row->acked_at : null,
            'created_at' => $row->created_at !== null ? (string) $row->created_at : null,
        ];
    }

    private function sanitizeTopic(string $topic): string
    {
        $clean = trim($topic);

        if ($clean === '' || preg_match('/^[a-zA-Z0-9_.-]{1,64}$/', $clean) !== 1) {
            throw new InvalidArgumentException("Nom de topic Push invalide : [{$topic}].");
        }

        return $clean;
    }

    private function tenantConnection(): ConnectionInterface
    {
        return DB::connection('tenant');
    }
}
