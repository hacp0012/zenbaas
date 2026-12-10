<?php

use App\Models\App;
use App\Models\AppLog;
use App\Models\User;
use App\Services\AppLogService;
use App\Services\RedisWriteBufferService;
use App\Services\TenantManagerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Redis\Connections\Connection as RedisConnection;
use Illuminate\Support\Facades\Redis;

uses(RefreshDatabase::class);

/**
 * Create an in-memory Mockery double of a Laravel Redis Connection supporting our Lua scripts & commands.
 *
 * @return array{
 *     connection: RedisConnection,
 *     lists: ArrayObject<string, array<int, string>>,
 *     hashes: ArrayObject<string, array<string, int>>
 * }
 */
function makeFakeRedisConnection(): array
{
    $lists = new ArrayObject;
    $hashes = new ArrayObject;

    $connection = Mockery::mock(RedisConnection::class);

    $connection->shouldReceive('command')
        ->with('eval', Mockery::type('array'))
        ->andReturnUsing(function (string $method, array $params) use ($lists, $hashes): mixed {
            $script = (string) ($params[0] ?? '');
            $key = (string) ($params[2] ?? '');

            if (str_contains($script, "redis.call('RPUSH'")) {
                $payload = (string) ($params[3] ?? '');
                $maxLen = (int) ($params[4] ?? 0);
                $items = $lists->offsetExists($key) ? $lists[$key] : [];
                $items[] = $payload;
                if ($maxLen > 0 && count($items) > $maxLen) {
                    $items = array_slice($items, -$maxLen);
                }
                $lists[$key] = $items;

                return count($items);
            }

            if (str_contains($script, "redis.call('LRANGE'")) {
                $count = (int) ($params[3] ?? 0);
                $items = $lists->offsetExists($key) ? $lists[$key] : [];
                if ($count <= 0 || $items === []) {
                    return [];
                }

                $popped = array_slice($items, 0, $count);
                $lists[$key] = array_slice($items, $count);

                return $popped;
            }

            if (str_contains($script, "redis.call('HGETALL'")) {
                $map = $hashes->offsetExists($key) ? $hashes[$key] : [];
                $hashes[$key] = [];

                $flat = [];
                foreach ($map as $field => $value) {
                    $flat[] = (string) $field;
                    $flat[] = (string) $value;
                }

                return $flat;
            }

            return [];
        });

    $connection->shouldReceive('hincrby')
        ->andReturnUsing(function (string $key, string $field, int $delta) use ($hashes): int {
            $map = $hashes->offsetExists($key) ? $hashes[$key] : [];
            $map[$field] = ($map[$field] ?? 0) + $delta;
            $hashes[$key] = $map;

            return $map[$field];
        });

    $connection->shouldReceive('lpush')
        ->andReturnUsing(function (string $key, array $values) use ($lists): int {
            $items = $lists->offsetExists($key) ? $lists[$key] : [];
            foreach ($values as $value) {
                array_unshift($items, (string) $value);
            }
            $lists[$key] = $items;

            return count($items);
        });

    $connection->shouldReceive('llen')
        ->andReturnUsing(fn (string $key): int => $lists->offsetExists($key) ? count($lists[$key]) : 0);

    $connection->shouldReceive('hlen')
        ->andReturnUsing(fn (string $key): int => $hashes->offsetExists($key) ? count($hashes[$key]) : 0);

    return [
        'connection' => $connection,
        'lists' => $lists,
        'hashes' => $hashes,
    ];
}

test('redis buffer mode defers app logs and api_calls_count writes until zenbase:flush-buffers runs', function () {
    $fake = makeFakeRedisConnection();
    Redis::shouldReceive('connection')->with('default')->andReturn($fake['connection']);

    config()->set('zenbase.performance.buffer_driver', 'redis');
    config()->set('zenbase.performance.buffer_redis_connection', 'default');

    $owner = User::factory()->create();
    $app = App::factory()->create([
        'user_id' => $owner->id,
        'api_calls_count' => 0,
    ]);

    // Trigger 2 API requests — central SQLite must NOT be written for logs or api_calls_count yet
    $this->withHeader('X-Zenbase-Api-Key', $app->secret_key)
        ->postJson('/api/v1/collections', ['name' => 'buffered_items'])
        ->assertCreated();

    $this->withHeader('X-Zenbase-Api-Key', $app->public_key)
        ->getJson('/api/v1/collections')
        ->assertOk();

    expect(AppLog::query()->where('app_id', $app->id)->count())->toBe(0)
        ->and($app->fresh()->api_calls_count)->toBe(0);

    $stats = app(RedisWriteBufferService::class)->stats();
    expect($stats['driver'])->toBe('redis')
        ->and($stats['app_logs_pending'])->toBe(2)
        ->and($stats['api_calls_pending_apps'])->toBe(1);

    // Flush buffers into central SQLite in batched transactions
    $this->artisan('zenbase:flush-buffers')
        ->expectsOutputToContain('Flushed 2 app log(s)')
        ->assertSuccessful();

    expect(AppLog::query()->where('app_id', $app->id)->count())->toBe(2)
        ->and($app->fresh()->api_calls_count)->toBe(2);

    $statsAfter = app(RedisWriteBufferService::class)->stats();
    expect($statsAfter['app_logs_pending'])->toBe(0)
        ->and($statsAfter['api_calls_pending_apps'])->toBe(0);

    app(TenantManagerService::class)->deleteDatabase($app);
});

test('batch flush safely ignores buffered logs for deleted apps without failing valid entries', function () {
    $fake = makeFakeRedisConnection();
    Redis::shouldReceive('connection')->with('default')->andReturn($fake['connection']);

    config()->set('zenbase.performance.buffer_driver', 'redis');

    $app = App::factory()->create();
    $logService = app(AppLogService::class);

    $logService->record(
        app: '00000000-0000-0000-0000-000000000000',
        source: AppLog::SOURCE_API,
        level: AppLog::LEVEL_INFO,
        action: 'GET orphan',
        statusCode: 200,
    );

    $logService->record(
        app: $app,
        source: AppLog::SOURCE_API,
        level: AppLog::LEVEL_INFO,
        action: 'GET valid',
        statusCode: 200,
        context: ['password' => 'SecretShouldBeStripped', 'collection' => 'posts'],
    );

    $result = $logService->flushBufferedBatch(50);

    expect($result['popped'])->toBe(2)
        ->and($result['inserted'])->toBe(1);

    $persisted = AppLog::query()->where('app_id', $app->id)->first();
    expect($persisted)->not->toBeNull()
        ->and($persisted->action)->toBe('GET valid')
        ->and($persisted->context)->toBe(['collection' => 'posts']);
});

test('api requests gracefully fall back to direct sqlite writes when redis throws an exception', function () {
    $brokenRedis = Mockery::mock(RedisConnection::class);
    $brokenRedis->shouldReceive('command')->andThrow(new RuntimeException('Redis connection refused'));
    $brokenRedis->shouldReceive('hincrby')->andThrow(new RuntimeException('Redis connection refused'));

    Redis::shouldReceive('connection')->with('default')->andReturn($brokenRedis);

    config()->set('zenbase.performance.buffer_driver', 'redis');

    $app = App::factory()->create(['api_calls_count' => 0]);

    $this->withHeader('X-Zenbase-Api-Key', $app->public_key)
        ->getJson('/api/v1/collections')
        ->assertOk();

    // Direct SQLite fallback preserved both the API call counter and the activity log
    expect($app->fresh()->api_calls_count)->toBe(1)
        ->and(AppLog::query()->where('app_id', $app->id)->count())->toBe(1);

    app(TenantManagerService::class)->deleteDatabase($app);
});

test('zenbase:flush-buffers exits cleanly when sync buffer driver is active', function () {
    config()->set('zenbase.performance.buffer_driver', 'sync');

    $this->artisan('zenbase:flush-buffers')
        ->expectsOutputToContain('ZENBASE_BUFFER_DRIVER=sync')
        ->assertSuccessful();
});
