<?php

namespace App\Http\Middleware;

use App\Models\App;
use App\Services\AppGatewayCacheService;
use App\Services\RedisWriteBufferService;
use App\Services\TenantManagerService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthenticatePushSender
{
    public function __construct(
        public TenantManagerService $tenantManager,
        public AppGatewayCacheService $gatewayCache,
        public RedisWriteBufferService $writeBuffer,
    ) {}

    /**
     * Authenticate a Push notification sender using the dedicated `zb_push_key_...` key
     * (or optionally `zb_sec_...` / `zb_pub_...` according to the application's push settings).
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $pushKey = $this->extractPushKey($request);
        $apiKey = $this->extractApiKey($request);

        $app = null;
        $senderRole = null;

        if ($pushKey !== null) {
            $resolved = $this->gatewayCache->resolveByPushKey($pushKey);
            $app = $resolved['app'] ?? null;
            $senderRole = 'push_key';
        } elseif ($apiKey !== null) {
            $resolved = $this->gatewayCache->resolveByApiKey($apiKey);
            $app = $resolved['app'] ?? null;
            $senderRole = $resolved['role'] ?? null;
        } else {
            return response()->json([
                'data' => null,
                'error' => 'Clé Push manquante. Fournissez l\'en-tête X-Zenbase-Push-Key (zb_push_key_...) ou Authorization: Bearer zb_push_key_....',
            ], 401);
        }

        if (! $app instanceof App || $senderRole === null) {
            return response()->json([
                'data' => null,
                'error' => 'Clé Push ou clé API invalide.',
            ], 401);
        }

        if ($app->user && $app->user->is_suspended) {
            return response()->json([
                'data' => null,
                'error' => 'Le compte propriétaire de cette application est suspendu.',
            ], 403);
        }

        $settings = $app->pushSettings();

        if (! $settings['enabled']) {
            return response()->json([
                'data' => null,
                'error' => 'Le module Zenbase Push est désactivé pour cette application.',
            ], 403);
        }

        if ($senderRole === 'secret' && ! $settings['allow_secret_key_send']) {
            return response()->json([
                'data' => null,
                'error' => 'L\'envoi Push avec la clé secrète globale est désactivé. Utilisez la clé serveur Push dédiée (zb_push_key_...).',
            ], 403);
        }

        if ($senderRole === 'public' && ! $settings['allow_public_key_send']) {
            return response()->json([
                'data' => null,
                'error' => 'L\'envoi Push avec la clé publique (zb_pub_...) est refusé. Utilisez la clé serveur Push dédiée (zb_push_key_...).',
            ], 403);
        }

        $request->attributes->set('current_app', $app);
        $request->attributes->set('api_key_role', $senderRole);

        $this->writeBuffer->recordApiCall($app);
        $this->tenantManager->connect($app);

        return $next($request);
    }

    private function extractPushKey(Request $request): ?string
    {
        $explicit = $request->header('X-Zenbase-Push-Key');

        if ($explicit && trim($explicit) !== '') {
            return trim($explicit);
        }

        $bearer = $request->bearerToken();

        if ($bearer && str_starts_with($bearer, 'zb_push_key_')) {
            return trim($bearer);
        }

        return null;
    }

    private function extractApiKey(Request $request): ?string
    {
        $headerKey = $request->header('X-Zenbase-Api-Key') ?? $request->header('X-API-Key');

        if ($headerKey && trim($headerKey) !== '') {
            return trim($headerKey);
        }

        $bearer = $request->bearerToken();

        if ($bearer && (str_starts_with($bearer, 'zb_pub_') || str_starts_with($bearer, 'zb_sec_'))) {
            return trim($bearer);
        }

        return null;
    }
}
