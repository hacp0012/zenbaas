<?php

namespace App\Http\Controllers\Dashboard;

use App\Concerns\AuthorizesAppOwnership;
use App\Http\Controllers\Controller;
use App\Models\App;
use App\Modules\Realtime\Services\RealtimePublisherService;
use App\Modules\Realtime\Services\RealtimeTokenService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class AppRealtimeController extends Controller
{
    use AuthorizesAppOwnership;

    public function __construct(
        public RealtimeTokenService $tokenService,
        public RealtimePublisherService $publisher,
    ) {}

    /**
     * Update the per-application Realtime (WebSocket & SSE) configuration.
     */
    public function update(Request $request, App $app): RedirectResponse
    {
        $this->ensureAppOwnership($request, $app);

        $ownerMaxConnections = $app->ownerMaxConnectionsLimit();

        $validated = $request->validate([
            'enabled' => ['required', 'boolean'],
            'allow_db_events' => ['required', 'boolean'],
            'allow_presence' => ['required', 'boolean'],
            'allow_broadcast' => ['required', 'boolean'],
            'require_auth' => ['required', 'boolean'],
            'allowed_collections' => ['nullable', 'array', 'max:100'],
            'allowed_collections.*' => ['string', 'max:64', 'regex:/^[a-zA-Z0-9_-]+$/'],
            'max_connections' => ['required', 'integer', 'min:1', "max:{$ownerMaxConnections}"],
            'max_payload_kb' => ['required', 'integer', 'min:1', 'max:256'],
        ], [
            'max_connections.max' => "Votre compte est limité à {$ownerMaxConnections} connexion(s) simultanée(s) par application.",
        ]);

        $collections = array_values(array_unique(array_map(
            static fn (mixed $item): string => trim((string) $item),
            is_array($validated['allowed_collections'] ?? null) ? $validated['allowed_collections'] : [],
        )));

        $settings = is_array($app->settings) ? $app->settings : [];
        $settings['realtime'] = [
            'enabled' => (bool) $validated['enabled'],
            'allow_db_events' => (bool) $validated['allow_db_events'],
            'allow_presence' => (bool) $validated['allow_presence'],
            'allow_broadcast' => (bool) $validated['allow_broadcast'],
            'require_auth' => (bool) $validated['require_auth'],
            'allowed_collections' => $collections,
            'max_connections' => (int) $validated['max_connections'],
            'max_payload_kb' => (int) $validated['max_payload_kb'],
        ];

        $app->update(['settings' => $settings]);

        $statusLabel = $settings['realtime']['enabled'] ? 'activé' : 'désactivé';

        return back()->with('success', "Configuration Realtime enregistrée — module {$statusLabel}.");
    }

    /**
     * Issue a short-lived signed connection ticket for the built-in Dashboard Live Inspector.
     */
    public function issueInspectorToken(Request $request, App $app): JsonResponse
    {
        $this->ensureAppOwnership($request, $app);

        if (! $this->tokenService->isConfigured()) {
            return response()->json([
                'data' => null,
                'error' => 'Le serveur Realtime n\'est pas configuré dans l\'environnement Laravel (ZENBASE_REALTIME_ENABLED / ZENBASE_REALTIME_SECRET).',
            ], 503);
        }

        if (! $app->realtimeSettings()['enabled']) {
            return response()->json([
                'data' => null,
                'error' => 'Activez d\'abord le module Realtime pour cette application avant de lancer l\'inspecteur live.',
            ], 403);
        }

        $ticket = $this->tokenService->issueToken(
            app: $app,
            role: 'secret',
            tenantUser: null,
            ttlSeconds: 300,
            bypassOriginCheck: true,
        );

        return response()->json([
            'data' => $ticket,
            'error' => null,
        ]);
    }

    /**
     * Send a test Broadcast event from the Dashboard Live Inspector.
     */
    public function sendTestBroadcast(Request $request, App $app): JsonResponse
    {
        $this->ensureAppOwnership($request, $app);

        if (! $this->publisher->isServerConfigured()) {
            return response()->json([
                'data' => null,
                'error' => 'Le serveur Realtime n\'est pas configuré sur cette instance.',
            ], 503);
        }

        $settings = $app->realtimeSettings();

        if (! $settings['enabled'] || ! $settings['allow_broadcast']) {
            return response()->json([
                'data' => null,
                'error' => 'Activez Realtime et la capacité Broadcast avant d\'envoyer un événement test.',
            ], 403);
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
                senderId: 'dashboard:'.$request->user()?->id,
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
                'error' => 'Le serveur Realtime Node.js est injoignable. Vérifiez qu\'il est démarré sur ZENBASE_REALTIME_INTERNAL_URL.',
            ], 502);
        }

        return response()->json([
            'data' => ['published' => true],
            'error' => null,
        ]);
    }
}
