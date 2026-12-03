<?php

use App\Mcp\OAuth\McpOAuthService;
use App\Models\App;
use App\Models\McpOAuthCode;
use App\Models\McpOAuthToken;
use App\Models\User;
use App\Services\TenantManagerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

/**
 * Generate a valid RFC 7636 PKCE verifier and S256 challenge pair.
 *
 * @return array{verifier: string, challenge: string}
 */
function makePkcePair(): array
{
    $verifier = str_repeat('a', 64);
    $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

    return [
        'verifier' => $verifier,
        'challenge' => $challenge,
    ];
}

/**
 * Helper to create a Zenbase application with custom MCP settings.
 *
 * @param  array<string, mixed>  $mcpSettings
 */
function makeOAuthMcpApp(User $owner, array $mcpSettings = []): App
{
    return App::factory()->create([
        'user_id' => $owner->id,
        'settings' => [
            'mcp' => [
                'enabled' => true,
                'read_only' => true,
                'allow_functions' => false,
                'allow_auth_management' => false,
                'allow_storage_write' => false,
                'allow_realtime_push' => false,
                ...$mcpSettings,
            ],
        ],
    ]);
}

/**
 * Send a JSON-RPC 2.0 MCP HTTP request to `/mcp` or `/mcp/{app}`.
 *
 * @param  array<string, mixed>  $params
 * @param  array<string, string>  $headers
 */
function postOAuthMcpRpc(
    mixed $testCase,
    string $uri,
    string $method,
    array $params = [],
    array $headers = [],
    int|string $id = 1,
): TestResponse {
    return $testCase->postJson($uri, [
        'jsonrpc' => '2.0',
        'id' => $id,
        'method' => $method,
        'params' => $params,
    ], [
        'Accept' => 'application/json, text/event-stream',
        ...$headers,
    ]);
}

test('unauthenticated mcp requests return 401 with RFC 9728 WWW-Authenticate header and discovery metadata works', function () {
    $owner = User::factory()->create();
    $app = makeOAuthMcpApp($owner);

    // Generic /mcp returns WWW-Authenticate pointing to /.well-known/oauth-protected-resource/mcp
    $genericUnauth = postOAuthMcpRpc($this, '/mcp', 'initialize')
        ->assertUnauthorized();

    expect((string) $genericUnauth->headers->get('WWW-Authenticate'))
        ->toContain('Bearer realm="mcp"')
        ->toContain('/.well-known/oauth-protected-resource/mcp');

    // Scoped /mcp/{app} returns WWW-Authenticate pointing to /.well-known/oauth-protected-resource/mcp/{app}
    $scopedUnauth = postOAuthMcpRpc($this, "/mcp/{$app->id}", 'initialize')
        ->assertUnauthorized();

    expect((string) $scopedUnauth->headers->get('WWW-Authenticate'))
        ->toContain('Bearer realm="mcp"')
        ->toContain("/.well-known/oauth-protected-resource/mcp/{$app->id}");

    // Protected Resource Metadata (root, /mcp, /mcp/{app}) + CORS
    $this->getJson('/.well-known/oauth-protected-resource/mcp')
        ->assertOk()
        ->assertHeader('Access-Control-Allow-Origin', '*')
        ->assertJsonPath('resource', url('/mcp'))
        ->assertJsonPath('authorization_servers.0', rtrim(url('/'), '/'))
        ->assertJsonPath('scopes_supported.0', McpOAuthService::OAUTH_SCOPE);

    $this->getJson("/.well-known/oauth-protected-resource/mcp/{$app->id}")
        ->assertOk()
        ->assertJsonPath('resource', url("/mcp/{$app->id}"))
        ->assertJsonPath('authorization_servers.0', rtrim(url('/'), '/'));

    // Authorization Server Metadata (RFC 8414) + CORS
    $this->getJson('/.well-known/oauth-authorization-server')
        ->assertOk()
        ->assertHeader('Access-Control-Allow-Origin', '*')
        ->assertJsonPath('issuer', rtrim(url('/'), '/'))
        ->assertJsonPath('authorization_endpoint', route('mcp.oauth.authorize'))
        ->assertJsonPath('token_endpoint', route('mcp.oauth.token'))
        ->assertJsonPath('registration_endpoint', route('mcp.oauth.register'))
        ->assertJsonPath('revocation_endpoint', route('mcp.oauth.revoke'))
        ->assertJsonPath('code_challenge_methods_supported.0', 'S256')
        ->assertJsonPath('grant_types_supported', ['authorization_code', 'refresh_token']);

    app(TenantManagerService::class)->deleteDatabase($app);
});

test('dynamic client registration accepts loopback, https, and desktop custom schemes while rejecting unsafe uris', function () {
    $validResponse = $this->postJson('/oauth/register', [
        'client_name' => 'Cursor IDE',
        'redirect_uris' => [
            'http://127.0.0.1:54321/callback',
            'cursor://anysphere.cursor-retrieval/oauth/callback',
            'https://ide.example.com/oauth/callback',
        ],
    ])->assertCreated()
        ->assertHeader('Access-Control-Allow-Origin', '*')
        ->assertJsonPath('client_name', 'Cursor IDE')
        ->assertJsonPath('token_endpoint_auth_method', 'none')
        ->assertJsonPath('scope', McpOAuthService::OAUTH_SCOPE);

    expect($validResponse->json('client_id'))->toBeUuid();

    // Unsafe plain HTTP (non-localhost)
    $this->postJson('/oauth/register', [
        'client_name' => 'Unsafe HTTP',
        'redirect_uris' => ['http://evil.example.com/cb'],
    ])->assertStatus(400)
        ->assertJsonPath('error', 'invalid_redirect_uri');

    // Unsafe javascript: scheme
    $this->postJson('/oauth/register', [
        'client_name' => 'XSS',
        'redirect_uris' => ['javascript:alert(1)'],
    ])->assertStatus(400)
        ->assertJsonPath('error', 'invalid_redirect_uri');

    // Fragment forbidden per OAuth 2.1
    $this->postJson('/oauth/register', [
        'client_name' => 'Fragment',
        'redirect_uris' => ['https://ide.example.com/cb#frag'],
    ])->assertStatus(400)
        ->assertJsonPath('error', 'invalid_redirect_uri');
});

test('full native oauth 2.1 pkce flow works end-to-end on both /mcp and /mcp/{app} with strict app isolation', function () {
    $owner = User::factory()->create();
    $appA = makeOAuthMcpApp($owner, ['enabled' => false, 'read_only' => true]);
    $appB = makeOAuthMcpApp($owner, ['enabled' => true, 'read_only' => false]);

    $pkce = makePkcePair();
    $redirectUri = 'http://127.0.0.1:61234/callback';

    // 1. Dynamic client registration
    $clientId = $this->postJson('/oauth/register', [
        'client_name' => 'Claude Code',
        'redirect_uris' => [$redirectUri],
    ])->assertCreated()->json('client_id');

    $authorizeQuery = http_build_query([
        'client_id' => $clientId,
        'redirect_uri' => $redirectUri,
        'response_type' => 'code',
        'code_challenge' => $pkce['challenge'],
        'code_challenge_method' => 'S256',
        'scope' => 'mcp:use',
        'state' => 'xyz-state-123',
        'resource' => url("/mcp/{$appA->id}"),
    ]);

    // 2. Unauthenticated visitor is redirected to login (preserving intended URL)
    $this->get("/oauth/authorize?{$authorizeQuery}")
        ->assertRedirect(route('login'));

    // 3. Authenticated owner sees consent screen pinned to appA with anti-clickjacking headers
    $this->actingAs($owner)
        ->get("/oauth/authorize?{$authorizeQuery}")
        ->assertOk()
        ->assertHeader('X-Frame-Options', 'DENY')
        ->assertInertia(fn (Assert $page) => $page
            ->component('mcp/oauth-authorize')
            ->where('client.name', 'Claude Code')
            ->where('lockedAppId', $appA->id)
            ->where('errorTitle', null)
        );

    // 4. Owner approves and enables MCP (defaults to safe read_only: true)
    $approveResponse = $this->actingAs($owner)
        ->post('/oauth/authorize', [
            'decision' => 'approve',
            'client_id' => $clientId,
            'redirect_uri' => $redirectUri,
            'code_challenge' => $pkce['challenge'],
            'code_challenge_method' => 'S256',
            'scope' => 'mcp:use',
            'state' => 'xyz-state-123',
            'resource' => url("/mcp/{$appA->id}"),
            'app_id' => $appA->id,
            'enable_mcp' => true,
        ]);

    $approveResponse->assertRedirect();
    $location = (string) $approveResponse->headers->get('Location');
    expect($location)->toStartWith($redirectUri.'?');

    parse_str((string) parse_url($location, PHP_URL_QUERY), $callbackParams);
    expect($callbackParams['state'] ?? null)->toBe('xyz-state-123');
    $authCode = (string) ($callbackParams['code'] ?? '');
    expect($authCode)->toStartWith(McpOAuthService::CODE_PREFIX);

    // Raw code is never stored in DB (only SHA-256 hash)
    expect(McpOAuthCode::query()->where('code_hash', $authCode)->exists())->toBeFalse();
    expect(McpOAuthCode::query()->where('code_hash', hash('sha256', $authCode))->exists())->toBeTrue();

    // App A MCP was automatically enabled in safe read-only mode
    expect($appA->fresh()->mcpSettings()['enabled'])->toBeTrue();
    expect($appA->fresh()->mcpSettings()['read_only'])->toBeTrue();

    // 5. Wrong PKCE code_verifier is rejected
    $this->postJson('/oauth/token', [
        'grant_type' => 'authorization_code',
        'code' => $authCode,
        'client_id' => $clientId,
        'redirect_uri' => $redirectUri,
        'code_verifier' => str_repeat('b', 64),
        'resource' => url("/mcp/{$appA->id}"),
    ])->assertStatus(400)
        ->assertJsonPath('error', 'invalid_grant');

    // 6. Valid PKCE exchange returns access_token & refresh_token
    $tokenResponse = $this->postJson('/oauth/token', [
        'grant_type' => 'authorization_code',
        'code' => $authCode,
        'client_id' => $clientId,
        'redirect_uri' => $redirectUri,
        'code_verifier' => $pkce['verifier'],
        'resource' => url("/mcp/{$appA->id}"),
    ])->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertJsonPath('token_type', 'Bearer')
        ->assertJsonPath('scope', 'mcp:use');

    $accessToken = (string) $tokenResponse->json('access_token');
    $refreshToken = (string) $tokenResponse->json('refresh_token');

    expect($accessToken)->toStartWith(McpOAuthService::ACCESS_TOKEN_PREFIX);
    expect($refreshToken)->toStartWith(McpOAuthService::REFRESH_TOKEN_PREFIX);

    // Raw access/refresh tokens are never stored in DB
    expect(McpOAuthToken::query()->where('access_token_hash', $accessToken)->exists())->toBeFalse();
    expect(McpOAuthToken::query()->where('access_token_hash', hash('sha256', $accessToken))->exists())->toBeTrue();

    // 7. Replaying authorization code fails
    $this->postJson('/oauth/token', [
        'grant_type' => 'authorization_code',
        'code' => $authCode,
        'client_id' => $clientId,
        'redirect_uri' => $redirectUri,
        'code_verifier' => $pkce['verifier'],
    ])->assertStatus(400)
        ->assertJsonPath('error', 'invalid_grant');

    // 8. Access token works on scoped /mcp/{appA} AND generic /mcp
    postOAuthMcpRpc($this, "/mcp/{$appA->id}", 'initialize', [
        'protocolVersion' => '2025-06-18',
        'capabilities' => [],
        'clientInfo' => ['name' => 'claude-code', 'version' => '1.0.0'],
    ], ['Authorization' => "Bearer {$accessToken}"])
        ->assertOk()
        ->assertJsonPath('result.serverInfo.name', 'zenbase-app');

    $appInfoCall = postOAuthMcpRpc($this, '/mcp', 'tools/call', [
        'name' => 'get_app_info',
        'arguments' => [],
    ], ['Authorization' => "Bearer {$accessToken}"])
        ->assertOk();

    expect((string) $appInfoCall->json('result.content.0.text'))->toContain($appA->name);

    // 9. Cross-app isolation: App A OAuth token AND App A secret key are rejected on /mcp/{appB}
    postOAuthMcpRpc($this, "/mcp/{$appB->id}", 'initialize', [], ['Authorization' => "Bearer {$accessToken}"])
        ->assertForbidden()
        ->assertJsonPath('error.code', -32003);

    postOAuthMcpRpc($this, "/mcp/{$appB->id}", 'initialize', [], ['Authorization' => "Bearer {$appA->secret_key}"])
        ->assertForbidden()
        ->assertJsonPath('error.code', -32003);

    // App B secret key works on /mcp/{appB}
    postOAuthMcpRpc($this, "/mcp/{$appB->id}", 'initialize', [
        'protocolVersion' => '2025-06-18',
        'capabilities' => [],
        'clientInfo' => ['name' => 'secret-client', 'version' => '1.0.0'],
    ], ['Authorization' => "Bearer {$appB->secret_key}"])
        ->assertOk();

    // 10. Refresh token rotates both tokens and invalidates old ones
    $refreshed = $this->postJson('/oauth/token', [
        'grant_type' => 'refresh_token',
        'refresh_token' => $refreshToken,
        'client_id' => $clientId,
    ])->assertOk();

    $newAccessToken = (string) $refreshed->json('access_token');
    $newRefreshToken = (string) $refreshed->json('refresh_token');

    expect($newAccessToken)->not->toBe($accessToken);
    expect($newRefreshToken)->not->toBe($refreshToken);

    // Old access token fails with 401
    postOAuthMcpRpc($this, "/mcp/{$appA->id}", 'initialize', [], ['Authorization' => "Bearer {$accessToken}"])
        ->assertUnauthorized();

    // Old refresh token cannot be reused
    $this->postJson('/oauth/token', [
        'grant_type' => 'refresh_token',
        'refresh_token' => $refreshToken,
        'client_id' => $clientId,
    ])->assertStatus(400)
        ->assertJsonPath('error', 'invalid_grant');

    // New access token works
    postOAuthMcpRpc($this, "/mcp/{$appA->id}", 'tools/list', [], ['Authorization' => "Bearer {$newAccessToken}"])
        ->assertOk();

    // 11. RFC 7009 revocation immediately invalidates the session
    $this->postJson('/oauth/revoke', [
        'token' => $newAccessToken,
        'client_id' => $clientId,
    ])->assertOk();

    postOAuthMcpRpc($this, "/mcp/{$appA->id}", 'tools/list', [], ['Authorization' => "Bearer {$newAccessToken}"])
        ->assertUnauthorized();

    app(TenantManagerService::class)->deleteDatabase($appA);
    app(TenantManagerService::class)->deleteDatabase($appB);
});

test('oauth authorize prevents cross-user app access, handles deny decision, and enforces suspended or disabled checks', function () {
    $owner = User::factory()->create();
    $intruder = User::factory()->create();
    $ownersApp = makeOAuthMcpApp($owner);
    $pkce = makePkcePair();
    $redirectUri = 'http://localhost:5173/oauth/callback';

    $clientId = $this->postJson('/oauth/register', [
        'client_name' => 'VS Code',
        'redirect_uris' => [$redirectUri],
    ])->assertCreated()->json('client_id');

    // Intruder trying to open consent screen for owner's app UUID gets 400 error screen (no leak)
    $queryForOwnersApp = http_build_query([
        'client_id' => $clientId,
        'redirect_uri' => $redirectUri,
        'response_type' => 'code',
        'code_challenge' => $pkce['challenge'],
        'code_challenge_method' => 'S256',
        'resource' => url("/mcp/{$ownersApp->id}"),
    ]);

    $this->actingAs($intruder)
        ->get("/oauth/authorize?{$queryForOwnersApp}")
        ->assertStatus(400)
        ->assertInertia(fn (Assert $page) => $page
            ->component('mcp/oauth-authorize')
            ->where('errorTitle', 'Application Zenbase inaccessible')
        );

    // Deny redirects back with error=access_denied and issues no code
    $denyResponse = $this->actingAs($owner)
        ->post('/oauth/authorize', [
            'decision' => 'deny',
            'client_id' => $clientId,
            'redirect_uri' => $redirectUri,
            'code_challenge' => $pkce['challenge'],
            'code_challenge_method' => 'S256',
            'state' => 'deny-state',
        ]);

    $denyResponse->assertRedirect();
    expect((string) $denyResponse->headers->get('Location'))
        ->toContain('error=access_denied')
        ->toContain('state=deny-state');
    expect(McpOAuthCode::query()->count())->toBe(0);

    // Issue a valid token via generic /mcp flow, then verify disabling MCP & suspending owner block it
    $approveResponse = $this->actingAs($owner)
        ->post('/oauth/authorize', [
            'decision' => 'approve',
            'client_id' => $clientId,
            'redirect_uri' => $redirectUri,
            'code_challenge' => $pkce['challenge'],
            'code_challenge_method' => 'S256',
            'app_id' => $ownersApp->id,
        ]);

    parse_str((string) parse_url((string) $approveResponse->headers->get('Location'), PHP_URL_QUERY), $cb);
    $tokenPayload = $this->postJson('/oauth/token', [
        'grant_type' => 'authorization_code',
        'code' => (string) $cb['code'],
        'client_id' => $clientId,
        'redirect_uri' => $redirectUri,
        'code_verifier' => $pkce['verifier'],
    ])->assertOk();

    $accessToken = (string) $tokenPayload->json('access_token');
    $refreshToken = (string) $tokenPayload->json('refresh_token');

    // Disabling MCP immediately blocks OAuth token and refresh
    $ownersApp->update(['settings' => ['mcp' => ['enabled' => false, 'read_only' => true]]]);

    postOAuthMcpRpc($this, '/mcp', 'tools/list', [], ['Authorization' => "Bearer {$accessToken}"])
        ->assertForbidden();

    $this->postJson('/oauth/token', [
        'grant_type' => 'refresh_token',
        'refresh_token' => $refreshToken,
        'client_id' => $clientId,
    ])->assertForbidden()
        ->assertJsonPath('error', 'access_denied');

    // Re-enable MCP, suspend owner -> 403
    $ownersApp->update(['settings' => ['mcp' => ['enabled' => true, 'read_only' => true]]]);
    $owner->update(['is_suspended' => true]);

    postOAuthMcpRpc($this, '/mcp', 'tools/list', [], ['Authorization' => "Bearer {$accessToken}"])
        ->assertForbidden();

    app(TenantManagerService::class)->deleteDatabase($ownersApp);
});

test('dashboard mcp page lists oauth sessions and supports revoking single or all sessions with ownership checks', function () {
    $owner = User::factory()->create();
    $otherUser = User::factory()->create();
    $app = makeOAuthMcpApp($owner);
    $otherApp = makeOAuthMcpApp($otherUser);

    $service = app(McpOAuthService::class);
    $client = $service->registerClient([
        'client_name' => 'Antigravity',
        'redirect_uris' => ['http://127.0.0.1:41234/cb'],
    ]);

    $pkce = makePkcePair();
    $code1 = $service->issueAuthorizationCode($client, $owner, $app, 'http://127.0.0.1:41234/cb', $pkce['challenge']);
    $pair1 = $service->exchangeAuthorizationCode($code1, $client->id, 'http://127.0.0.1:41234/cb', $pkce['verifier']);

    $code2 = $service->issueAuthorizationCode($client, $owner, $app, 'http://127.0.0.1:41234/cb', $pkce['challenge']);
    $pair2 = $service->exchangeAuthorizationCode($code2, $client->id, 'http://127.0.0.1:41234/cb', $pkce['verifier']);

    $tokens = McpOAuthToken::query()->where('app_id', $app->id)->get();
    expect($tokens)->toHaveCount(2);

    // Dashboard MCP page exposes scoped URL and active sessions
    $this->actingAs($owner)
        ->get(route('dashboard.apps.mcp', $app))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('client/apps/mcp')
            ->where('mcpEndpointUrl', url('/mcp'))
            ->where('mcpAppEndpointUrl', url("/mcp/{$app->id}"))
            ->has('mcpOAuthSessions', 2)
            ->where('mcpOAuthSessions.0.client_name', 'Antigravity')
        );

    // Another user cannot revoke owner's token (404 per AuthorizesAppOwnership)
    $this->actingAs($otherUser)
        ->delete(route('dashboard.apps.mcp.tokens.revoke', [$app, $tokens[0]]))
        ->assertNotFound();

    // Owner cannot pass token belonging to another app
    $this->actingAs($otherUser)
        ->delete(route('dashboard.apps.mcp.tokens.revoke', [$otherApp, $tokens[0]]))
        ->assertNotFound();

    // Owner revokes a single token
    $this->actingAs($owner)
        ->delete(route('dashboard.apps.mcp.tokens.revoke', [$app, $tokens[0]]))
        ->assertRedirect();

    expect($tokens[0]->fresh()->isRevoked())->toBeTrue();
    expect($tokens[1]->fresh()->isRevoked())->toBeFalse();

    // Revoked token is rejected on /mcp while second token still works
    postOAuthMcpRpc($this, '/mcp', 'tools/list', [], ['Authorization' => "Bearer {$pair1['access_token']}"])
        ->assertUnauthorized();
    postOAuthMcpRpc($this, '/mcp', 'tools/list', [], ['Authorization' => "Bearer {$pair2['access_token']}"])
        ->assertOk();

    // Owner revokes all remaining tokens
    $this->actingAs($owner)
        ->delete(route('dashboard.apps.mcp.tokens.revoke_all', $app))
        ->assertRedirect();

    expect($tokens[1]->fresh()->isRevoked())->toBeTrue();

    postOAuthMcpRpc($this, '/mcp', 'tools/list', [], ['Authorization' => "Bearer {$pair2['access_token']}"])
        ->assertUnauthorized();

    app(TenantManagerService::class)->deleteDatabase($app);
    app(TenantManagerService::class)->deleteDatabase($otherApp);
});

test('inertia oauth authorize returns deep-link handoff state for custom desktop schemes in both app-selection and targeted modes', function () {
    $owner = User::factory()->create();
    $app = makeOAuthMcpApp($owner);
    $pkce = makePkcePair();
    $deepLinkRedirect = 'cursor://anysphere.cursor-retrieval/oauth/callback';

    $clientId = $this->postJson('/oauth/register', [
        'client_name' => 'Cursor IDE',
        'redirect_uris' => [$deepLinkRedirect, 'http://127.0.0.1:61234/callback'],
    ])->assertCreated()->json('client_id');

    // App-selection mode (/mcp) over Inertia with custom scheme returns handoff props (no frozen consent form)
    $selectModeResponse = $this->actingAs($owner)
        ->withHeaders(['X-Inertia' => 'true'])
        ->post('/oauth/authorize', [
            'decision' => 'approve',
            'client_id' => $clientId,
            'redirect_uri' => $deepLinkRedirect,
            'code_challenge' => $pkce['challenge'],
            'code_challenge_method' => 'S256',
            'scope' => 'mcp:use',
            'state' => 'select-mode-state',
            'resource' => url('/mcp'),
            'app_id' => $app->id,
        ])
        ->assertOk()
        ->assertHeader('X-Inertia', 'true')
        ->assertHeader('X-Frame-Options', 'DENY')
        ->assertJsonPath('component', 'mcp/oauth-authorize')
        ->assertJsonPath('props.handoff.status', 'approved')
        ->assertJsonPath('props.handoff.client_name', 'Cursor IDE')
        ->assertJsonPath('props.handoff.app_name', $app->name)
        ->assertJsonPath('props.handoff.dashboard_url', route('dashboard.apps.mcp', $app));

    expect((string) $selectModeResponse->json('props.handoff.callback_url'))
        ->toStartWith($deepLinkRedirect.'?')
        ->toContain('code='.McpOAuthService::CODE_PREFIX)
        ->toContain('state=select-mode-state');

    // Targeted mode (/mcp/{app}) over Inertia with custom scheme behaves identically
    $targetedModeResponse = $this->actingAs($owner)
        ->withHeaders(['X-Inertia' => 'true'])
        ->post('/oauth/authorize', [
            'decision' => 'approve',
            'client_id' => $clientId,
            'redirect_uri' => $deepLinkRedirect,
            'code_challenge' => $pkce['challenge'],
            'code_challenge_method' => 'S256',
            'scope' => 'mcp:use',
            'state' => 'targeted-mode-state',
            'resource' => url("/mcp/{$app->id}"),
            'app_id' => $app->id,
        ])
        ->assertOk()
        ->assertHeader('X-Inertia', 'true')
        ->assertJsonPath('component', 'mcp/oauth-authorize')
        ->assertJsonPath('props.handoff.status', 'approved')
        ->assertJsonPath('props.handoff.dashboard_url', route('dashboard.apps.mcp', $app));

    expect((string) $targetedModeResponse->json('props.handoff.callback_url'))
        ->toStartWith($deepLinkRedirect.'?')
        ->toContain('state=targeted-mode-state');

    // HTTP loopback callback over Inertia still uses X-Inertia-Location (409) to navigate directly
    $loopbackResponse = $this->actingAs($owner)
        ->withHeaders(['X-Inertia' => 'true'])
        ->post('/oauth/authorize', [
            'decision' => 'approve',
            'client_id' => $clientId,
            'redirect_uri' => 'http://127.0.0.1:61234/callback',
            'code_challenge' => $pkce['challenge'],
            'code_challenge_method' => 'S256',
            'scope' => 'mcp:use',
            'state' => 'loopback-state',
            'app_id' => $app->id,
        ])
        ->assertStatus(409);

    expect((string) $loopbackResponse->headers->get('X-Inertia-Location'))
        ->toStartWith('http://127.0.0.1:61234/callback?')
        ->toContain('state=loopback-state');

    app(TenantManagerService::class)->deleteDatabase($app);
});
