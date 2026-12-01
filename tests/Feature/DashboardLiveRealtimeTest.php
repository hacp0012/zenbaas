<?php

use App\Models\App;
use App\Models\SupportMessage;
use App\Models\User;
use App\Modules\Database\Engines\NoSqlDatabaseEngine;
use App\Modules\Realtime\Services\RealtimeTokenService;
use App\Services\DashboardRealtimeService;
use App\Services\TenantManagerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

test('dashboard realtime token endpoints enforce strict user, app ownership, and admin isolation', function () {
    config()->set('zenbase.realtime.enabled', true);
    config()->set('zenbase.realtime.public_url', 'https://zenbase.example.com/rt');
    config()->set('zenbase.realtime.internal_url', 'http://127.0.0.1:6002');
    config()->set('zenbase.realtime.secret', 'live-dashboard-test-secret');

    $admin = User::factory()->admin()->create();
    $owner = User::factory()->create();
    $intruder = User::factory()->create();

    // Public Realtime explicitly disabled on this app, yet Dashboard Live token must still work
    $app = App::factory()->create([
        'user_id' => $owner->id,
        'settings' => [
            'realtime' => ['enabled' => false],
        ],
    ]);

    $tokenService = app(RealtimeTokenService::class);

    // 1. Client user token scoped strictly to __zenbase_user_{id}__
    $userResp = $this->actingAs($owner)
        ->postJson(route('dashboard.realtime.token'))
        ->assertOk()
        ->assertJsonPath('data.ws_url', 'wss://zenbase.example.com/rt/ws');

    $userClaims = $tokenService->verifyToken((string) $userResp->json('data.token'));
    expect($userClaims['app_id'])->toBe(DashboardRealtimeService::userScope($owner->id));
    expect($userClaims['perms']['broadcast'])->toBeTrue();

    // 2. App dashboard token works even when public Realtime is disabled
    $appResp = $this->actingAs($owner)
        ->postJson(route('dashboard.apps.dashboard_realtime.token', $app))
        ->assertOk();

    $appClaims = $tokenService->verifyToken((string) $appResp->json('data.token'));
    expect($appClaims['app_id'])->toBe(DashboardRealtimeService::appDashboardScope($app));

    // 3. Intruder cannot request another user's app token (404) or admin token (403)
    $this->actingAs($intruder)
        ->postJson(route('dashboard.apps.dashboard_realtime.token', $app))
        ->assertNotFound();

    $this->actingAs($owner)
        ->postJson(route('admin.realtime.token'))
        ->assertForbidden();

    // 4. Admin gets __zenbase_admin__ scoped token
    $adminResp = $this->actingAs($admin)
        ->postJson(route('admin.realtime.token'))
        ->assertOk();

    $adminClaims = $tokenService->verifyToken((string) $adminResp->json('data.token'));
    expect($adminClaims['app_id'])->toBe(DashboardRealtimeService::ADMIN_SCOPE);

    app(TenantManagerService::class)->deleteDatabase($app);
});

test('support messages and admin replies broadcast to both admin and owning client scopes', function () {
    config()->set('zenbase.realtime.enabled', true);
    config()->set('zenbase.realtime.internal_url', 'http://127.0.0.1:6002');
    config()->set('zenbase.realtime.secret', 'live-support-secret');

    Http::fake([
        'http://127.0.0.1:6002/internal/publish' => Http::response(['ok' => true, 'delivered' => 1], 200),
    ]);

    $admin = User::factory()->admin()->create();
    $client = User::factory()->create();

    $this->actingAs($client)
        ->post(route('dashboard.support.store'), [
            'category' => SupportMessage::CATEGORY_SUPPORT,
            'priority' => SupportMessage::PRIORITY_NORMAL,
            'subject' => 'Question Realtime',
            'body' => 'Est-ce que le mode Live fonctionne sur le support ?',
        ])
        ->assertRedirect();

    $message = SupportMessage::query()->firstOrFail();

    Http::assertSent(function (HttpClientRequest $request): bool {
        $data = json_decode($request->body(), true);

        return $request->url() === 'http://127.0.0.1:6002/internal/publish'
            && ($data['app_id'] ?? null) === DashboardRealtimeService::ADMIN_SCOPE
            && ($data['channel'] ?? null) === 'support'
            && ($data['event'] ?? null) === 'support.created';
    });

    Http::assertSent(function (HttpClientRequest $request) use ($client): bool {
        $data = json_decode($request->body(), true);

        return ($data['app_id'] ?? null) === DashboardRealtimeService::userScope($client->id)
            && ($data['channel'] ?? null) === 'support'
            && ($data['event'] ?? null) === 'support.created';
    });

    // Admin replies -> client scope receives support.admin_reply
    $this->actingAs($admin)
        ->post(route('admin.support.reply', $message), [
            'body' => 'Oui, en temps réel !',
        ])
        ->assertRedirect();

    Http::assertSent(function (HttpClientRequest $request) use ($client): bool {
        $data = json_decode($request->body(), true);

        return ($data['app_id'] ?? null) === DashboardRealtimeService::userScope($client->id)
            && ($data['event'] ?? null) === 'support.admin_reply';
    });
});

test('database mutations notify app dashboard scope even when public realtime is disabled and throttle bursts', function () {
    config()->set('zenbase.realtime.enabled', true);
    config()->set('zenbase.realtime.internal_url', 'http://127.0.0.1:6002');
    config()->set('zenbase.realtime.secret', 'live-db-secret');

    Http::fake([
        'http://127.0.0.1:6002/internal/publish' => Http::response(['ok' => true, 'delivered' => 1], 200),
    ]);

    $owner = User::factory()->create();
    $app = App::factory()->create([
        'user_id' => $owner->id,
        'settings' => [
            'realtime' => ['enabled' => false],
        ],
    ]);

    $tenantManager = app(TenantManagerService::class);
    $engine = app(NoSqlDatabaseEngine::class);
    $tenantManager->connect($app);

    // Burst of 3 writes within the same second should only emit 1 throttled internal publish
    $engine->create('orders', ['title' => 'Order 1']);
    $engine->create('orders', ['title' => 'Order 2']);
    $engine->create('orders', ['title' => 'Order 3']);

    $dashboardDbPublishes = Http::recorded(function (HttpClientRequest $request) use ($app): bool {
        $data = json_decode($request->body(), true);

        return ($data['app_id'] ?? null) === DashboardRealtimeService::appDashboardScope($app)
            && ($data['channel'] ?? null) === 'db';
    });

    expect($dashboardDbPublishes)->toHaveCount(1);

    $tenantManager->deleteDatabase($app);
});
