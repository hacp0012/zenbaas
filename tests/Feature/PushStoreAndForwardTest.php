<?php

use App\Models\App;
use App\Modules\Realtime\Services\RealtimeTokenService;
use App\Services\TenantManagerService;
use Illuminate\Support\Facades\Http;

test('Store & Forward queues offline messages, replays by since_seq, and advances last_seq_acked on ack', function () {
    config()->set('zenbase.realtime.enabled', true);
    config()->set('zenbase.realtime.public_url', 'https://realtime.zenbase.test');
    config()->set('zenbase.realtime.internal_url', 'http://127.0.0.1:6002');
    config()->set('zenbase.realtime.secret', 'sf-test-secret');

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

    $app = App::factory()->create([
        'settings' => [
            'realtime' => ['enabled' => false],
            'push' => [
                'enabled' => true,
                'allow_ws_push' => true,
            ],
        ],
    ]);

    $reg = $this->postJson('/api/v1/push/register', [
        'platform' => 'desktop',
        'device_name' => 'MacBook Pro',
    ], ['X-Zenbase-Api-Key' => $app->public_key])->assertCreated();

    $token = (string) $reg->json('data.token');

    // Issue a Realtime ticket scoped exclusively to this push device even when Realtime DB/Presence/Broadcast is OFF
    $ticketRes = $this->postJson('/api/v1/realtime/token', [
        'push_token' => $token,
    ], ['X-Zenbase-Api-Key' => $app->public_key])
        ->assertOk()
        ->assertJsonPath('data.capabilities.db', false)
        ->assertJsonPath('data.capabilities.push', true);

    $claims = app(RealtimeTokenService::class)->verifyToken((string) $ticketRes->json('data.token'));
    expect($claims['perms']['push'])->toBeTrue()
        ->and($claims['perms']['push_device_token'])->toBe($token);

    // Send 2 messages while device is offline
    $this->postJson('/api/v1/push/send', [
        'to' => ['token' => $token],
        'notification' => ['title' => 'First', 'body' => 'Msg 1'],
    ], ['X-Zenbase-Push-Key' => (string) $app->push_key])
        ->assertOk()
        ->assertJsonPath('data.queued', 1);

    $this->postJson('/api/v1/push/send', [
        'to' => ['token' => $token],
        'notification' => ['title' => 'Second', 'body' => 'Msg 2'],
    ], ['X-Zenbase-Push-Key' => (string) $app->push_key])
        ->assertOk()
        ->assertJsonPath('data.queued', 1);

    // Device reconnects and fetches pending messages
    $pending = $this->getJson('/api/v1/push/pending?token='.urlencode($token).'&since_seq=0', [
        'X-Zenbase-Api-Key' => $app->public_key,
    ])->assertOk();

    expect($pending->json('data'))->toHaveCount(2)
        ->and($pending->json('data.0.notification.title'))->toBe('First')
        ->and($pending->json('data.1.notification.title'))->toBe('Second');

    $firstId = (string) $pending->json('data.0.id');
    $firstSeq = (int) $pending->json('data.0.seq');

    // Acknowledge first message
    $this->postJson('/api/v1/push/ack', [
        'token' => $token,
        'message_ids' => [$firstId],
    ], ['X-Zenbase-Api-Key' => $app->public_key])
        ->assertOk()
        ->assertJsonPath('data.acked', 1);

    // Fetching since_seq = firstSeq only returns the second message
    $remaining = $this->getJson('/api/v1/push/pending?token='.urlencode($token).'&since_seq='.$firstSeq, [
        'X-Zenbase-Api-Key' => $app->public_key,
    ])->assertOk();

    expect($remaining->json('data'))->toHaveCount(1)
        ->and($remaining->json('data.0.notification.title'))->toBe('Second');

    app(TenantManagerService::class)->deleteDatabase($app);
});
