<?php

use App\Models\App;
use App\Modules\Database\Engines\NoSqlDatabaseEngine;
use App\Modules\Realtime\Services\RealtimePublisherService;
use App\Services\TenantManagerService;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Http;

function configureRealtimeForDbTests(): void
{
    config()->set('zenbase.realtime.enabled', true);
    config()->set('zenbase.realtime.public_url', 'http://localhost:6002');
    config()->set('zenbase.realtime.internal_url', 'http://127.0.0.1:6002');
    config()->set('zenbase.realtime.secret', 'db-realtime-test-secret');
}

test('NoSqlDatabaseEngine publishes signed DB realtime events for create, update, delete, and collection delete while stripping BLOB data', function () {
    configureRealtimeForDbTests();

    $publishedEvents = [];

    Http::fake([
        'http://127.0.0.1:6002/internal/publish' => function (HttpClientRequest $request) use (&$publishedEvents) {
            $timestamp = $request->header('X-Zenbase-Timestamp')[0] ?? '';
            $signature = $request->header('X-Zenbase-Signature')[0] ?? '';
            $expected = 'sha256='.app(RealtimePublisherService::class)->signInternalPayload(
                'db-realtime-test-secret',
                $timestamp,
                $request->body(),
            );

            expect(hash_equals($expected, $signature))->toBeTrue();

            $decoded = json_decode($request->body(), true);

            if (($decoded['kind'] ?? null) === 'db') {
                $publishedEvents[] = $decoded;
            }

            return Http::response(['ok' => true, 'delivered' => 1], 200);
        },
    ]);

    $app = App::factory()->create([
        'settings' => [
            'realtime' => [
                'enabled' => true,
                'allow_db_events' => true,
                'allowed_collections' => ['tasks'],
            ],
        ],
    ]);

    $tenantManager = app(TenantManagerService::class);
    $engine = app(NoSqlDatabaseEngine::class);
    $tenantManager->connect($app);

    // Non-whitelisted collection should NOT emit an event
    $engine->create('private_audit', ['note' => 'ignored']);

    // Whitelisted collection emits created, updated, deleted, collection.deleted
    $created = $engine->create('tasks', [
        'title' => 'Ship Realtime',
        'attachment' => NoSqlDatabaseEngine::makeBlob('binary-secret-bytes', 'application/octet-stream', 'doc.bin'),
    ]);

    $engine->update('tasks', (string) $created['id'], ['title' => 'Shipped']);
    $engine->delete('tasks', (string) $created['id']);
    $engine->deleteCollection('tasks');

    expect($publishedEvents)->toHaveCount(4)
        ->and(array_column($publishedEvents, 'event'))->toBe([
            'record.created',
            'record.updated',
            'record.deleted',
            'collection.deleted',
        ])
        ->and($publishedEvents[0]['app_id'])->toBe($app->id)
        ->and($publishedEvents[0]['record']['attachment']['omitted'])->toBeTrue()
        ->and(array_key_exists('data', $publishedEvents[0]['record']['attachment']))->toBeFalse()
        ->and($publishedEvents[1]['record']['title'])->toBe('Shipped')
        ->and($publishedEvents[2]['record_id'])->toBe($created['id'])
        ->and($publishedEvents[3]['collection'])->toBe('tasks');

    $tenantManager->deleteDatabase($app);
});

test('CRUD API requests succeed gracefully even when the Realtime server is unreachable', function () {
    configureRealtimeForDbTests();

    Http::fake([
        'http://127.0.0.1:6002/internal/publish' => Http::response(['error' => 'down'], 503),
    ]);

    $app = App::factory()->create([
        'settings' => [
            'realtime' => [
                'enabled' => true,
                'allow_db_events' => true,
            ],
        ],
    ]);

    $this->postJson('/api/v1/collections/notes/records', [
        'body' => 'Still saved in SQLite',
    ], [
        'X-Zenbase-Api-Key' => $app->public_key,
    ])
        ->assertCreated()
        ->assertJsonPath('data.body', 'Still saved in SQLite');

    app(TenantManagerService::class)->deleteDatabase($app);
});
