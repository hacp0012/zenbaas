<?php

namespace App\Modules\Realtime\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\App;
use App\Modules\Auth\Models\TenantUser;
use App\Modules\Push\Services\PushService;
use App\Modules\Realtime\Services\RealtimePublisherService;
use App\Modules\Realtime\Services\RealtimeTokenService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class RealtimeApiController extends Controller
{
    public function __construct(
        public RealtimeTokenService $tokenService,
        public RealtimePublisherService $publisher,
        public PushService $pushService,
    ) {}

    /**
     * Issue a short-lived signed HMAC connection ticket for WebSocket or SSE clients.
     */
    public function issueToken(Request $request): JsonResponse
    {
        /** @var App $app */
        $app = $request->attributes->get('current_app');
        $role = (string) $request->attributes->get('api_key_role', 'public');
        /** @var TenantUser|null $tenantUser */
        $tenantUser = $request->attributes->get('current_tenant_user');

        if (! $this->tokenService->isConfigured()) {
            return response()->json([
                'data' => null,
                'error' => 'Le serveur Realtime n\'est pas configuré sur cette instance Zenbase.',
            ], 503);
        }

        $settings = $app->realtimeSettings();
        $pushSettings = $app->pushSettings();
        $requestedPushToken = is_string($request->input('push_token'))
            ? trim((string) $request->input('push_token'))
            : null;

        $verifiedPushToken = null;
        if ($requestedPushToken !== null && $requestedPushToken !== '') {
            if (! $pushSettings['enabled'] || ! $pushSettings['allow_ws_push']) {
                return response()->json([
                    'data' => null,
                    'error' => 'Le canal Push temps réel est désactivé pour cette application.',
                ], 403);
            }

            if (! $this->pushService->deviceTokenExists($requestedPushToken)) {
                return response()->json([
                    'data' => null,
                    'error' => 'Token d\'appareil Push introuvable.',
                ], 404);
            }

            $verifiedPushToken = $requestedPushToken;
        }

        if (! $settings['enabled'] && $verifiedPushToken === null) {
            return response()->json([
                'data' => null,
                'error' => 'Le module Realtime est désactivé pour cette application. Activez-le depuis le tableau de bord Zenbase.',
            ], 403);
        }

        if ($settings['enabled'] && $settings['require_auth'] && $verifiedPushToken === null && $role !== 'secret' && ! $tenantUser instanceof TenantUser) {
            return response()->json([
                'data' => null,
                'error' => 'Une session utilisateur authentifiée (zb_token_...) est requise pour se connecter au Realtime.',
            ], 401);
        }

        $ticket = $this->tokenService->issueToken(
            app: $app,
            role: $role,
            tenantUser: $tenantUser,
            pushDeviceToken: $verifiedPushToken,
        );

        return response()->json([
            'data' => $ticket,
            'error' => null,
        ]);
    }

    /**
     * Publish a broadcast event to a channel via the REST API (useful for servers and webhooks).
     */
    public function broadcast(Request $request): JsonResponse
    {
        /** @var App $app */
        $app = $request->attributes->get('current_app');
        $role = (string) $request->attributes->get('api_key_role', 'public');
        /** @var TenantUser|null $tenantUser */
        $tenantUser = $request->attributes->get('current_tenant_user');

        if (! $this->publisher->isServerConfigured()) {
            return response()->json([
                'data' => null,
                'error' => 'Le serveur Realtime n\'est pas configuré sur cette instance Zenbase.',
            ], 503);
        }

        $settings = $app->realtimeSettings();

        if (! $settings['enabled'] || ! $settings['allow_broadcast']) {
            return response()->json([
                'data' => null,
                'error' => 'La diffusion Broadcast Realtime est désactivée pour cette application.',
            ], 403);
        }

        if ($settings['require_auth'] && $role !== 'secret' && ! $tenantUser instanceof TenantUser) {
            return response()->json([
                'data' => null,
                'error' => 'Une session utilisateur authentifiée (zb_token_...) est requise pour publier un événement Broadcast.',
            ], 401);
        }

        $validated = $request->validate([
            'channel' => ['required', 'string', 'max:74'],
            'event' => ['required', 'string', 'max:64'],
            'payload' => ['nullable', 'array'],
        ]);

        try {
            $published = $this->publisher->publishBroadcast(
                app: $app,
                channel: (string) $validated['channel'],
                event: (string) $validated['event'],
                payload: is_array($validated['payload'] ?? null) ? $validated['payload'] : [],
                senderId: $tenantUser?->id,
                useDefer: false,
            );
        } catch (InvalidArgumentException $exception) {
            return response()->json([
                'data' => null,
                'error' => $exception->getMessage(),
            ], 422);
        }

        if (! $published) {
            return response()->json([
                'data' => null,
                'error' => 'Impossible de joindre le serveur Realtime pour diffuser cet événement.',
            ], 502);
        }

        return response()->json([
            'data' => [
                'published' => true,
                'channel' => (string) $validated['channel'],
                'event' => (string) $validated['event'],
            ],
            'error' => null,
        ]);
    }
}
