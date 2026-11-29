<?php

use App\Models\App;
use App\Modules\Auth\Actions\AuthManager;
use App\Services\TenantManagerService;
use Illuminate\Support\Facades\Http;

test('web functions can send sovereign push notifications via $context->push->sendToUser and sendToTopic', function () {
    config()->set('zenbase.realtime.enabled', false);
    Http::fake();

    $app = App::factory()->create([
        'settings' => [
            'push' => [
                'enabled' => true,
                'allow_ws_push' => true,
            ],
        ],
    ]);

    app(TenantManagerService::class)->connect($app);
    $signUp = app(AuthManager::class)->signUp('bob@example.com', 'secret123', 'Bob');
    $userId = (string) $signUp['user']->id;

    $reg = $this->postJson('/api/v1/push/register', [
        'platform' => 'android',
        'device_name' => 'Bob Phone',
    ], [
        'X-Zenbase-Api-Key' => $app->public_key,
        'X-Zenbase-User-Token' => $signUp['token'],
    ])->assertCreated();

    $token = (string) $reg->json('data.token');

    $app->functions()->create([
        'name' => 'notify-buyer',
        'code' => <<<'PHP'
return function ($event, $context) {
    return $context->push->sendToUser(
        $event['payload']['user_id'],
        'Paiement confirmé',
        'Votre commande est validée.',
        ['order_id' => 77],
    );
};
PHP,
        'env_variables' => [],
        'logs' => [],
        'is_active' => true,
    ]);

    $this->postJson('/api/v1/functions/notify-buyer/invoke', [
        'user_id' => $userId,
    ], ['X-Zenbase-Api-Key' => $app->public_key])
        ->assertOk()
        ->assertJsonPath('data.targeted', 1)
        ->assertJsonPath('data.queued', 1);

    $pending = $this->getJson('/api/v1/push/pending?token='.urlencode($token), [
        'X-Zenbase-Api-Key' => $app->public_key,
    ])->assertOk();

    expect($pending->json('data.0.notification.title'))->toBe('Paiement confirmé')
        ->and($pending->json('data.0.data.order_id'))->toBe(77);

    app(TenantManagerService::class)->deleteDatabase($app);
});
