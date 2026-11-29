<?php

use App\Models\App;
use App\Services\TenantManagerService;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Http;

test('web functions can broadcast realtime events via $context->realtime->broadcast()', function () {
    config()->set('zenbase.realtime.enabled', true);
    config()->set('zenbase.realtime.public_url', 'http://localhost:6002');
    config()->set('zenbase.realtime.internal_url', 'http://127.0.0.1:6002');
    config()->set('zenbase.realtime.secret', 'fn-realtime-secret');

    Http::fake([
        'http://127.0.0.1:6002/internal/publish' => Http::response(['ok' => true, 'delivered' => 1], 200),
    ]);

    $app = App::factory()->create([
        'settings' => [
            'realtime' => [
                'enabled' => true,
                'allow_broadcast' => true,
            ],
        ],
    ]);

    $app->functions()->create([
        'name' => 'notify-room',
        'code' => <<<'PHP'
return function ($event, $context) {
    $ok = $context->realtime->broadcast('lobby', 'order.paid', [
        'order_id' => $event['payload']['order_id'],
    ]);

    return ['broadcasted' => $ok];
};
PHP,
        'env_variables' => [],
        'logs' => [],
        'is_active' => true,
    ]);

    $this->postJson('/api/v1/functions/notify-room/invoke', [
        'order_id' => 'ORD-99',
    ], [
        'X-Zenbase-Api-Key' => $app->public_key,
    ])
        ->assertOk()
        ->assertJsonPath('data.broadcasted', true);

    Http::assertSent(function (HttpClientRequest $request) use ($app): bool {
        $decoded = json_decode($request->body(), true);

        return $request->url() === 'http://127.0.0.1:6002/internal/publish'
            && ($decoded['kind'] ?? null) === 'broadcast'
            && ($decoded['app_id'] ?? null) === $app->id
            && ($decoded['channel'] ?? null) === 'lobby'
            && ($decoded['event'] ?? null) === 'order.paid'
            && ($decoded['payload']['order_id'] ?? null) === 'ORD-99';
    });

    app(TenantManagerService::class)->deleteDatabase($app);
});

test('$context->realtime->broadcast() returns false without HTTP call when realtime is disabled on app', function () {
    config()->set('zenbase.realtime.enabled', true);
    config()->set('zenbase.realtime.internal_url', 'http://127.0.0.1:6002');
    config()->set('zenbase.realtime.secret', 'fn-realtime-secret');

    Http::fake();

    $app = App::factory()->create([
        'settings' => [
            'realtime' => ['enabled' => false],
        ],
    ]);

    $app->functions()->create([
        'name' => 'notify-disabled',
        'code' => <<<'PHP'
return function ($event, $context) {
    return ['broadcasted' => $context->realtime->broadcast('lobby', 'ping', [])];
};
PHP,
        'env_variables' => [],
        'logs' => [],
        'is_active' => true,
    ]);

    $this->postJson('/api/v1/functions/notify-disabled/invoke', [], [
        'X-Zenbase-Api-Key' => $app->public_key,
    ])
        ->assertOk()
        ->assertJsonPath('data.broadcasted', false);

    Http::assertNothingSent();

    app(TenantManagerService::class)->deleteDatabase($app);
});
