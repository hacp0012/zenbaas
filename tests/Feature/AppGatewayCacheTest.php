<?php

use App\Models\App;
use App\Models\AppCors;
use App\Models\User;
use App\Services\AppGatewayCacheService;
use App\Services\TenantManagerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

test('gateway cache resolves app, owner, and cors origins without hitting central sqlite on cache hit', function () {
    config()->set('zenbase.performance.gateway_cache_enabled', true);

    $owner = User::factory()->create();
    $app = App::factory()->create(['user_id' => $owner->id]);
    AppCors::query()->create([
        'app_id' => $app->id,
        'origin' => 'https://app.example.test',
    ]);

    $gatewayCache = app(AppGatewayCacheService::class);

    // First lookup populates cache
    $first = $gatewayCache->resolveByApiKey($app->public_key);
    expect($first)->not->toBeNull()
        ->and($first['role'])->toBe('public')
        ->and($first['app']->id)->toBe($app->id)
        ->and($first['app']->user?->id)->toBe($owner->id)
        ->and($first['cors_origins'])->toBe(['https://app.example.test']);

    // Verify cached payload never stores sensitive user credentials
    $rawCached = Cache::get('zenbase:gw:app:'.$app->id);
    expect($rawCached)->toBeArray()
        ->and($rawCached['user'])->not->toHaveKey('password')
        ->and($rawCached['user'])->not->toHaveKey('two_factor_secret')
        ->and($rawCached['user'])->not->toHaveKey('remember_token');

    // Second lookup must execute ZERO queries on the central connection
    $central = DB::connection();
    $central->flushQueryLog();
    $central->enableQueryLog();

    $second = $gatewayCache->resolveByApiKey($app->public_key);
    $secretLookup = $gatewayCache->resolveByApiKey($app->secret_key);
    $pushLookup = $gatewayCache->resolveByPushKey((string) $app->push_key);

    expect($central->getQueryLog())->toBeEmpty()
        ->and($second['app']->id)->toBe($app->id)
        ->and($secretLookup['role'])->toBe('secret')
        ->and($pushLookup['app']->id)->toBe($app->id);
});

test('gateway cache invalidates immediately on api key rotation, cors update, and owner suspension', function () {
    config()->set('zenbase.performance.gateway_cache_enabled', true);

    $owner = User::factory()->create(['is_suspended' => false]);
    $app = App::factory()->create(['user_id' => $owner->id]);

    // Warm the gateway cache via a real API call
    $this->getJson('/api/v1/collections', [
        'X-Zenbase-Api-Key' => $app->public_key,
        'Origin' => 'https://allowed.example.test',
    ])->assertOk();

    // 1. Adding a strict CORS origin invalidates cached origins immediately
    AppCors::query()->create([
        'app_id' => $app->id,
        'origin' => 'https://only-this.example.test',
    ]);

    $this->getJson('/api/v1/collections', [
        'X-Zenbase-Api-Key' => $app->public_key,
        'Origin' => 'https://blocked.example.test',
    ])->assertForbidden();

    // 2. Rotating the public key invalidates the old key immediately
    $oldPublicKey = $app->public_key;
    $newPublicKey = App::generatePublicKey();
    $app->update(['public_key' => $newPublicKey]);

    $this->getJson('/api/v1/collections', [
        'X-Zenbase-Api-Key' => $oldPublicKey,
        'Origin' => 'https://only-this.example.test',
    ])->assertUnauthorized();

    $this->getJson('/api/v1/collections', [
        'X-Zenbase-Api-Key' => $newPublicKey,
        'Origin' => 'https://only-this.example.test',
    ])->assertOk();

    // 3. Suspending the owner invalidates cached app immediately
    $owner->update(['is_suspended' => true]);

    $this->getJson('/api/v1/collections', [
        'X-Zenbase-Api-Key' => $newPublicKey,
        'Origin' => 'https://only-this.example.test',
    ])->assertForbidden();

    app(TenantManagerService::class)->deleteDatabase($app);
});
