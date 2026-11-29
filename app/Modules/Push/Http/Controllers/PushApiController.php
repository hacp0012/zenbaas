<?php

namespace App\Modules\Push\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\App;
use App\Modules\Auth\Models\TenantUser;
use App\Modules\Push\Services\PushService;
use App\Modules\Push\Services\VapidKeyGenerator;
use App\Services\TenantManagerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class PushApiController extends Controller
{
    public function __construct(
        public PushService $pushService,
        public VapidKeyGenerator $vapidKeyGenerator,
        public TenantManagerService $tenantManager,
    ) {}

    /**
     * Return public Push configuration for client SDKs (enabled status, VAPID public key, capabilities).
     */
    public function config(Request $request): JsonResponse
    {
        /** @var App $app */
        $app = $request->attributes->get('current_app');
        $settings = $app->pushSettings();

        if (! $settings['enabled']) {
            return response()->json([
                'data' => [
                    'enabled' => false,
                    'vapid_public_key' => null,
                    'capabilities' => [
                        'web_push' => false,
                        'ws_push' => false,
                        'unifiedpush' => false,
                    ],
                ],
                'error' => null,
            ]);
        }

        $vapidPublicKey = $settings['vapid_public_key'];

        if ($settings['allow_web_push'] && $vapidPublicKey === null) {
            $pair = $this->vapidKeyGenerator->ensureForApp($app);
            $vapidPublicKey = $pair['public_key'];
        }

        return response()->json([
            'data' => [
                'enabled' => true,
                'vapid_public_key' => $settings['allow_web_push'] ? $vapidPublicKey : null,
                'require_auth_to_register' => $settings['require_auth_to_register'],
                'capabilities' => [
                    'web_push' => $settings['allow_web_push'],
                    'ws_push' => $settings['allow_ws_push'],
                    'unifiedpush' => $settings['allow_unifiedpush'],
                ],
            ],
            'error' => null,
        ]);
    }

    /**
     * Register or refresh a device and return its sovereign `zb_push_...` token.
     */
    public function register(Request $request): JsonResponse
    {
        /** @var App $app */
        $app = $request->attributes->get('current_app');
        $role = (string) $request->attributes->get('api_key_role', 'public');
        /** @var TenantUser|null $tenantUser */
        $tenantUser = $request->attributes->get('current_tenant_user');

        $settings = $app->pushSettings();

        if (! $settings['enabled']) {
            return response()->json([
                'data' => null,
                'error' => 'Le module Zenbase Push est désactivé pour cette application.',
            ], 403);
        }

        if ($settings['require_auth_to_register'] && $role !== 'secret' && ! $tenantUser instanceof TenantUser) {
            return response()->json([
                'data' => null,
                'error' => 'Une session utilisateur authentifiée (zb_token_...) est requise pour enregistrer un appareil Push.',
            ], 401);
        }

        $validated = $request->validate([
            'platform' => ['nullable', 'string', 'max:32'],
            'device_name' => ['nullable', 'string', 'max:160'],
            'existing_token' => ['nullable', 'string', 'max:120'],
            'subscription' => ['nullable', 'array'],
            'metadata' => ['nullable', 'array'],
        ]);

        try {
            $device = $this->pushService->registerDevice($app, $validated, $tenantUser);
        } catch (InvalidArgumentException $exception) {
            return response()->json([
                'data' => null,
                'error' => $exception->getMessage(),
            ], 422);
        }

        return response()->json([
            'data' => $device,
            'error' => null,
        ], 201);
    }

    /**
     * Unregister a device by its `zb_push_...` token.
     */
    public function unregister(string $token): JsonResponse
    {
        $deleted = $this->pushService->unregisterDevice($token);

        return response()->json([
            'data' => ['deleted' => $deleted, 'token' => $token],
            'error' => null,
        ]);
    }

    /**
     * Subscribe a device to one or more Push topics.
     */
    public function subscribeTopic(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'token' => ['required', 'string', 'max:120'],
            'topic' => ['nullable', 'string', 'max:64'],
            'topics' => ['nullable', 'array', 'max:50'],
            'topics.*' => ['string', 'max:64'],
        ]);

        $topics = [];
        if (is_string($validated['topic'] ?? null) && trim($validated['topic']) !== '') {
            $topics[] = trim($validated['topic']);
        }
        if (is_array($validated['topics'] ?? null)) {
            foreach ($validated['topics'] as $t) {
                $topics[] = (string) $t;
            }
        }

        if ($topics === []) {
            return response()->json([
                'data' => null,
                'error' => 'Fournissez `topic` ou `topics` (tableau non vide).',
            ], 422);
        }

        try {
            $subscribed = $this->pushService->subscribeTopics((string) $validated['token'], $topics);
        } catch (InvalidArgumentException $exception) {
            return response()->json([
                'data' => null,
                'error' => $exception->getMessage(),
            ], 422);
        }

        return response()->json([
            'data' => ['topics' => $subscribed],
            'error' => null,
        ]);
    }

    /**
     * Unsubscribe a device from one or more Push topics.
     */
    public function unsubscribeTopic(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'token' => ['required', 'string', 'max:120'],
            'topic' => ['nullable', 'string', 'max:64'],
            'topics' => ['nullable', 'array', 'max:50'],
            'topics.*' => ['string', 'max:64'],
        ]);

        $topics = [];
        if (is_string($validated['topic'] ?? null) && trim($validated['topic']) !== '') {
            $topics[] = trim($validated['topic']);
        }
        if (is_array($validated['topics'] ?? null)) {
            foreach ($validated['topics'] as $t) {
                $topics[] = (string) $t;
            }
        }

        if ($topics === []) {
            return response()->json([
                'data' => null,
                'error' => 'Fournissez `topic` ou `topics` (tableau non vide).',
            ], 422);
        }

        try {
            $remaining = $this->pushService->unsubscribeTopics((string) $validated['token'], $topics);
        } catch (InvalidArgumentException $exception) {
            return response()->json([
                'data' => null,
                'error' => $exception->getMessage(),
            ], 422);
        }

        return response()->json([
            'data' => ['topics' => $remaining],
            'error' => null,
        ]);
    }

    /**
     * Fetch queued/undelivered Store & Forward messages for a reconnecting device (`since_seq`).
     */
    public function pending(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'token' => ['required', 'string', 'max:120'],
            'since_seq' => ['nullable', 'integer', 'min:0'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);

        try {
            $messages = $this->pushService->getPendingMessages(
                token: (string) $validated['token'],
                sinceSeq: (int) ($validated['since_seq'] ?? 0),
                limit: (int) ($validated['limit'] ?? 50),
            );
        } catch (InvalidArgumentException $exception) {
            return response()->json([
                'data' => null,
                'error' => $exception->getMessage(),
            ], 404);
        }

        return response()->json([
            'data' => $messages,
            'error' => null,
            'meta' => [
                'count' => count($messages),
            ],
        ]);
    }

    /**
     * Acknowledge receipt of one or more Store & Forward push messages.
     */
    public function ack(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'token' => ['required', 'string', 'max:120'],
            'message_ids' => ['nullable', 'array', 'max:200'],
            'message_ids.*' => ['string', 'max:64'],
            'up_to_seq' => ['nullable', 'integer', 'min:1'],
        ]);

        try {
            $acked = $this->pushService->acknowledgeMessages(
                token: (string) $validated['token'],
                messageIds: is_array($validated['message_ids'] ?? null)
                    ? array_map('strval', $validated['message_ids'])
                    : [],
                upToSeq: isset($validated['up_to_seq']) ? (int) $validated['up_to_seq'] : null,
            );
        } catch (InvalidArgumentException $exception) {
            return response()->json([
                'data' => null,
                'error' => $exception->getMessage(),
            ], 404);
        }

        return response()->json([
            'data' => ['acked' => $acked],
            'error' => null,
        ]);
    }

    /**
     * Send a push notification (FCM-like API) authenticated via `zb_push_key_...` (or configured key).
     */
    public function send(Request $request): JsonResponse
    {
        /** @var App $app */
        $app = $request->attributes->get('current_app');

        $validated = $request->validate([
            'to' => ['required', 'array'],
            'to.token' => ['nullable', 'string', 'max:120'],
            'to.tokens' => ['nullable', 'array', 'max:500'],
            'to.tokens.*' => ['string', 'max:120'],
            'to.topic' => ['nullable', 'string', 'max:64'],
            'to.user_id' => ['nullable', 'string', 'max:64'],
            'to.all' => ['nullable', 'boolean'],
            'notification' => ['nullable', 'array'],
            'notification.title' => ['nullable', 'string', 'max:255'],
            'notification.body' => ['nullable', 'string', 'max:4000'],
            'notification.icon' => ['nullable', 'string', 'max:512'],
            'notification.click_action' => ['nullable', 'string', 'max:512'],
            'data' => ['nullable', 'array'],
            'ttl' => ['nullable', 'integer', 'min:60', 'max:2419200'],
            'priority' => ['nullable', 'string', 'in:normal,high'],
        ]);

        try {
            $report = $this->pushService->send($app, $validated);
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
     * UnifiedPush Gateway discovery endpoint (`GET /api/v1/push/up/{app}/{deviceToken}`).
     */
    public function unifiedPushDiscovery(App $app, string $deviceToken): JsonResponse
    {
        $app->loadMissing('user');

        if ($app->user && $app->user->is_suspended) {
            return response()->json(['error' => 'Application suspended.'], 403);
        }

        $settings = $app->pushSettings();

        if (! $settings['enabled'] || ! $settings['allow_unifiedpush']) {
            return response()->json(['error' => 'UnifiedPush disabled.'], 403);
        }

        $this->tenantManager->connect($app);

        if (! $this->pushService->deviceTokenExists($deviceToken)) {
            return response()->json(['error' => 'Unknown UnifiedPush endpoint.'], 404);
        }

        return response()->json([
            'unifiedpush' => [
                'version' => 1,
            ],
        ]);
    }

    /**
     * UnifiedPush Gateway push delivery endpoint (`POST /api/v1/push/up/{app}/{deviceToken}`).
     */
    public function unifiedPushReceive(Request $request, App $app, string $deviceToken): JsonResponse
    {
        $app->loadMissing('user');

        if ($app->user && $app->user->is_suspended) {
            return response()->json(['error' => 'Application suspended.'], 403);
        }

        $this->tenantManager->connect($app);

        $rawBody = $request->getContent();
        $contentType = (string) ($request->header('Content-Type') ?? 'application/octet-stream');

        try {
            $report = $this->pushService->deliverUnifiedPush($app, $deviceToken, $rawBody, $contentType);
        } catch (InvalidArgumentException $exception) {
            return response()->json(['error' => $exception->getMessage()], 404);
        }

        return response()->json([
            'data' => $report,
            'error' => null,
        ], 201);
    }
}
