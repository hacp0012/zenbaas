<?php

use App\Actions\Fortify\CreateNewUser;
use App\Models\App;
use App\Models\PlatformSetting;
use App\Models\User;
use App\Services\TenantManagerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

test('passkeys middleware aligns relying party id and allowed origins with served domain and reverse proxy headers', function () {
    $user = User::factory()->create();

    config()->set('fortify.passkeys.explicit_relying_party_id', false);
    config()->set('fortify.passkeys.explicit_allowed_origins', false);
    config()->set('passkeys.relying_party_id', 'localhost');
    config()->set('passkeys.allowed_origins', ['http://localhost:8000']);

    $response = $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->withHeaders([
            'X-Forwarded-Proto' => 'https',
            'X-Forwarded-Host' => 'app.zenbase.example',
            'Origin' => 'https://app.zenbase.example',
        ])
        ->getJson('https://app.zenbase.example/user/passkeys/options');

    $response->assertOk();
    expect(config('passkeys.relying_party_id'))->toBe('app.zenbase.example');
    expect(config('passkeys.allowed_origins'))->toContain('https://app.zenbase.example');
});

test('passkeys middleware respects explicit allowed origins override', function () {
    $user = User::factory()->create();

    config()->set('fortify.passkeys.explicit_relying_party_id', true);
    config()->set('fortify.passkeys.explicit_allowed_origins', true);
    config()->set('passkeys.relying_party_id', 'strict.zenbase.example');
    config()->set('passkeys.allowed_origins', ['https://strict.zenbase.example']);

    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->withHeaders([
            'Origin' => 'https://other.zenbase.example',
        ])
        ->getJson('https://other.zenbase.example/user/passkeys/options')
        ->assertOk();

    expect(config('passkeys.relying_party_id'))->toBe('strict.zenbase.example');
    expect(config('passkeys.allowed_origins'))->toBe(['https://strict.zenbase.example']);
});

test('passkeys registration and login options expose bare zenbase.me rpID and strict https://zenbase.me origin', function () {
    $user = User::factory()->create();

    config()->set('fortify.passkeys.explicit_relying_party_id', true);
    config()->set('fortify.passkeys.explicit_allowed_origins', true);
    config()->set('passkeys.relying_party_id', 'https://Zenbase.me/');
    config()->set('passkeys.allowed_origins', ['https://zenbase.me/']);

    $registrationOptions = $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->withHeaders([
            'X-Forwarded-Proto' => 'https',
            'X-Forwarded-Host' => 'zenbase.me',
            'Origin' => 'https://zenbase.me',
        ])
        ->getJson('https://zenbase.me/user/passkeys/options')
        ->assertOk();

    expect($registrationOptions->json('options.rp.id'))->toBe('zenbase.me');
    expect(config('passkeys.relying_party_id'))->toBe('zenbase.me');
    expect(config('passkeys.allowed_origins'))->toBe(['https://zenbase.me']);

    $this->post('/logout');

    $loginOptions = $this->withHeaders([
        'X-Forwarded-Proto' => 'https',
        'X-Forwarded-Host' => 'zenbase.me',
        'Origin' => 'https://zenbase.me',
    ])
        ->getJson('https://zenbase.me/passkeys/login/options')
        ->assertOk();

    expect($loginOptions->json('options.rpId'))->toBe('zenbase.me');

    $wellKnown = $this->withHeaders([
        'X-Forwarded-Proto' => 'https',
        'X-Forwarded-Host' => 'zenbase.me',
    ])
        ->getJson('http://zenbase.me/.well-known/passkey-endpoints')
        ->assertOk();

    expect($wellKnown->json('enroll'))->toBe('https://zenbase.me/settings/security');
    expect($wellKnown->json('manage'))->toBe('https://zenbase.me/settings/security');
});

test('admin configures global and per-user simultaneous connections limits and app realtime enforces the ceiling', function () {
    $admin = User::factory()->admin()->create();

    $this->actingAs($admin)
        ->put(route('admin.settings.configs.update'), [
            'default_user_expiration_days' => null,
            'default_user_max_storage_mb' => 100,
            'default_user_max_apps' => 2,
            'default_user_max_connections_per_app' => 65,
            'default_rate_limit_enabled' => true,
            'default_rate_limit_key_by' => 'app',
            'default_api_rate_limit' => 120,
            'default_auth_rate_limit' => 30,
            'default_functions_rate_limit' => 60,
            'default_storage_rate_limit' => 60,
            'default_mcp_rate_limit' => 120,
        ])
        ->assertRedirect()
        ->assertSessionHas('success');

    expect(PlatformSetting::allSettings()['default_user_max_connections_per_app'])->toBe(65);

    $newClient = app(CreateNewUser::class)->create([
        'name' => 'VPS Client',
        'email' => 'vps-client@zenbase.test',
        'password' => 'Password123!',
        'password_confirmation' => 'Password123!',
    ]);
    $newClient->forceFill(['email_verified_at' => now()])->save();

    expect($newClient->maxConnectionsPerApp())->toBe(65);

    // Admin tightens this specific client's ceiling to 40 connections/app
    $this->actingAs($admin)
        ->patch(route('admin.users.update_quota', $newClient), [
            'max_apps' => 2,
            'max_storage_mb' => 100,
            'max_connections_per_app' => 40,
            'expires_at' => null,
        ])
        ->assertRedirect()
        ->assertSessionHas('success');

    $newClient->refresh();
    expect($newClient->max_connections_per_app)->toBe(40);

    $app = App::factory()->create([
        'user_id' => $newClient->id,
        'settings' => [
            'realtime' => [
                'enabled' => true,
                'max_connections' => 200,
            ],
        ],
    ]);

    // Effective runtime limit is capped by the account ceiling
    expect($app->realtimeSettings()['max_connections'])->toBe(40);

    // Client cannot raise app max_connections above their account ceiling (40)
    $this->actingAs($newClient)
        ->from(route('dashboard.apps.realtime', $app))
        ->put(route('dashboard.apps.realtime.update', $app), [
            'enabled' => true,
            'allow_db_events' => true,
            'allow_presence' => true,
            'allow_broadcast' => true,
            'require_auth' => true,
            'max_connections' => 60,
            'max_payload_kb' => 32,
        ])
        ->assertSessionHasErrors('max_connections');

    // Values within the ceiling succeed
    $this->actingAs($newClient)
        ->put(route('dashboard.apps.realtime.update', $app), [
            'enabled' => true,
            'allow_db_events' => true,
            'allow_presence' => true,
            'allow_broadcast' => true,
            'require_auth' => true,
            'max_connections' => 40,
            'max_payload_kb' => 32,
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    app(TenantManagerService::class)->deleteDatabase($app);
});

test('authenticated client can view dedicated account quota page and guests are redirected', function () {
    $this->get(route('quota.show'))->assertRedirect(route('login'));

    $client = User::factory()->create([
        'max_apps' => 3,
        'max_storage_mb' => 250,
        'max_connections_per_app' => 75,
    ]);

    $this->actingAs($client)
        ->get(route('quota.show'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('settings/quota')
            ->where('auth.user.max_apps', 3)
            ->where('auth.user.max_storage_mb', 250)
            ->where('auth.user.max_connections_per_app', 75)
        );
});

test('app overview and admin overview include realtime, push, and security summaries', function () {
    Http::fake([
        '*/health' => Http::response(['status' => 'ok'], 200),
    ]);

    $admin = User::factory()->admin()->create();
    $client = User::factory()->create(['max_connections_per_app' => 120]);
    $app = App::factory()->create([
        'user_id' => $client->id,
        'settings' => [
            'realtime' => [
                'enabled' => true,
                'max_connections' => 80,
            ],
            'push' => [
                'enabled' => true,
                'max_devices' => 500,
            ],
        ],
    ]);

    $this->actingAs($client)
        ->get(route('dashboard.apps.show', $app))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('client/apps/show')
            ->where('analytics.realtime_summary.enabled', true)
            ->where('analytics.realtime_summary.max_connections', 80)
            ->where('analytics.realtime_summary.account_max_connections', 120)
            ->where('analytics.push_summary.enabled', true)
            ->has('analytics.security_summary.mcp_enabled')
        );

    $this->actingAs($admin)
        ->get(route('admin.dashboard'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('admin/dashboard')
            ->where('stats.realtime_enabled_apps', 1)
            ->where('stats.push_enabled_apps', 1)
            ->has('stats.default_max_connections_per_app')
            ->has('systemHealth.realtime_server_configured')
        );

    app(TenantManagerService::class)->deleteDatabase($app);
});
