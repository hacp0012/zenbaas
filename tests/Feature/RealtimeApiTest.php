<?php

use App\Models\App;
use App\Models\User;
use App\Modules\Auth\Actions\AuthManager;
use App\Modules\Realtime\Services\RealtimePublisherService;
use App\Modules\Realtime\Services\RealtimeTokenService;
use App\Services\TenantManagerService;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Http;

function enableRealtimePlatformConfig(): void
{
    config()->set('zenbase.realtime.enabled', true);
    config()->set('zenbase.realtime.public_url', 'https://realtime.zenbase.test');
    config()->set('zenbase.realtime.internal_url', 'http://127.0.0.1:6002');
    config()->set('zenbase.realtime.secret', 'test-super-secret-realtime-key');
    config()->set('zenbase.realtime.token_ttl_seconds', 300);
}

/**
 * @param  array<string, mixed>  $realtimeOverrides
 */
function makeRealtimeApp(array $realtimeOverrides = [], ?User $owner = null): App
{
    $user = $owner ?? User::factory()->create();

    return App::factory()->create([
        'user_id' => $user->id,
        'settings' => [
            'rate_limit' => 120,
            'env_variables' => [],
            'realtime' => [
                'enabled' => true,
                'allow_db_events' => true,
                'allow_presence' => true,
                'allow_broadcast' => true,
                'require_auth' => false,
                'allowed_collections' => [],
                'max_connections' => 100,
                'max_payload_kb' => 32,
                ...$realtimeOverrides,
            ],
        ],
    ]);
}

test('realtime token endpoint returns 503 when platform realtime is not configured', function () {
    config()->set('zenbase.realtime.enabled', false);
    config()->set('zenbase.realtime.secret', '');

    $app = makeRealtimeApp(['enabled' => true]);

    $this->postJson('/api/v1/realtime/token', [], [
        'X-Zenbase-Api-Key' => $app->public_key,
    ])
        ->assertStatus(503)
        ->assertJsonPath('data', null);

    app(TenantManagerService::class)->deleteDatabase($app);
});

test('realtime token endpoint returns 403 when disabled for the application', function () {
    enableRealtimePlatformConfig();

    $app = makeRealtimeApp(['enabled' => false]);

    $this->postJson('/api/v1/realtime/token', [], [
        'X-Zenbase-Api-Key' => $app->public_key,
    ])
        ->assertForbidden()
        ->assertJsonPath('data', null);

    app(TenantManagerService::class)->deleteDatabase($app);
});

test('realtime token endpoint issues a verifiable HMAC ticket with app claims and origins', function () {
    enableRealtimePlatformConfig();

    $app = makeRealtimeApp([
        'enabled' => true,
        'allowed_collections' => ['messages'],
        'max_connections' => 42,
        'max_payload_kb' => 16,
    ]);
    $app->corsOrigins()->create(['origin' => 'https://client.example.com']);

    $response = $this->postJson('/api/v1/realtime/token', [], [
        'X-Zenbase-Api-Key' => $app->public_key,
    ])
        ->assertOk()
        ->assertJsonPath('error', null)
        ->assertJsonPath('data.ws_url', 'wss://realtime.zenbase.test/ws')
        ->assertJsonPath('data.sse_url', 'https://realtime.zenbase.test/sse')
        ->assertJsonPath('data.capabilities.db', true)
        ->assertJsonPath('data.capabilities.presence', true)
        ->assertJsonPath('data.capabilities.broadcast', true);

    $token = (string) $response->json('data.token');
    $claims = app(RealtimeTokenService::class)->verifyToken($token);

    expect($claims['app_id'])->toBe($app->id)
        ->and($claims['role'])->toBe('public')
        ->and($claims['perms']['allowed_collections'])->toBe(['messages'])
        ->and($claims['limits']['max_connections'])->toBe(42)
        ->and($claims['limits']['max_payload_bytes'])->toBe(16 * 1024)
        ->and($claims['origins'])->toBe(['https://client.example.com']);

    app(TenantManagerService::class)->deleteDatabase($app);
});

test('realtime token enforces require_auth for public keys while allowing authenticated tenant users and secret keys', function () {
    enableRealtimePlatformConfig();

    $app = makeRealtimeApp(['enabled' => true, 'require_auth' => true]);

    // Public key without tenant user -> 401
    $this->postJson('/api/v1/realtime/token', [], [
        'X-Zenbase-Api-Key' => $app->public_key,
    ])->assertUnauthorized();

    // Provision a tenant user token
    app(TenantManagerService::class)->connect($app);
    $signUp = app(AuthManager::class)->signUp('alice@example.com', 'password123', 'Alice');

    // Public key with tenant user token -> 200 with user claim
    $userRes = $this->postJson('/api/v1/realtime/token', [], [
        'X-Zenbase-Api-Key' => $app->public_key,
        'X-Zenbase-User-Token' => $signUp['token'],
    ])->assertOk();

    $userClaims = app(RealtimeTokenService::class)->verifyToken((string) $userRes->json('data.token'));
    expect($userClaims['user']['email'])->toBe('alice@example.com');

    // Secret key without tenant user -> 200
    $secretRes = $this->postJson('/api/v1/realtime/token', [], [
        'X-Zenbase-Api-Key' => $app->secret_key,
    ])->assertOk();

    $secretClaims = app(RealtimeTokenService::class)->verifyToken((string) $secretRes->json('data.token'));
    expect($secretClaims['role'])->toBe('secret');

    app(TenantManagerService::class)->deleteDatabase($app);
});

test('realtime broadcast API signs internal publish payload and enforces limits', function () {
    enableRealtimePlatformConfig();

    Http::fake([
        'http://127.0.0.1:6002/internal/publish' => Http::response(['ok' => true, 'delivered' => 2], 200),
    ]);

    $app = makeRealtimeApp(['enabled' => true, 'allow_broadcast' => true, 'max_payload_kb' => 1]);

    $this->postJson('/api/v1/realtime/broadcast', [
        'channel' => 'lobby',
        'event' => 'announcement',
        'payload' => ['text' => 'Hello Realtime'],
    ], [
        'X-Zenbase-Api-Key' => $app->secret_key,
    ])
        ->assertOk()
        ->assertJsonPath('data.published', true);

    Http::assertSent(function (HttpClientRequest $request) use ($app): bool {
        $timestamp = $request->header('X-Zenbase-Timestamp')[0] ?? '';
        $signature = $request->header('X-Zenbase-Signature')[0] ?? '';
        $expected = 'sha256='.app(RealtimePublisherService::class)->signInternalPayload(
            'test-super-secret-realtime-key',
            $timestamp,
            $request->body(),
        );
        $decoded = json_decode($request->body(), true);

        return $request->url() === 'http://127.0.0.1:6002/internal/publish'
            && hash_equals($expected, $signature)
            && ($decoded['kind'] ?? null) === 'broadcast'
            && ($decoded['app_id'] ?? null) === $app->id
            && ($decoded['channel'] ?? null) === 'lobby'
            && ($decoded['event'] ?? null) === 'announcement';
    });

    // Oversized payload (> 1 KB) -> 422
    $this->postJson('/api/v1/realtime/broadcast', [
        'channel' => 'lobby',
        'event' => 'announcement',
        'payload' => ['huge' => str_repeat('a', 1500)],
    ], [
        'X-Zenbase-Api-Key' => $app->secret_key,
    ])->assertStatus(422);

    app(TenantManagerService::class)->deleteDatabase($app);
});
