<?php

use App\Mcp\Prompts\SetupPushNotificationsPrompt;
use App\Mcp\Prompts\SetupRealtimeFeaturePrompt;
use App\Mcp\Resources\AppOverviewResource;
use App\Mcp\Resources\AppSecurityResource;
use App\Mcp\Resources\PushDocsResource;
use App\Mcp\Servers\ZenbaseAppServer;
use App\Mcp\Support\McpAppContext;
use App\Mcp\Tools\Push\ListPushDevicesTool;
use App\Mcp\Tools\Push\ListPushMessagesTool;
use App\Mcp\Tools\Push\ListPushTopicsTool;
use App\Mcp\Tools\Push\SendPushNotificationTool;
use App\Mcp\Tools\Realtime\GetRealtimeStatusTool;
use App\Mcp\Tools\Realtime\PublishRealtimeBroadcastTool;
use App\Models\App;
use App\Models\User;
use App\Modules\Push\Services\PushService;
use App\Services\TenantManagerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

/**
 * Helper to create a Zenbase app with Realtime, Push, and MCP settings.
 *
 * @param  array<string, mixed>  $mcpSettings
 * @param  array<string, mixed>  $extraSettings
 */
function makeRealtimePushMcpApp(array $mcpSettings = [], array $extraSettings = []): App
{
    $user = User::factory()->create();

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
                'max_payload_kb' => 64,
            ],
            'push' => [
                'enabled' => true,
                'require_auth_to_register' => false,
                'allow_secret_key_send' => true,
                'allow_public_key_send' => false,
                'allow_web_push' => true,
                'allow_ws_push' => true,
                'allow_unifiedpush' => true,
                'default_ttl_seconds' => 86400,
                'max_devices' => 500,
                'vapid_subject' => 'mailto:push@example.test',
                'vapid_public_key' => 'BPublicKeySample123456789',
                'vapid_private_key' => 'SUPER_SECRET_VAPID_PRIVATE_KEY_DO_NOT_LEAK',
            ],
            ...$extraSettings,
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

test('mcp exposes read-only realtime and push tools and hides write actions when allow_realtime_push is false', function () {
    $app = makeRealtimePushMcpApp([
        'enabled' => true,
        'read_only' => false,
        'allow_realtime_push' => false,
    ]);

    $listResponse = $this->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/list',
        'params' => [],
    ], [
        'Accept' => 'application/json, text/event-stream',
        'Authorization' => "Bearer {$app->secret_key}",
    ])->assertOk();

    $toolNames = collect($listResponse->json('result.tools'))->pluck('name')->all();

    expect($toolNames)->toContain(
        'get_realtime_status',
        'list_push_devices',
        'list_push_topics',
        'list_push_messages',
    );
    expect($toolNames)->not->toContain(
        'publish_realtime_broadcast',
        'send_push_notification',
    );

    // Direct call to gated tool is blocked
    $this->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 2,
        'method' => 'tools/call',
        'params' => [
            'name' => 'send_push_notification',
            'arguments' => [
                'all' => true,
                'title' => 'Blocked',
            ],
        ],
    ], [
        'Accept' => 'application/json, text/event-stream',
        'Authorization' => "Bearer {$app->secret_key}",
    ])->assertStatus(400)
        ->assertJsonPath('error.message', 'Tool [send_push_notification] not found.');

    app(TenantManagerService::class)->deleteDatabase($app);
});

test('mcp realtime and push tools work end-to-end and never leak push_key, vapid_private_key, or web push keys', function () {
    config([
        'zenbase.realtime.enabled' => true,
        'zenbase.realtime.secret' => 'test-realtime-secret',
        'zenbase.realtime.internal_url' => 'http://realtime.local',
        'zenbase.realtime.public_url' => 'https://rt.example.test',
    ]);

    Http::fake([
        'http://realtime.local/internal/stats*' => Http::response([
            'ws_connections' => 4,
            'sse_connections' => 1,
            'total_connections' => 5,
            'channels_count' => 2,
            'presence_members_count' => 3,
            'uptime_seconds' => 120,
        ], 200),
        'http://realtime.local/internal/publish' => Http::response(['ok' => true], 200),
        'http://realtime.local/internal/push/deliver' => Http::response([
            'delivered_live_ids' => [],
            'webpush_sent_ids' => [],
            'gone_tokens' => [],
            'failed' => [],
        ], 200),
    ]);

    $app = makeRealtimePushMcpApp([
        'enabled' => true,
        'read_only' => false,
        'allow_realtime_push' => true,
    ]);

    app(McpAppContext::class)->setApp($app);
    app(TenantManagerService::class)->connect($app);

    $pushService = app(PushService::class);
    $webDevice = $pushService->registerDevice($app, [
        'platform' => 'web',
        'device_name' => 'Chrome QA',
        'subscription' => [
            'endpoint' => 'https://push.example.test/sub/abc',
            'keys' => [
                'p256dh' => 'SECRET_P256DH_KEY_VALUE',
                'auth' => 'SECRET_AUTH_KEY_VALUE',
            ],
        ],
    ]);
    $pushService->subscribeTopics($webDevice['token'], ['orders', 'alerts']);

    // 1. get_realtime_status
    ZenbaseAppServer::tool(GetRealtimeStatusTool::class)
        ->assertOk()
        ->assertSee('wss://rt.example.test')
        ->assertSee('"ws_connections": 4')
        ->assertDontSee('test-realtime-secret');

    // 2. publish_realtime_broadcast
    ZenbaseAppServer::tool(PublishRealtimeBroadcastTool::class, [
        'channel' => 'announcements',
        'event' => 'ping',
        'payload' => ['hello' => 'world'],
    ])->assertOk()
        ->assertSee('"published": true')
        ->assertSee('announcements');

    // 3. send_push_notification
    ZenbaseAppServer::tool(SendPushNotificationTool::class, [
        'topic' => 'orders',
        'title' => 'Order #42',
        'body' => 'Ready for pickup',
        'data' => ['order_id' => '42'],
        'priority' => 'high',
    ])->assertOk()
        ->assertSee('"sent": true')
        ->assertSee('"targeted": 1');

    // 4. list_push_devices (MUST NOT expose p256dh or auth!)
    ZenbaseAppServer::tool(ListPushDevicesTool::class, ['topic' => 'orders'])
        ->assertOk()
        ->assertSee($webDevice['token'])
        ->assertSee('Chrome QA')
        ->assertSee('"has_web_subscription": true')
        ->assertDontSee('SECRET_P256DH_KEY_VALUE')
        ->assertDontSee('SECRET_AUTH_KEY_VALUE')
        ->assertDontSee('SUPER_SECRET_VAPID_PRIVATE_KEY_DO_NOT_LEAK');

    // 5. list_push_topics
    ZenbaseAppServer::tool(ListPushTopicsTool::class)
        ->assertOk()
        ->assertSee('orders')
        ->assertSee('alerts');

    // 6. list_push_messages
    ZenbaseAppServer::tool(ListPushMessagesTool::class, ['device_token' => $webDevice['token']])
        ->assertOk()
        ->assertSee('Order #42')
        ->assertSee('Ready for pickup');

    // 7. Resources never expose push_key or vapid_private_key
    ZenbaseAppServer::resource(AppOverviewResource::class)
        ->assertOk()
        ->assertSee('"devices_count": 1')
        ->assertSee('"has_vapid_keys": true')
        ->assertDontSee((string) $app->push_key)
        ->assertDontSee('SUPER_SECRET_VAPID_PRIVATE_KEY_DO_NOT_LEAK');

    ZenbaseAppServer::resource(AppSecurityResource::class)
        ->assertOk()
        ->assertSee('"allow_public_key_send": false')
        ->assertSee('"all_collections_exposed": true')
        ->assertDontSee((string) $app->push_key)
        ->assertDontSee('SUPER_SECRET_VAPID_PRIVATE_KEY_DO_NOT_LEAK');

    ZenbaseAppServer::resource(PushDocsResource::class)
        ->assertOk()
        ->assertSee('Zenbase Push');

    // 8. Guided prompts
    ZenbaseAppServer::prompt(SetupRealtimeFeaturePrompt::class, [
        'feature' => 'presence',
        'collection' => 'chat',
        'framework' => 'React + TypeScript',
    ])->assertOk()
        ->assertSee('presence')
        ->assertSee('get_realtime_status');

    ZenbaseAppServer::prompt(SetupPushNotificationsPrompt::class, [
        'platform' => 'web',
        'topic' => 'orders',
    ])->assertOk()
        ->assertSee('zenbase-sw.js')
        ->assertSee('zb_push_key_')
        ->assertDontSee((string) $app->push_key);

    app(TenantManagerService::class)->deleteDatabase($app);
});
