<?php

use App\Models\App;
use App\Models\User;
use App\Services\TenantManagerService;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

test('application owner can manage Zenbase Push settings within account push device quota, keys, service worker, and test sends', function () {
    config()->set('zenbase.realtime.enabled', false);
    Http::fake();

    $owner = User::factory()->create(['max_push_devices_per_app' => 100]);
    $app = App::factory()->create(['user_id' => $owner->id]);
    $initialPushKey = (string) $app->push_key;

    $this->actingAs($owner)
        ->get(route('dashboard.apps.push', $app))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('client/apps/push')
            ->where('pushSettings.max_devices', 100)
            ->where('accountMaxDevices', 100)
        );

    // Exceeding account push device quota is rejected with validation error
    $this->actingAs($owner)
        ->put(route('dashboard.apps.push.update', $app), [
            'enabled' => true,
            'require_auth_to_register' => false,
            'allow_secret_key_send' => true,
            'allow_public_key_send' => false,
            'allow_web_push' => true,
            'allow_ws_push' => true,
            'allow_unifiedpush' => true,
            'default_ttl_seconds' => 43200,
            'max_devices' => 5000,
            'vapid_subject' => 'mailto:alerts@example.com',
        ])
        ->assertSessionHasErrors('max_devices');

    // Within account push device quota succeeds
    $this->actingAs($owner)
        ->put(route('dashboard.apps.push.update', $app), [
            'enabled' => true,
            'require_auth_to_register' => false,
            'allow_secret_key_send' => true,
            'allow_public_key_send' => false,
            'allow_web_push' => true,
            'allow_ws_push' => true,
            'allow_unifiedpush' => true,
            'default_ttl_seconds' => 43200,
            'max_devices' => 80,
            'vapid_subject' => 'mailto:alerts@example.com',
        ])
        ->assertRedirect();

    $app->refresh();
    expect($app->pushSettings()['enabled'])->toBeTrue()
        ->and($app->pushSettings()['max_devices'])->toBe(80)
        ->and($app->pushSettings()['vapid_public_key'])->not->toBeNull()
        ->and($app->vapidPrivateKey())->not->toBeNull();

    // Rotate dedicated push key independently
    $this->actingAs($owner)
        ->post(route('dashboard.apps.push.regenerate_key', $app))
        ->assertRedirect();

    $app->refresh();
    expect($app->push_key)->not->toBe($initialPushKey)
        ->and((string) $app->push_key)->toStartWith('zb_push_key_');

    // Download pre-configured Service Worker
    $sw = $this->actingAs($owner)
        ->get(route('dashboard.apps.push.service_worker', $app))
        ->assertOk();

    expect($sw->getContent())->toContain('ZENBASE_PUSH_RECEIVED');

    // Send test notification
    $this->actingAs($owner)
        ->postJson(route('dashboard.apps.push.test_send', $app), [
            'target_type' => 'all',
            'title' => 'Hello',
            'body' => 'World',
        ])
        ->assertOk()
        ->assertJsonPath('data.targeted', 0);

    app(TenantManagerService::class)->deleteDatabase($app);
});

test('push max devices defaults to 10, reflects custom per-user push quota, and admin can configure WS/SSE and Push quotas independently', function () {
    config()->set('zenbase.realtime.enabled', false);

    $admin = User::factory()->admin()->create();

    // Default user inherits 10 Push devices and 10 WS/SSE connections by default
    $defaultUser = User::factory()->create([
        'max_connections_per_app' => null,
        'max_push_devices_per_app' => null,
    ]);
    $legacyApp = App::factory()->create([
        'user_id' => $defaultUser->id,
        'settings' => [
            'push' => [
                'enabled' => true,
                'max_devices' => 10000,
            ],
        ],
    ]);

    expect($defaultUser->maxConnectionsPerApp())->toBe(10)
        ->and($defaultUser->maxPushDevicesPerApp())->toBe(10)
        ->and($legacyApp->pushSettings()['max_devices'])->toBe(10);

    // Admin updates WS/SSE connections and Push devices independently via quota endpoint
    $this->actingAs($admin)
        ->patch(route('admin.users.update_quota', $defaultUser), [
            'max_apps' => 2,
            'max_storage_mb' => 250,
            'max_connections_per_app' => 45,
            'max_push_devices_per_app' => 350,
            'expires_at' => null,
        ])
        ->assertRedirect();

    $defaultUser->refresh();
    expect($defaultUser->max_connections_per_app)->toBe(45)
        ->and($defaultUser->max_push_devices_per_app)->toBe(350);

    $freshApp = App::factory()->create(['user_id' => $defaultUser->id, 'settings' => []]);

    $this->actingAs($defaultUser)
        ->get(route('dashboard.apps.push', $freshApp))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('client/apps/push')
            ->where('pushSettings.max_devices', 350)
            ->where('accountMaxDevices', 350)
        );

    // Admin can also create a client manually with explicit Push & WS/SSE ceilings
    $this->actingAs($admin)
        ->post(route('admin.users.store'), [
            'name' => 'Push Client',
            'email' => 'push-client@example.test',
            'password' => 'SecretPass123!',
            'max_apps' => 3,
            'max_storage_mb' => 500,
            'max_connections_per_app' => 25,
            'max_push_devices_per_app' => 75,
        ])
        ->assertRedirect();

    $created = User::query()->where('email', 'push-client@example.test')->firstOrFail();
    expect($created->max_connections_per_app)->toBe(25)
        ->and($created->max_push_devices_per_app)->toBe(75);

    app(TenantManagerService::class)->deleteDatabase($legacyApp);
    app(TenantManagerService::class)->deleteDatabase($freshApp);
});

test('non-owners receive 404 on dashboard push routes', function () {
    $owner = User::factory()->create();
    $intruder = User::factory()->create();
    $app = App::factory()->create(['user_id' => $owner->id]);

    $this->actingAs($intruder)
        ->get(route('dashboard.apps.push', $app))
        ->assertNotFound();

    $this->actingAs($intruder)
        ->post(route('dashboard.apps.push.regenerate_key', $app))
        ->assertNotFound();

    $this->actingAs($intruder)
        ->get(route('dashboard.apps.push.service_worker', $app))
        ->assertNotFound();

    $this->actingAs($intruder)
        ->postJson(route('dashboard.apps.push.test_send', $app), [
            'target_type' => 'all',
            'title' => 'Hack',
            'body' => 'Blocked',
        ])
        ->assertNotFound();

    app(TenantManagerService::class)->deleteDatabase($app);
});

test('admin can configure global default Realtime and Push settings inherited by new apps and Push docs render', function () {
    $admin = User::factory()->create(['is_admin' => true]);

    $this->actingAs($admin)
        ->put(route('admin.settings.configs.update'), [
            'default_user_expiration_days' => null,
            'default_user_max_storage_mb' => 250,
            'default_user_max_apps' => 3,
            'default_user_max_connections_per_app' => 500,
            'default_rate_limit_enabled' => true,
            'default_rate_limit_key_by' => 'app',
            'default_api_rate_limit' => 120,
            'default_auth_rate_limit' => 30,
            'default_functions_rate_limit' => 60,
            'default_storage_rate_limit' => 60,
            'default_mcp_rate_limit' => 120,
            'default_realtime_enabled' => true,
            'default_realtime_max_connections' => 500,
            'default_realtime_max_payload_kb' => 64,
            'default_realtime_require_auth' => true,
            'default_push_enabled' => true,
            'default_push_max_devices' => 500,
            'default_push_default_ttl_seconds' => 172800,
            'default_push_require_auth_to_register' => true,
            'default_push_allow_secret_key_send' => false,
            'default_push_vapid_subject' => 'mailto:ops@zenbase.io',
        ])
        ->assertRedirect();

    $owner = User::factory()->create([
        'max_connections_per_app' => null,
        'max_push_devices_per_app' => null,
    ]);
    $newApp = App::factory()->create(['user_id' => $owner->id, 'settings' => []]);

    expect($newApp->realtimeSettings())->toMatchArray([
        'enabled' => true,
        'max_connections' => 500,
        'max_payload_kb' => 64,
        'require_auth' => true,
    ]);

    expect($newApp->pushSettings())->toMatchArray([
        'enabled' => true,
        'max_devices' => 500,
        'default_ttl_seconds' => 172800,
        'require_auth_to_register' => true,
        'allow_secret_key_send' => false,
        'vapid_subject' => 'mailto:ops@zenbase.io',
    ]);

    $this->get('/docs?doc=docs/push-notifications.md')->assertOk();
    $this->get('/docs?doc=sdks/dart/doc/push.md')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('currentDoc.path', 'sdks/dart/doc/push.md'));
    $this->get('/docs?doc=sdks/dart/docs/push.md')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('currentDoc.path', 'sdks/dart/doc/push.md'));
    $this->get('/docs?doc=sdks/js-ts/docs/push.md')->assertOk();

    app(TenantManagerService::class)->deleteDatabase($newApp);
});
