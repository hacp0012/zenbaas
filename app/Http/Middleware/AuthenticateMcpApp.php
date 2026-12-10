<?php

namespace App\Http\Middleware;

use App\Mcp\OAuth\McpOAuthService;
use App\Mcp\Support\McpAppContext;
use App\Models\App;
use App\Models\McpOAuthToken;
use App\Services\AppGatewayCacheService;
use App\Services\RedisWriteBufferService;
use App\Services\TenantManagerService;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateMcpApp
{
    public function __construct(
        public TenantManagerService $tenantManager,
        public McpAppContext $mcpContext,
        public McpOAuthService $oauthService,
        public AppGatewayCacheService $gatewayCache,
        public RedisWriteBufferService $writeBuffer,
    ) {}

    /**
     * Authenticate an incoming MCP request using either a native OAuth 2.1 Bearer token (`zb_mcp_...`)
     * or the application's static secret API key (`zb_sec_...`).
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $credential = $this->extractCredential($request);

        if ($credential === null) {
            return $this->errorResponse(
                $request,
                401,
                -32001,
                'Authentification MCP requise. Connectez-vous via OAuth 2.1 ou fournissez Authorization: Bearer zb_sec_... ou l\'en-tête X-Zenbase-Api-Key.',
            );
        }

        if (str_starts_with($credential, 'zb_pub_')) {
            return $this->errorResponse(
                $request,
                403,
                -32003,
                'Les clés publiques (zb_pub_...) ne sont pas autorisées sur le serveur MCP. Utilisez OAuth 2.1 ou la clé secrète (zb_sec_...) de votre application.',
            );
        }

        $scopedAppParam = $request->route('app');
        $scopedAppId = is_string($scopedAppParam) && trim($scopedAppParam) !== '' ? trim($scopedAppParam) : null;

        $oauthToken = null;
        $authRole = 'secret';

        if (str_starts_with($credential, McpOAuthService::ACCESS_TOKEN_PREFIX)) {
            $oauthToken = $this->oauthService->resolveAccessToken($credential);

            if (! $oauthToken instanceof McpOAuthToken || ! $oauthToken->app instanceof App) {
                return $this->errorResponse(
                    $request,
                    401,
                    -32001,
                    'Token OAuth MCP invalide, révoqué ou expiré.',
                );
            }

            $app = $oauthToken->app;
            $authRole = 'oauth';

            if ($scopedAppId !== null && $app->id !== $scopedAppId) {
                return $this->errorResponse(
                    $request,
                    403,
                    -32003,
                    'Ce token OAuth MCP est lié à une autre application Zenbase.',
                );
            }

            $request->attributes->set('mcp_oauth_token_id', $oauthToken->id);
        } else {
            $resolved = $this->gatewayCache->resolveByApiKey($credential);

            if ($resolved === null) {
                return $this->errorResponse(
                    $request,
                    401,
                    -32001,
                    'Clé d\'API secrète invalide.',
                );
            }

            if ($resolved['role'] === 'public') {
                return $this->errorResponse(
                    $request,
                    403,
                    -32003,
                    'Les clés publiques ne sont pas autorisées sur le serveur MCP. Utilisez OAuth 2.1 ou la clé secrète (zb_sec_...) de votre application.',
                );
            }

            $app = $resolved['app'];

            if ($scopedAppId !== null && $app->id !== $scopedAppId) {
                return $this->errorResponse(
                    $request,
                    403,
                    -32003,
                    'Cette clé secrète ne correspond pas à l\'application ciblée par cette URL MCP.',
                );
            }
        }

        $request->attributes->set('current_app', $app);
        $request->attributes->set('api_key_role', $authRole);

        if ($app->user !== null && $app->user->isSuspendedOrExpired()) {
            return $this->errorResponse(
                $request,
                403,
                -32003,
                'Le compte propriétaire de cette application est suspendu ou expiré.',
            );
        }

        if (! $app->mcpSettings()['enabled']) {
            return $this->errorResponse(
                $request,
                403,
                -32003,
                'Le serveur MCP est désactivé pour cette application. Activez-le dans le Dashboard Zenbase.',
            );
        }

        if ($oauthToken instanceof McpOAuthToken) {
            $this->oauthService->touchTokenUsage($oauthToken);
        }

        $this->tenantManager->connect($app);
        $this->mcpContext->setApp($app);

        $this->writeBuffer->recordApiCall($app);

        return $next($request);
    }

    /**
     * Extract an OAuth bearer token or API key from standard Bearer or Zenbase headers.
     */
    private function extractCredential(Request $request): ?string
    {
        $bearer = $request->bearerToken();

        if (is_string($bearer) && trim($bearer) !== '') {
            return trim($bearer);
        }

        $headerKey = $request->header('X-Zenbase-Api-Key') ?? $request->header('X-API-Key');

        if (is_string($headerKey) && trim($headerKey) !== '') {
            return trim($headerKey);
        }

        return null;
    }

    /**
     * Build a JSON-RPC 2.0 compatible HTTP error response.
     */
    private function errorResponse(Request $request, int $status, int $code, string $message): JsonResponse
    {
        $decoded = json_decode((string) $request->getContent(), true);
        $requestId = is_array($decoded) && (is_int($decoded['id'] ?? null) || is_string($decoded['id'] ?? null))
            ? $decoded['id']
            : null;

        return response()->json([
            'jsonrpc' => '2.0',
            'id' => $requestId,
            'error' => [
                'code' => $code,
                'message' => $message,
            ],
        ], $status);
    }
}
