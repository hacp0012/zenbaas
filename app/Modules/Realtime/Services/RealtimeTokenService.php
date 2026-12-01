<?php

namespace App\Modules\Realtime\Services;

use App\Models\App;
use App\Modules\Auth\Models\TenantUser;
use App\Modules\Database\Rules\CollectionRulesService;
use App\Services\TenantManagerService;
use InvalidArgumentException;
use RuntimeException;

class RealtimeTokenService
{
    public function __construct(
        public ?CollectionRulesService $rulesService = null,
        public ?TenantManagerService $tenantManager = null,
    ) {}

    /**
     * Determine whether the Realtime server secret and URLs are configured on this platform.
     */
    public function isConfigured(): bool
    {
        return (bool) config('zenbase.realtime.enabled', false)
            && trim((string) config('zenbase.realtime.secret', '')) !== ''
            && trim((string) config('zenbase.realtime.public_url', '')) !== '';
    }

    /**
     * Resolve the public WebSocket endpoint URL (`ws://...` or `wss://...`).
     */
    public function publicWebSocketUrl(): string
    {
        $publicUrl = rtrim(trim((string) config('zenbase.realtime.public_url', 'http://localhost:6002')), '/');

        if (str_starts_with($publicUrl, 'https://')) {
            return 'wss://'.substr($publicUrl, 8).'/ws';
        }

        if (str_starts_with($publicUrl, 'http://')) {
            return 'ws://'.substr($publicUrl, 7).'/ws';
        }

        if (str_starts_with($publicUrl, 'wss://') || str_starts_with($publicUrl, 'ws://')) {
            return str_ends_with($publicUrl, '/ws') ? $publicUrl : $publicUrl.'/ws';
        }

        return 'ws://'.$publicUrl.'/ws';
    }

    /**
     * Resolve the public Server-Sent Events endpoint URL (`http://...` or `https://...`).
     */
    public function publicSseUrl(): string
    {
        $publicUrl = rtrim(trim((string) config('zenbase.realtime.public_url', 'http://localhost:6002')), '/');

        if (str_starts_with($publicUrl, 'wss://')) {
            $httpBase = 'https://'.substr($publicUrl, 6);
        } elseif (str_starts_with($publicUrl, 'ws://')) {
            $httpBase = 'http://'.substr($publicUrl, 5);
        } elseif (str_starts_with($publicUrl, 'https://') || str_starts_with($publicUrl, 'http://')) {
            $httpBase = $publicUrl;
        } else {
            $httpBase = 'http://'.$publicUrl;
        }

        $httpBase = preg_replace('#/ws$#', '', $httpBase) ?? $httpBase;

        return rtrim($httpBase, '/').'/sse';
    }

    /**
     * Issue a signed HMAC-SHA256 connection ticket for the Node.js Realtime server.
     *
     * @return array{
     *     token: string,
     *     ws_url: string,
     *     sse_url: string,
     *     expires_at: string,
     *     ttl_seconds: int,
     *     capabilities: array{db: bool, presence: bool, broadcast: bool, push: bool}
     * }
     */
    public function issueToken(
        App $app,
        string $role = 'public',
        ?TenantUser $tenantUser = null,
        ?int $ttlSeconds = null,
        bool $bypassOriginCheck = false,
        ?string $pushDeviceToken = null,
    ): array {
        $secret = trim((string) config('zenbase.realtime.secret', ''));

        if ($secret === '') {
            throw new RuntimeException('ZENBASE_REALTIME_SECRET n\'est pas configuré.');
        }

        $settings = $app->realtimeSettings();
        $pushSettings = $app->pushSettings();
        $ttl = max(30, min(3600, $ttlSeconds ?? (int) config('zenbase.realtime.token_ttl_seconds', 300)));
        $issuedAt = now();
        $expiresAt = $issuedAt->copy()->addSeconds($ttl);

        $normalizedRole = $role === 'secret' ? 'secret' : 'public';
        $origins = ($normalizedRole === 'public' && ! $bypassOriginCheck)
            ? array_values(array_filter(
                $app->corsOrigins()->pluck('origin')->all(),
                static fn (mixed $origin): bool => is_string($origin) && trim($origin) !== '',
            ))
            : [];

        $userPayload = $tenantUser !== null
            ? [
                'id' => (string) $tenantUser->id,
                'email' => (string) $tenantUser->email,
                'name' => $tenantUser->name !== null ? (string) $tenantUser->name : null,
            ]
            : null;

        $realtimeEnabled = $settings['enabled'];
        $pushAllowed = $pushSettings['enabled'] && $pushSettings['allow_ws_push']
            && ($normalizedRole === 'secret' || ($pushDeviceToken !== null && trim($pushDeviceToken) !== ''));

        $deniedCollections = [];

        if ($normalizedRole === 'public' && $realtimeEnabled && $settings['allow_db_events']) {
            $tenantManager = $this->tenantManager ?? app(TenantManagerService::class);
            $rulesService = $this->rulesService ?? app(CollectionRulesService::class);

            if ($tenantManager->currentApp()?->id !== $app->id) {
                $tenantManager->connect($app);
            }

            $deniedCollections = $rulesService->deniedRealtimeCollections($app, $tenantUser);
        }

        $claims = [
            'iss' => 'zenbase',
            'iat' => $issuedAt->timestamp,
            'exp' => $expiresAt->timestamp,
            'app_id' => $app->id,
            'role' => $normalizedRole,
            'user' => $userPayload,
            'perms' => [
                'db' => $realtimeEnabled && $settings['allow_db_events'],
                'presence' => $realtimeEnabled && $settings['allow_presence'],
                'broadcast' => $realtimeEnabled && $settings['allow_broadcast'],
                'push' => $pushAllowed,
                'push_device_token' => $pushDeviceToken !== null && trim($pushDeviceToken) !== '' ? trim($pushDeviceToken) : null,
                'allowed_collections' => $settings['allowed_collections'],
                'denied_collections' => $deniedCollections,
            ],
            'limits' => [
                'max_connections' => $settings['max_connections'],
                'max_payload_bytes' => $settings['max_payload_kb'] * 1024,
            ],
            'origins' => $origins,
        ];

        $token = $this->encodeJwt($claims, $secret);

        return [
            'token' => $token,
            'ws_url' => $this->publicWebSocketUrl(),
            'sse_url' => $this->publicSseUrl(),
            'expires_at' => $expiresAt->toIso8601String(),
            'ttl_seconds' => $ttl,
            'capabilities' => [
                'db' => $realtimeEnabled && $settings['allow_db_events'],
                'presence' => $realtimeEnabled && $settings['allow_presence'],
                'broadcast' => $realtimeEnabled && $settings['allow_broadcast'],
                'push' => $pushAllowed,
            ],
        ];
    }

    /**
     * Issue a signed HMAC-SHA256 ticket scoped to an internal platform/dashboard namespace
     * (e.g. `__zenbase_admin__`, `__zenbase_user_{id}__`, or `__zenbase_app_dash_{appId}__`).
     *
     * @param  array{id: string, email: string, name: string|null}|null  $userPayload
     * @return array{
     *     token: string,
     *     ws_url: string,
     *     sse_url: string,
     *     expires_at: string,
     *     ttl_seconds: int
     * }
     */
    public function issueScopedToken(
        string $scopeId,
        int $ttlSeconds = 300,
        ?array $userPayload = null,
    ): array {
        $secret = trim((string) config('zenbase.realtime.secret', ''));

        if ($secret === '') {
            throw new RuntimeException('ZENBASE_REALTIME_SECRET n\'est pas configuré.');
        }

        $cleanScope = trim($scopeId);

        if ($cleanScope === '') {
            throw new InvalidArgumentException('Identifiant de scope Realtime invalide.');
        }

        $ttl = max(30, min(3600, $ttlSeconds));
        $issuedAt = now();
        $expiresAt = $issuedAt->copy()->addSeconds($ttl);

        $claims = [
            'iss' => 'zenbase',
            'iat' => $issuedAt->timestamp,
            'exp' => $expiresAt->timestamp,
            'app_id' => $cleanScope,
            'role' => 'secret',
            'user' => $userPayload,
            'perms' => [
                'db' => false,
                'presence' => false,
                'broadcast' => true,
                'push' => false,
                'push_device_token' => null,
                'allowed_collections' => [],
                'denied_collections' => [],
            ],
            'limits' => [
                'max_connections' => 50,
                'max_payload_bytes' => 16384,
            ],
            'origins' => [],
        ];

        return [
            'token' => $this->encodeJwt($claims, $secret),
            'ws_url' => $this->publicWebSocketUrl(),
            'sse_url' => $this->publicSseUrl(),
            'expires_at' => $expiresAt->toIso8601String(),
            'ttl_seconds' => $ttl,
        ];
    }

    /**
     * Verify and decode a compact HMAC-SHA256 Realtime ticket.
     *
     * @return array<string, mixed>
     */
    public function verifyToken(string $token, ?string $secretOverride = null): array
    {
        $secret = trim($secretOverride ?? (string) config('zenbase.realtime.secret', ''));

        if ($secret === '') {
            throw new RuntimeException('ZENBASE_REALTIME_SECRET n\'est pas configuré.');
        }

        $parts = explode('.', $token);

        if (count($parts) !== 3) {
            throw new InvalidArgumentException('Format de token Realtime invalide.');
        }

        [$encodedHeader, $encodedPayload, $encodedSignature] = $parts;
        $expectedSignature = $this->base64UrlEncode(
            hash_hmac('sha256', "{$encodedHeader}.{$encodedPayload}", $secret, true),
        );

        if (! hash_equals($expectedSignature, $encodedSignature)) {
            throw new InvalidArgumentException('Signature du token Realtime invalide.');
        }

        $decoded = json_decode($this->base64UrlDecode($encodedPayload), true);

        if (! is_array($decoded)) {
            throw new InvalidArgumentException('Payload du token Realtime invalide.');
        }

        $exp = isset($decoded['exp']) ? (int) $decoded['exp'] : 0;

        if ($exp <= now()->timestamp) {
            throw new InvalidArgumentException('Token Realtime expiré.');
        }

        return $decoded;
    }

    /**
     * Encode claims into an HS256 JWT string.
     *
     * @param  array<string, mixed>  $claims
     */
    private function encodeJwt(array $claims, string $secret): string
    {
        $headerJson = json_encode(['alg' => 'HS256', 'typ' => 'JWT'], JSON_THROW_ON_ERROR);
        $payloadJson = json_encode($claims, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        $encodedHeader = $this->base64UrlEncode($headerJson);
        $encodedPayload = $this->base64UrlEncode($payloadJson);
        $signature = hash_hmac('sha256', "{$encodedHeader}.{$encodedPayload}", $secret, true);

        return $encodedHeader.'.'.$encodedPayload.'.'.$this->base64UrlEncode($signature);
    }

    /**
     * Base64URL encode a raw string.
     */
    private function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    /**
     * Base64URL decode a string.
     */
    private function base64UrlDecode(string $value): string
    {
        $remainder = strlen($value) % 4;

        if ($remainder > 0) {
            $value .= str_repeat('=', 4 - $remainder);
        }

        $decoded = base64_decode(strtr($value, '-_', '+/'), true);

        if ($decoded === false) {
            throw new InvalidArgumentException('Chaîne Base64URL invalide.');
        }

        return $decoded;
    }
}
