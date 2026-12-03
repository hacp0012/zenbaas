<?php

namespace App\Mcp\OAuth;

use App\Models\App;
use App\Models\McpOAuthClient;
use App\Models\McpOAuthCode;
use App\Models\McpOAuthToken;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class McpOAuthService
{
    public const OAUTH_SCOPE = 'mcp:use';

    public const ACCESS_TOKEN_PREFIX = 'zb_mcp_';

    public const REFRESH_TOKEN_PREFIX = 'zb_mcpr_';

    public const CODE_PREFIX = 'zb_mcpc_';

    /**
     * Build RFC 9728 Protected Resource Metadata for `/mcp` or `/mcp/{app}`.
     *
     * @return array<string, mixed>
     */
    public function protectedResourceMetadata(string $path = ''): array
    {
        $normalizedPath = trim($path, '/');
        $resourcePath = $normalizedPath !== '' ? '/'.$normalizedPath : '/mcp';

        return [
            'resource' => $this->buildAbsoluteUrl($resourcePath),
            'authorization_servers' => [$this->issuer()],
            'bearer_methods_supported' => ['header'],
            'scopes_supported' => [self::OAUTH_SCOPE],
            'resource_name' => 'Zenbase MCP Server',
            'resource_documentation' => $this->buildAbsoluteUrl('/docs'),
        ];
    }

    /**
     * Build RFC 8414 Authorization Server Metadata for Zenbase's native MCP OAuth 2.1 server.
     *
     * @return array<string, mixed>
     */
    public function authorizationServerMetadata(): array
    {
        return [
            'issuer' => $this->issuer(),
            'authorization_endpoint' => route('mcp.oauth.authorize'),
            'token_endpoint' => route('mcp.oauth.token'),
            'registration_endpoint' => route('mcp.oauth.register'),
            'revocation_endpoint' => route('mcp.oauth.revoke'),
            'response_types_supported' => ['code'],
            'response_modes_supported' => ['query'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported' => ['S256'],
            'scopes_supported' => [self::OAUTH_SCOPE],
            'token_endpoint_auth_methods_supported' => ['none'],
            'revocation_endpoint_auth_methods_supported' => ['none'],
            'service_documentation' => $this->buildAbsoluteUrl('/docs'),
        ];
    }

    /**
     * Return the canonical OAuth 2.1 issuer identifier for this Zenbase instance.
     */
    public function issuer(): string
    {
        return rtrim(url('/'), '/');
    }

    /**
     * Validate an OAuth 2.1 redirect URI (HTTPS, loopback HTTP, or allowed desktop custom schemes).
     */
    public function isValidRedirectUri(string $uri): bool
    {
        $trimmed = trim($uri);

        if ($trimmed === '' || strlen($trimmed) > 1024 || str_contains($trimmed, '#')) {
            return false;
        }

        $parts = parse_url($trimmed);

        if (! is_array($parts) || ! isset($parts['scheme'])) {
            return false;
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        $scheme = strtolower($parts['scheme']);
        $host = isset($parts['host']) ? strtolower($parts['host']) : '';

        if ($scheme === 'https') {
            return $host !== '' && Str::isUrl($trimmed, ['https']);
        }

        if ($scheme === 'http') {
            return in_array($host, ['localhost', '127.0.0.1', '[::1]'], true)
                && Str::isUrl($trimmed, ['http']);
        }

        /** @var array<int, string> $allowedSchemes */
        $allowedSchemes = config('zenbase.mcp_oauth.custom_schemes', []);

        if (! in_array($scheme, $allowedSchemes, true)) {
            return false;
        }

        $path = $parts['path'] ?? '';

        return $host !== '' || $path !== '';
    }

    /**
     * Register a dynamic OAuth 2.1 public client (RFC 7591).
     *
     * @param  array{
     *     client_name?: string|null,
     *     name?: string|null,
     *     redirect_uris: array<int, string>,
     *     client_uri?: string|null,
     *     logo_uri?: string|null
     * }  $validated
     */
    public function registerClient(array $validated): McpOAuthClient
    {
        $redirectUris = array_values(array_unique(array_map(
            static fn (string $uri): string => trim($uri),
            $validated['redirect_uris'],
        )));

        $fallbackHost = parse_url($redirectUris[0] ?? '', PHP_URL_HOST);
        $name = $this->normalizeOptionalString($validated['client_name'] ?? null)
            ?? $this->normalizeOptionalString($validated['name'] ?? null)
            ?? (is_string($fallbackHost) && $fallbackHost !== '' ? $fallbackHost : 'MCP Client');

        return McpOAuthClient::query()->create([
            'name' => Str::limit($name, 255, ''),
            'redirect_uris' => $redirectUris,
            'client_uri' => $this->normalizeOptionalString($validated['client_uri'] ?? null),
            'logo_uri' => $this->normalizeOptionalString($validated['logo_uri'] ?? null),
        ]);
    }

    /**
     * Extract an application UUID from an RFC 8707 resource URL (e.g. `https://host/mcp/{uuid}`).
     */
    public function extractAppIdFromResource(?string $resource): ?string
    {
        $normalized = $this->normalizeResource($resource);

        if ($normalized === null) {
            return null;
        }

        $path = parse_url($normalized, PHP_URL_PATH);

        if (! is_string($path)) {
            return null;
        }

        $segments = array_values(array_filter(explode('/', trim($path, '/'))));

        if (count($segments) === 2 && $segments[0] === 'mcp' && Str::isUuid($segments[1])) {
            return $segments[1];
        }

        return null;
    }

    /**
     * Normalize an optional RFC 8707 resource URL (strips trailing slash).
     */
    public function normalizeResource(?string $resource): ?string
    {
        if (! is_string($resource) || trim($resource) === '') {
            return null;
        }

        return rtrim(trim($resource), '/');
    }

    /**
     * Validate that a requested RFC 8707 resource points to this server's `/mcp` or `/mcp/{uuid}` endpoint.
     */
    public function isValidResource(?string $resource): bool
    {
        $normalized = $this->normalizeResource($resource);

        if ($normalized === null) {
            return true;
        }

        $parts = parse_url($normalized);
        $issuerParts = parse_url($this->issuer());

        if (! is_array($parts) || ! is_array($issuerParts)) {
            return false;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        $issuerHost = strtolower((string) ($issuerParts['host'] ?? ''));

        if (! in_array($scheme, ['http', 'https'], true) || $host === '' || $host !== $issuerHost) {
            return false;
        }

        $path = trim((string) ($parts['path'] ?? ''), '/');

        if ($path === '' || $path === 'mcp') {
            return true;
        }

        $segments = explode('/', $path);

        return count($segments) === 2 && $segments[0] === 'mcp' && Str::isUuid($segments[1]);
    }

    /**
     * Normalize requested scopes, ensuring `mcp:use` is granted.
     */
    public function normalizeScope(?string $requestedScope): string
    {
        if (! is_string($requestedScope) || trim($requestedScope) === '') {
            return self::OAUTH_SCOPE;
        }

        $parts = array_values(array_unique(array_filter(
            preg_split('/\s+/', trim($requestedScope)) ?: [],
            static fn (string $part): bool => $part !== '',
        )));

        if (in_array(self::OAUTH_SCOPE, $parts, true)) {
            return self::OAUTH_SCOPE;
        }

        return self::OAUTH_SCOPE;
    }

    /**
     * Issue a short-lived, single-use authorization code tied to a specific Zenbase user, app, and PKCE challenge.
     */
    public function issueAuthorizationCode(
        McpOAuthClient $client,
        User $user,
        App $app,
        string $redirectUri,
        string $codeChallenge,
        string $scope = self::OAUTH_SCOPE,
        ?string $resource = null,
    ): string {
        $rawCode = self::CODE_PREFIX.bin2hex(random_bytes(32));
        $ttlSeconds = (int) config('zenbase.mcp_oauth.code_ttl_seconds', 300);

        McpOAuthCode::query()->create([
            'code_hash' => $this->hashSecret($rawCode),
            'client_id' => $client->id,
            'user_id' => $user->id,
            'app_id' => $app->id,
            'redirect_uri' => $redirectUri,
            'code_challenge' => $codeChallenge,
            'code_challenge_method' => 'S256',
            'scope' => $this->normalizeScope($scope),
            'resource' => $this->normalizeResource($resource),
            'expires_at' => Carbon::now()->addSeconds($ttlSeconds),
        ]);

        return $rawCode;
    }

    /**
     * Exchange an authorization code + PKCE `code_verifier` for an access token and refresh token.
     *
     * @return array{
     *     access_token: string,
     *     token_type: 'Bearer',
     *     expires_in: int,
     *     refresh_token: string,
     *     scope: string
     * }
     *
     * @throws McpOAuthException
     */
    public function exchangeAuthorizationCode(
        string $code,
        string $clientId,
        string $redirectUri,
        string $codeVerifier,
        ?string $resource = null,
    ): array {
        if (! $this->isValidPkceVerifier($codeVerifier)) {
            throw new McpOAuthException('invalid_grant', 'Le paramètre code_verifier PKCE est invalide.');
        }

        $codeHash = $this->hashSecret($code);

        /** @var McpOAuthCode|null $authCode */
        $authCode = McpOAuthCode::query()
            ->with(['client', 'app.user'])
            ->where('code_hash', $codeHash)
            ->first();

        if (! $authCode instanceof McpOAuthCode) {
            throw new McpOAuthException('invalid_grant', 'Code d\'autorisation invalide.');
        }

        if ($authCode->used_at !== null) {
            throw new McpOAuthException('invalid_grant', 'Ce code d\'autorisation a déjà été utilisé.');
        }

        if ($authCode->expires_at->isPast()) {
            throw new McpOAuthException('invalid_grant', 'Ce code d\'autorisation a expiré.');
        }

        if (! hash_equals($authCode->client_id, $clientId)) {
            throw new McpOAuthException('invalid_grant', 'Le client_id ne correspond pas au code d\'autorisation.');
        }

        if (! hash_equals($authCode->redirect_uri, $redirectUri)) {
            throw new McpOAuthException('invalid_grant', 'Le redirect_uri ne correspond pas au code d\'autorisation.');
        }

        if (! $this->verifyPkceS256($codeVerifier, $authCode->code_challenge)) {
            throw new McpOAuthException('invalid_grant', 'La vérification PKCE S256 a échoué.');
        }

        $normalizedResource = $this->normalizeResource($resource);

        if ($normalizedResource !== null && $authCode->resource !== null && ! hash_equals($authCode->resource, $normalizedResource)) {
            throw new McpOAuthException('invalid_target', 'Le paramètre resource ne correspond pas à la ressource autorisée.');
        }

        $app = $authCode->app;

        if (! $app instanceof App) {
            throw new McpOAuthException('invalid_grant', 'L\'application Zenbase associée n\'existe plus.');
        }

        if ($app->user !== null && $app->user->isSuspendedOrExpired()) {
            throw new McpOAuthException('access_denied', 'Le compte propriétaire de cette application est suspendu ou expiré.', 403);
        }

        if (! $app->mcpSettings()['enabled']) {
            throw new McpOAuthException('access_denied', 'Le serveur MCP est désactivé pour cette application.', 403);
        }

        $accessTtl = (int) config('zenbase.mcp_oauth.access_token_ttl_seconds', 3600);
        $refreshTtl = (int) config('zenbase.mcp_oauth.refresh_token_ttl_seconds', 2592000);
        $rawAccessToken = self::ACCESS_TOKEN_PREFIX.bin2hex(random_bytes(32));
        $rawRefreshToken = self::REFRESH_TOKEN_PREFIX.bin2hex(random_bytes(32));

        DB::transaction(function () use ($authCode, $rawAccessToken, $rawRefreshToken, $accessTtl, $refreshTtl, $normalizedResource): void {
            $updated = McpOAuthCode::query()
                ->where('id', $authCode->id)
                ->whereNull('used_at')
                ->update(['used_at' => Carbon::now()]);

            if ($updated !== 1) {
                throw new McpOAuthException('invalid_grant', 'Ce code d\'autorisation a déjà été utilisé.');
            }

            McpOAuthToken::query()->create([
                'client_id' => $authCode->client_id,
                'user_id' => $authCode->user_id,
                'app_id' => $authCode->app_id,
                'access_token_hash' => $this->hashSecret($rawAccessToken),
                'refresh_token_hash' => $this->hashSecret($rawRefreshToken),
                'scope' => $authCode->scope,
                'resource' => $authCode->resource ?? $normalizedResource,
                'access_expires_at' => Carbon::now()->addSeconds($accessTtl),
                'refresh_expires_at' => Carbon::now()->addSeconds($refreshTtl),
                'last_used_at' => Carbon::now(),
            ]);

            McpOAuthClient::query()
                ->where('id', $authCode->client_id)
                ->update(['last_used_at' => Carbon::now()]);
        });

        return [
            'access_token' => $rawAccessToken,
            'token_type' => 'Bearer',
            'expires_in' => $accessTtl,
            'refresh_token' => $rawRefreshToken,
            'scope' => $authCode->scope,
        ];
    }

    /**
     * Rotate a refresh token and return a fresh access token + refresh token pair.
     *
     * @return array{
     *     access_token: string,
     *     token_type: 'Bearer',
     *     expires_in: int,
     *     refresh_token: string,
     *     scope: string
     * }
     *
     * @throws McpOAuthException
     */
    public function refreshAccessToken(
        string $refreshToken,
        ?string $clientId = null,
        ?string $resource = null,
    ): array {
        $refreshHash = $this->hashSecret($refreshToken);

        /** @var McpOAuthToken|null $token */
        $token = McpOAuthToken::query()
            ->with(['app.user', 'client'])
            ->where('refresh_token_hash', $refreshHash)
            ->first();

        if (! $token instanceof McpOAuthToken || ! $token->isRefreshActive()) {
            throw new McpOAuthException('invalid_grant', 'Refresh token invalide, révoqué ou expiré.');
        }

        if ($clientId !== null && trim($clientId) !== '' && ! hash_equals($token->client_id, trim($clientId))) {
            throw new McpOAuthException('invalid_grant', 'Le client_id ne correspond pas au refresh token.');
        }

        $normalizedResource = $this->normalizeResource($resource);

        if ($normalizedResource !== null && $token->resource !== null && ! hash_equals($token->resource, $normalizedResource)) {
            throw new McpOAuthException('invalid_target', 'Le paramètre resource ne correspond pas à la ressource autorisée.');
        }

        $app = $token->app;

        if (! $app instanceof App) {
            throw new McpOAuthException('invalid_grant', 'L\'application Zenbase associée n\'existe plus.');
        }

        if ($app->user !== null && $app->user->isSuspendedOrExpired()) {
            throw new McpOAuthException('access_denied', 'Le compte propriétaire de cette application est suspendu ou expiré.', 403);
        }

        if (! $app->mcpSettings()['enabled']) {
            throw new McpOAuthException('access_denied', 'Le serveur MCP est désactivé pour cette application.', 403);
        }

        $accessTtl = (int) config('zenbase.mcp_oauth.access_token_ttl_seconds', 3600);
        $refreshTtl = (int) config('zenbase.mcp_oauth.refresh_token_ttl_seconds', 2592000);
        $rawAccessToken = self::ACCESS_TOKEN_PREFIX.bin2hex(random_bytes(32));
        $rawRefreshToken = self::REFRESH_TOKEN_PREFIX.bin2hex(random_bytes(32));

        DB::transaction(function () use ($token, $refreshHash, $rawAccessToken, $rawRefreshToken, $accessTtl, $refreshTtl): void {
            $updated = McpOAuthToken::query()
                ->where('id', $token->id)
                ->where('refresh_token_hash', $refreshHash)
                ->whereNull('revoked_at')
                ->update([
                    'access_token_hash' => $this->hashSecret($rawAccessToken),
                    'refresh_token_hash' => $this->hashSecret($rawRefreshToken),
                    'access_expires_at' => Carbon::now()->addSeconds($accessTtl),
                    'refresh_expires_at' => Carbon::now()->addSeconds($refreshTtl),
                    'last_used_at' => Carbon::now(),
                ]);

            if ($updated !== 1) {
                throw new McpOAuthException('invalid_grant', 'Refresh token déjà utilisé ou révoqué.');
            }

            McpOAuthClient::query()
                ->where('id', $token->client_id)
                ->update(['last_used_at' => Carbon::now()]);
        });

        return [
            'access_token' => $rawAccessToken,
            'token_type' => 'Bearer',
            'expires_in' => $accessTtl,
            'refresh_token' => $rawRefreshToken,
            'scope' => $token->scope,
        ];
    }

    /**
     * Resolve an active, non-revoked, non-expired OAuth access token from a raw `zb_mcp_...` bearer token.
     */
    public function resolveAccessToken(string $rawToken): ?McpOAuthToken
    {
        if (! str_starts_with($rawToken, self::ACCESS_TOKEN_PREFIX)) {
            return null;
        }

        /** @var McpOAuthToken|null $token */
        $token = McpOAuthToken::query()
            ->with(['app.user', 'client'])
            ->where('access_token_hash', $this->hashSecret($rawToken))
            ->first();

        if (! $token instanceof McpOAuthToken || ! $token->isAccessActive()) {
            return null;
        }

        return $token;
    }

    /**
     * Revoke an access or refresh token per RFC 7009 (idempotent).
     */
    public function revokeToken(string $rawToken, ?string $clientId = null): void
    {
        $hash = $this->hashSecret($rawToken);

        $query = McpOAuthToken::query()
            ->whereNull('revoked_at')
            ->where(function ($subQuery) use ($hash): void {
                $subQuery->where('access_token_hash', $hash)
                    ->orWhere('refresh_token_hash', $hash);
            });

        if ($clientId !== null && trim($clientId) !== '') {
            $query->where('client_id', trim($clientId));
        }

        $query->update([
            'revoked_at' => Carbon::now(),
            'refresh_token_hash' => null,
        ]);
    }

    /**
     * Touch `last_used_at` on the token and client at most once per minute to avoid write contention.
     */
    public function touchTokenUsage(McpOAuthToken $token): void
    {
        $now = Carbon::now();

        if ($token->last_used_at !== null && $token->last_used_at->diffInSeconds($now) < 60) {
            return;
        }

        McpOAuthToken::query()
            ->where('id', $token->id)
            ->update(['last_used_at' => $now]);

        McpOAuthClient::query()
            ->where('id', $token->client_id)
            ->update(['last_used_at' => $now]);
    }

    /**
     * Compute a SHA-256 hex digest of an OAuth secret value.
     */
    public function hashSecret(string $secret): string
    {
        return hash('sha256', $secret);
    }

    /**
     * Verify a PKCE S256 verifier against a stored code challenge.
     */
    public function verifyPkceS256(string $codeVerifier, string $codeChallenge): bool
    {
        $computed = rtrim(strtr(base64_encode(hash('sha256', $codeVerifier, true)), '+/', '-_'), '=');

        return hash_equals($codeChallenge, $computed);
    }

    /**
     * Check RFC 7636 §4.1 syntax for a PKCE code verifier (43 to 128 unreserved characters).
     */
    private function isValidPkceVerifier(string $verifier): bool
    {
        return preg_match('/^[A-Za-z0-9\-._~]{43,128}$/', $verifier) === 1;
    }

    private function buildAbsoluteUrl(string $path): string
    {
        return $this->issuer().'/'.ltrim($path, '/');
    }

    private function normalizeOptionalString(?string $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }
}
