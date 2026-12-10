<?php

namespace App\Services;

use App\Models\App;
use Illuminate\Redis\Connections\Connection;
use Illuminate\Redis\Connections\PhpRedisConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Throwable;

class RedisWriteBufferService
{
    /**
     * Lua script to atomically append a JSON log entry and enforce a bounded list length in 1 RTT.
     */
    private const LUA_PUSH_BOUNDED = <<<'LUA'
local len = redis.call('RPUSH', KEYS[1], ARGV[1])
local maxLen = tonumber(ARGV[2])
if maxLen and maxLen > 0 and len > maxLen then
    redis.call('LTRIM', KEYS[1], -maxLen, -1)
end
return len
LUA;

    /**
     * Lua script to atomically pop up to ARGV[1] entries from the head of a Redis list.
     */
    private const LUA_POP_BATCH = <<<'LUA'
local count = tonumber(ARGV[1])
if not count or count <= 0 then
    return {}
end
local items = redis.call('LRANGE', KEYS[1], 0, count - 1)
if #items > 0 then
    redis.call('LTRIM', KEYS[1], count, -1)
end
return items
LUA;

    /**
     * Lua script to atomically read and clear all buffered API call counter deltas from a Redis hash.
     */
    private const LUA_DRAIN_HASH = <<<'LUA'
local data = redis.call('HGETALL', KEYS[1])
if #data > 0 then
    redis.call('DEL', KEYS[1])
end
return data
LUA;

    /**
     * Determine whether Redis write buffering is currently enabled.
     */
    public function isRedisEnabled(): bool
    {
        return config('zenbase.performance.buffer_driver', 'sync') === 'redis';
    }

    /**
     * Return the configured Redis list key for buffered AppLog entries.
     */
    public function appLogsBufferKey(): string
    {
        return (string) config('zenbase.performance.app_logs_buffer_key', 'zenbase:buffer:app_logs');
    }

    /**
     * Return the configured Redis hash key for buffered API call counters.
     */
    public function apiCallsBufferKey(): string
    {
        return (string) config('zenbase.performance.api_calls_buffer_key', 'zenbase:buffer:api_calls');
    }

    /**
     * Push a prepared AppLog row onto the bounded Redis write buffer.
     *
     * Returns true when buffered in Redis, or false when Redis buffering is disabled/unavailable.
     *
     * @param  array{
     *     app_id: string,
     *     source: string,
     *     level: string,
     *     action: string,
     *     method: string|null,
     *     path: string|null,
     *     status_code: int|null,
     *     duration_ms: int|null,
     *     api_key_role: string|null,
     *     ip_address: string|null,
     *     message: string|null,
     *     context: string|null,
     *     created_at: string
     * }  $row
     */
    public function pushAppLog(array $row): bool
    {
        if (! $this->isRedisEnabled()) {
            return false;
        }

        try {
            $encoded = json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $maxSize = max(1000, (int) config('zenbase.performance.app_logs_buffer_max_size', 50000));

            $this->evalLua(
                self::LUA_PUSH_BOUNDED,
                1,
                [$this->appLogsBufferKey(), $encoded, $maxSize],
            );

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Atomically pop a batch of raw JSON AppLog entries from the Redis buffer.
     *
     * @return array<int, string>
     */
    public function popRawAppLogsBatch(?int $batchSize = null): array
    {
        if (! $this->isRedisEnabled()) {
            return [];
        }

        $limit = max(1, $batchSize ?? (int) config('zenbase.performance.flush_batch_size', 500));

        try {
            $result = $this->evalLua(
                self::LUA_POP_BATCH,
                1,
                [$this->appLogsBufferKey(), $limit],
            );

            if (! is_array($result)) {
                return [];
            }

            $items = [];
            foreach ($result as $entry) {
                if (is_string($entry) && $entry !== '') {
                    $items[] = $entry;
                }
            }

            return $items;
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Requeue raw JSON AppLog entries back to the head of the Redis list if a DB flush fails.
     *
     * @param  array<int, string>  $rawItems
     */
    public function requeueRawAppLogs(array $rawItems): void
    {
        if ($rawItems === [] || ! $this->isRedisEnabled()) {
            return;
        }

        try {
            $connection = $this->redis();
            $key = $this->appLogsBufferKey();

            // Push in reverse order to preserve original FIFO ordering at the list head
            foreach (array_reverse($rawItems) as $item) {
                $connection->lpush($key, [$item]);
            }
        } catch (Throwable) {
            // Avoid crashing the flush worker if Redis itself became unreachable
        }
    }

    /**
     * Record an API call increment for an application using Redis when enabled, or direct SQLite fallback.
     *
     * Returns true when buffered in Redis, false when persisted directly to SQLite.
     */
    public function recordApiCall(App|string $app, int $delta = 1): bool
    {
        if ($delta <= 0) {
            return false;
        }

        $appId = $app instanceof App ? $app->id : $app;

        if ($this->isRedisEnabled()) {
            try {
                $this->redis()->hincrby($this->apiCallsBufferKey(), $appId, $delta);

                return true;
            } catch (Throwable) {
                // Fall back to direct SQLite increment if Redis is momentarily unreachable
            }
        }

        if ($app instanceof App && $app->exists) {
            $app->increment('api_calls_count', $delta);
        } else {
            App::query()->whereKey($appId)->increment('api_calls_count', $delta);
        }

        return false;
    }

    /**
     * Atomically drain all pending per-application API call count deltas from Redis.
     *
     * @return array<string, int>
     */
    public function drainApiCallCounts(): array
    {
        if (! $this->isRedisEnabled()) {
            return [];
        }

        try {
            $raw = $this->evalLua(
                self::LUA_DRAIN_HASH,
                1,
                [$this->apiCallsBufferKey()],
            );

            if (! is_array($raw) || $raw === []) {
                return [];
            }

            return $this->normalizeHashResult($raw);
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Flush all buffered API call count deltas into the central SQLite database in a single transaction.
     *
     * @return array{apps_updated: int, total_calls: int}
     */
    public function flushApiCallCounts(): array
    {
        $deltas = $this->drainApiCallCounts();

        if ($deltas === []) {
            return [
                'apps_updated' => 0,
                'total_calls' => 0,
            ];
        }

        try {
            $appsUpdated = 0;
            $totalCalls = 0;

            DB::transaction(function () use ($deltas, &$appsUpdated, &$totalCalls): void {
                foreach ($deltas as $appId => $increment) {
                    if ($increment <= 0) {
                        continue;
                    }

                    $affected = App::query()
                        ->whereKey($appId)
                        ->increment('api_calls_count', $increment);

                    if ($affected > 0) {
                        $appsUpdated++;
                        $totalCalls += $increment;
                    }
                }
            });

            return [
                'apps_updated' => $appsUpdated,
                'total_calls' => $totalCalls,
            ];
        } catch (Throwable $exception) {
            $this->requeueApiCallCounts($deltas);

            throw $exception;
        }
    }

    /**
     * Requeue drained API call count deltas back into Redis if the SQLite transaction fails.
     *
     * @param  array<string, int>  $deltas
     */
    public function requeueApiCallCounts(array $deltas): void
    {
        if ($deltas === [] || ! $this->isRedisEnabled()) {
            return;
        }

        try {
            $connection = $this->redis();
            $key = $this->apiCallsBufferKey();

            foreach ($deltas as $appId => $increment) {
                if ($increment > 0) {
                    $connection->hincrby($key, $appId, $increment);
                }
            }
        } catch (Throwable) {
            // Best-effort requeue
        }
    }

    /**
     * Return current buffer queue depths for diagnostics and CLI reporting.
     *
     * @return array{driver: string, app_logs_pending: int, api_calls_pending_apps: int}
     */
    public function stats(): array
    {
        $driver = (string) config('zenbase.performance.buffer_driver', 'sync');

        if (! $this->isRedisEnabled()) {
            return [
                'driver' => $driver,
                'app_logs_pending' => 0,
                'api_calls_pending_apps' => 0,
            ];
        }

        try {
            $connection = $this->redis();

            return [
                'driver' => $driver,
                'app_logs_pending' => (int) $connection->llen($this->appLogsBufferKey()),
                'api_calls_pending_apps' => (int) $connection->hlen($this->apiCallsBufferKey()),
            ];
        } catch (Throwable) {
            return [
                'driver' => $driver,
                'app_logs_pending' => 0,
                'api_calls_pending_apps' => 0,
            ];
        }
    }

    /**
     * Normalize an HGETALL response (either flat Redis list [k1, v1, ...] or associative map).
     *
     * @param  array<int|string, mixed>  $raw
     * @return array<string, int>
     */
    private function normalizeHashResult(array $raw): array
    {
        $counts = [];

        if (array_is_list($raw)) {
            $total = count($raw);
            for ($i = 0; $i + 1 < $total; $i += 2) {
                $field = (string) $raw[$i];
                $value = (int) $raw[$i + 1];
                if ($field !== '' && $value > 0) {
                    $counts[$field] = $value;
                }
            }

            return $counts;
        }

        foreach ($raw as $field => $value) {
            $key = (string) $field;
            $intVal = (int) $value;
            if ($key !== '' && $intVal > 0) {
                $counts[$key] = $intVal;
            }
        }

        return $counts;
    }

    /**
     * Evaluate a Lua script against the configured Redis connection (compatible with both phpredis and predis).
     *
     * @param  array<int, int|string>  $arguments
     */
    private function evalLua(string $script, int $numKeys, array $arguments): mixed
    {
        $connection = $this->redis();

        if ($connection instanceof PhpRedisConnection) {
            return $connection->eval($script, $numKeys, ...$arguments);
        }

        return $connection->command('eval', [$script, $numKeys, ...$arguments]);
    }

    /**
     * Resolve the configured Laravel Redis connection.
     */
    private function redis(): Connection
    {
        $connectionName = (string) config('zenbase.performance.buffer_redis_connection', 'default');

        return Redis::connection($connectionName);
    }
}
