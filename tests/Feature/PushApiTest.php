<?php

use App\Models\App;
use App\Models\User;
use App\Services\TenantManagerService;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Http;

function configurePushNodeServer(): void
{
    config()->set('zenbase.realtime.enabled', true);
    config()->set('zenbase.realtime.public_url', 'https://realtime.zenbase.test');
    config()->set('zenbase.realtime.internal_url', 'http://127.0.0.1:6002');
    config()->set('zenbase.realtime.secret', 'push-internal-hmac-secret');
}

/**
 * @param  array<string, mixed>  $pushOverrides
 */
function makePushApp(array $pushOverrides = [], ?User $owner = null): App
{
    $user = $owner ?? User::factory()->create();

    return App::factory()->create([
        'user_id' => $user->id,
        'settings' => [
            'rate_limit' => 120,
            'push' => [
                'enabled' => true,
                'require_auth_to_register' => false,
                'allow_secret_key_send' => true,
                'allow_public_key_send' => false,
                'allow_web_push' => true,
                'allow_ws_push' => true,
                'allow_unifiedpush' => true,
                'default_ttl_seconds' => 86400,
                'max_devices' => 1000,
                'vapid_subject' => 'mailto:push@zenbase.test',
                ...$pushOverrides,
            ],
        ],
    ]);
}

test('push config auto-generates VAPID public key without exposing private key', function () {
    $app = makePushApp();

    $response = $this->getJson('/api/v1/push/config', [
        'X-Zenbase-Api-Key' => $app->public_key,
    ])
        ->assertOk()
        ->assertJsonPath('data.enabled', true)
        ->assertJsonPath('data.capabilities.web_push', true);

    $publicKey = (string) $response->json('data.vapid_public_key');
    expect($publicKey)->not->toBeEmpty()
        ->and($response->json('data.vapid_private_key'))->toBeNull();

    $app->refresh();
    expect($app->vapidPrivateKey())->not->toBeNull();

    app(TenantManagerService::class)->deleteDatabase($app);
});

test('dedicated zb_push_key_ sends notifications to topics and is isolated from DB/API routes', function () {
    configurePushNodeServer();

    $app = makePushApp(['allow_secret_key_send' => false, 'allow_public_key_send' => false]);

    // Dedicated push key MUST NOT grant access to DB API routes
    $this->getJson('/api/v1/collections', [
        'X-Zenbase-Api-Key' => (string) $app->push_key,
    ])->assertUnauthorized();

    // Register a WS device and subscribe to "orders"
    $reg = $this->postJson('/api/v1/push/register', [
        'platform' => 'android',
        'device_name' => 'Pixel 9',
    ], [
        'X-Zenbase-Api-Key' => $app->public_key,
    ])->assertCreated();

    $deviceToken = (string) $reg->json('data.token');
    expect($deviceToken)->toStartWith('zb_push_');

    $this->postJson('/api/v1/push/topics/subscribe', [
        'token' => $deviceToken,
        'topic' => 'orders',
    ], [
        'X-Zenbase-Api-Key' => $app->public_key,
    ])
        ->assertOk()
        ->assertJsonPath('data.topics', ['orders']);

    // Public key and secret key rejected when disabled on app
    $this->postJson('/api/v1/push/send', [
        'to' => ['topic' => 'orders'],
        'notification' => ['title' => 'Blocked', 'body' => 'Nope'],
    ], ['X-Zenbase-Api-Key' => $app->public_key])->assertForbidden();

    $this->postJson('/api/v1/push/send', [
        'to' => ['topic' => 'orders'],
        'notification' => ['title' => 'Blocked', 'body' => 'Nope'],
    ], ['X-Zenbase-Api-Key' => $app->secret_key])->assertForbidden();

    // Dedicated Push Server Key succeeds standalone
    Http::fake([
        'http://127.0.0.1:6002/internal/push/deliver' => function (HttpClientRequest $request) {
            $decoded = json_decode($request->body(), true);
            $msgId = $decoded['items'][0]['message_id'];

            return Http::response([
                'ok' => true,
                'delivered_live_ids' => [$msgId],
                'webpush_sent_ids' => [],
                'offline_ids' => [],
                'gone_tokens' => [],
                'failed' => [],
            ], 200);
        },
    ]);

    $this->postJson('/api/v1/push/send', [
        'to' => ['topic' => 'orders'],
        'notification' => [
            'title' => 'Nouvelle commande #42',
            'body' => '49 EUR reçus',
        ],
        'data' => ['order_id' => 42],
        'priority' => 'high',
    ], [
        'X-Zenbase-Push-Key' => (string) $app->push_key,
    ])
        ->assertOk()
        ->assertJsonPath('data.targeted', 1)
        ->assertJsonPath('data.delivered_live', 1)
        ->assertJsonPath('data.queued', 0);

    app(TenantManagerService::class)->deleteDatabase($app);
});

test('web push registration validates subscription and automatically prunes 410 Gone devices', function () {
    configurePushNodeServer();

    $app = makePushApp();

    // Invalid web subscription rejected
    $this->postJson('/api/v1/push/register', [
        'platform' => 'web',
        'subscription' => ['endpoint' => 'http://insecure.local'],
    ], ['X-Zenbase-Api-Key' => $app->public_key])->assertStatus(422);

    // Valid web subscription accepted
    $reg = $this->postJson('/api/v1/push/register', [
        'platform' => 'web',
        'device_name' => 'Firefox',
        'subscription' => [
            'endpoint' => 'https://updates.push.services.mozilla.com/wpush/v2/abc',
            'keys' => ['p256dh' => 'test_p256dh', 'auth' => 'test_auth'],
        ],
    ], ['X-Zenbase-Api-Key' => $app->public_key])->assertCreated();

    $deviceToken = (string) $reg->json('data.token');

    Http::fake([
        'http://127.0.0.1:6002/internal/push/deliver' => function (HttpClientRequest $request) use ($deviceToken) {
            $decoded = json_decode($request->body(), true);
            $msgId = $decoded['items'][0]['message_id'];

            expect($decoded['vapid']['public_key'])->not->toBeEmpty()
                ->and($decoded['vapid']['private_key'])->not->toBeEmpty();

            return Http::response([
                'ok' => true,
                'delivered_live_ids' => [],
                'webpush_sent_ids' => [],
                'offline_ids' => [],
                'gone_tokens' => [$deviceToken],
                'failed' => [$msgId => 'Subscription expired (HTTP 410).'],
            ], 200);
        },
    ]);

    $this->postJson('/api/v1/push/send', [
        'to' => ['token' => $deviceToken],
        'notification' => ['title' => 'Ping', 'body' => 'Test'],
    ], ['X-Zenbase-Push-Key' => (string) $app->push_key])
        ->assertOk()
        ->assertJsonPath('data.failed', 1)
        ->assertJsonPath('data.pruned_devices', 1);

    // Subsequent pending call must return 404 because the dead device was pruned
    $this->getJson('/api/v1/push/pending?token='.urlencode($deviceToken), [
        'X-Zenbase-Api-Key' => $app->public_key,
    ])->assertNotFound();

    app(TenantManagerService::class)->deleteDatabase($app);
});

test('sovereign UnifiedPush gateway responds to discovery GET and delivers POST payloads', function () {
    configurePushNodeServer();

    Http::fake([
        'http://127.0.0.1:6002/internal/push/deliver' => Http::response([
            'ok' => true,
            'delivered_live_ids' => [],
            'webpush_sent_ids' => [],
            'offline_ids' => [],
            'gone_tokens' => [],
            'failed' => [],
        ], 200),
    ]);

    $app = makePushApp(['allow_unifiedpush' => true]);

    $reg = $this->postJson('/api/v1/push/register', [
        'platform' => 'unifiedpush',
        'device_name' => 'Android UP',
    ], ['X-Zenbase-Api-Key' => $app->public_key])->assertCreated();

    $token = (string) $reg->json('data.token');

    $this->getJson("/api/v1/push/up/{$app->id}/{$token}")
        ->assertOk()
        ->assertJsonPath('unifiedpush.version', 1);

    $this->postJson("/api/v1/push/up/{$app->id}/{$token}", [
        'title' => 'UnifiedPush Alert',
        'message' => 'Delivered without Google',
    ])
        ->assertCreated()
        ->assertJsonPath('data.targeted', 1);

    $pending = $this->getJson('/api/v1/push/pending?token='.urlencode($token), [
        'X-Zenbase-Api-Key' => $app->public_key,
    ])->assertOk();

    expect($pending->json('data.0.notification.title'))->toBe('UnifiedPush Alert')
        ->and($pending->json('data.0.data.unifiedpush'))->toBeTrue();

    app(TenantManagerService::class)->deleteDatabase($app);
});
