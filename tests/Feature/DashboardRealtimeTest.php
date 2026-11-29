<?php

use App\Models\App;
use App\Models\User;
use App\Services\TenantManagerService;
use Illuminate\Support\Facades\Http;

test('application owner can view and update realtime settings and issue inspector tokens', function () {
    config()->set('zenbase.realtime.enabled', true);
    config()->set('zenbase.realtime.public_url', 'https://rt.example.com');
    config()->set('zenbase.realtime.internal_url', 'http://127.0.0.1:6002');
    config()->set('zenbase.realtime.secret', 'dashboard-realtime-secret');

    Http::fake([
        'http://127.0.0.1:6002/internal/stats*' => Http::response([
            'ws_connections' => 3,
            'sse_connections' => 1,
            'total_connections' => 4,
            'channels_count' => 2,
            'presence_members_count' => 2,
            'uptime_seconds' => 120,
        ], 200),
        'http://127.0.0.1:6002/internal/publish' => Http::response(['ok' => true, 'delivered' => 1], 200),
    ]);

    $owner = User::factory()->create(['max_connections_per_app' => 500]);
    $app = App::factory()->create(['user_id' => $owner->id]);

    $this->actingAs($owner)
        ->get(route('dashboard.apps.realtime', $app))
        ->assertOk();

    $this->actingAs($owner)
        ->put(route('dashboard.apps.realtime.update', $app), [
            'enabled' => true,
            'allow_db_events' => true,
            'allow_presence' => true,
            'allow_broadcast' => true,
            'require_auth' => true,
            'allowed_collections' => ['messages', 'notifications'],
            'max_connections' => 250,
            'max_payload_kb' => 64,
        ])
        ->assertRedirect();

    $app->refresh();
    expect($app->realtimeSettings())->toMatchArray([
        'enabled' => true,
        'allow_db_events' => true,
        'allow_presence' => true,
        'allow_broadcast' => true,
        'require_auth' => true,
        'allowed_collections' => ['messages', 'notifications'],
        'max_connections' => 250,
        'max_payload_kb' => 64,
    ]);

    $this->actingAs($owner)
        ->postJson(route('dashboard.apps.realtime.token', $app))
        ->assertOk()
        ->assertJsonPath('data.ws_url', 'wss://rt.example.com/ws')
        ->assertJsonPath('data.sse_url', 'https://rt.example.com/sse');

    $this->actingAs($owner)
        ->postJson(route('dashboard.apps.realtime.broadcast', $app), [
            'channel' => 'broadcast:lobby',
            'event' => 'ping',
            'payload' => ['hello' => 'world'],
        ])
        ->assertOk()
        ->assertJsonPath('data.published', true);

    app(TenantManagerService::class)->deleteDatabase($app);
});

test('non-owners receive 404 on dashboard realtime routes', function () {
    $owner = User::factory()->create();
    $intruder = User::factory()->create();
    $app = App::factory()->create(['user_id' => $owner->id]);

    $this->actingAs($intruder)
        ->get(route('dashboard.apps.realtime', $app))
        ->assertNotFound();

    $this->actingAs($intruder)
        ->put(route('dashboard.apps.realtime.update', $app), [
            'enabled' => true,
            'allow_db_events' => true,
            'allow_presence' => true,
            'allow_broadcast' => true,
            'require_auth' => false,
            'max_connections' => 100,
            'max_payload_kb' => 32,
        ])
        ->assertNotFound();

    $this->actingAs($intruder)
        ->postJson(route('dashboard.apps.realtime.token', $app))
        ->assertNotFound();

    $this->actingAs($intruder)
        ->postJson(route('dashboard.apps.realtime.broadcast', $app), [
            'channel' => 'lobby',
            'event' => 'ping',
        ])
        ->assertNotFound();

    app(TenantManagerService::class)->deleteDatabase($app);
});
