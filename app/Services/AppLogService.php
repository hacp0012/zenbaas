<?php

namespace App\Services;

use App\Models\App;
use App\Models\AppLog;
use App\Models\PlatformSetting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class AppLogService
{
    public const MAX_LOGS_PER_APP = 1000;

    public const RETENTION_DAYS = 7;

    /**
     * Maximum rows per SQLite INSERT statement inside a batch transaction.
     */
    private const SQLITE_INSERT_CHUNK_SIZE = 150;

    public function __construct(
        public RedisWriteBufferService $writeBuffer,
    ) {}

    /**
     * Keys that must never be persisted inside log contexts.
     *
     * @var array<int, string>
     */
    private const SENSITIVE_KEYS = [
        'password',
        'password_confirmation',
        'password_hash',
        'new_password',
        'current_password',
        'token',
        'access_token',
        'refresh_token',
        'otp',
        'otp_code',
        'code',
        'secret',
        'secret_key',
        'api_key',
        'authorization',
        'env_variables',
    ];

    /**
     * Determine whether logging is enabled for a given module source (fast cached check).
     */
    public function isSourceEnabled(string $source): bool
    {
        $logging = PlatformSetting::loggingSettings();

        if (! $logging['log_level_info'] && ! $logging['log_level_warning'] && ! $logging['log_level_error']) {
            return false;
        }

        return match ($source) {
            AppLog::SOURCE_AUTH => $logging['log_auth_events'],
            AppLog::SOURCE_STORAGE => $logging['log_storage_events'],
            AppLog::SOURCE_FUNCTIONS => $logging['log_function_executions'],
            AppLog::SOURCE_MCP => $logging['log_mcp_requests'],
            default => $logging['log_api_requests'],
        };
    }

    /**
     * Determine whether a log entry for the given source and severity level should be persisted.
     */
    public function shouldRecord(string $source, string $level): bool
    {
        $logging = PlatformSetting::loggingSettings();

        $levelAllowed = match ($level) {
            AppLog::LEVEL_ERROR => $logging['log_level_error'],
            AppLog::LEVEL_WARNING => $logging['log_level_warning'],
            default => $logging['log_level_info'],
        };

        if (! $levelAllowed) {
            return false;
        }

        return match ($source) {
            AppLog::SOURCE_AUTH => $logging['log_auth_events'],
            AppLog::SOURCE_STORAGE => $logging['log_storage_events'],
            AppLog::SOURCE_FUNCTIONS => $logging['log_function_executions'],
            AppLog::SOURCE_MCP => $logging['log_mcp_requests'],
            default => $logging['log_api_requests'],
        };
    }

    /**
     * Persist a sanitized per-application log entry with bounded retention.
     *
     * @param  array<string, mixed>  $context
     */
    public function record(
        App|string $app,
        string $source,
        string $level,
        string $action,
        ?string $method = null,
        ?string $path = null,
        ?int $statusCode = null,
        ?int $durationMs = null,
        ?string $apiKeyRole = null,
        ?string $ipAddress = null,
        ?string $message = null,
        array $context = [],
        bool $forcePrune = false,
    ): ?AppLog {
        $appId = $app instanceof App ? $app->id : $app;
        $normalizedSource = in_array($source, AppLog::SOURCES, true) ? $source : AppLog::SOURCE_API;
        $normalizedLevel = in_array($level, AppLog::LEVELS, true) ? $level : AppLog::LEVEL_INFO;

        if (! $this->shouldRecord($normalizedSource, $normalizedLevel)) {
            return null;
        }

        try {
            $sanitizedContext = $this->sanitizeContext($context);
            $encodedContext = count($sanitizedContext) > 0
                ? json_encode($sanitizedContext, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
                : null;

            $preparedRow = [
                'app_id' => $appId,
                'source' => $normalizedSource,
                'level' => $normalizedLevel,
                'action' => Str::limit($this->redactSecrets($action), 160, ''),
                'method' => $method !== null ? Str::limit(strtoupper($method), 12, '') : null,
                'path' => $path !== null ? Str::limit($this->redactSecrets($path), 255, '') : null,
                'status_code' => $statusCode,
                'duration_ms' => $durationMs !== null ? max(0, $durationMs) : null,
                'api_key_role' => $apiKeyRole !== null ? Str::limit($apiKeyRole, 20, '') : null,
                'ip_address' => $ipAddress !== null ? Str::limit($ipAddress, 45, '') : null,
                'message' => $message !== null ? Str::limit($this->redactSecrets($message), 1000) : null,
                'context' => $encodedContext,
                'created_at' => now()->toDateTimeString(),
            ];

            if (! $forcePrune && $this->writeBuffer->pushAppLog($preparedRow)) {
                return null;
            }

            $entry = AppLog::query()->create([
                'app_id' => $preparedRow['app_id'],
                'source' => $preparedRow['source'],
                'level' => $preparedRow['level'],
                'action' => $preparedRow['action'],
                'method' => $preparedRow['method'],
                'path' => $preparedRow['path'],
                'status_code' => $preparedRow['status_code'],
                'duration_ms' => $preparedRow['duration_ms'],
                'api_key_role' => $preparedRow['api_key_role'],
                'ip_address' => $preparedRow['ip_address'],
                'message' => $preparedRow['message'],
                'context' => count($sanitizedContext) > 0 ? $sanitizedContext : null,
                'created_at' => $preparedRow['created_at'],
            ]);

            if ($forcePrune || random_int(1, 20) === 1) {
                $this->pruneForApp($appId);
            }

            app(DashboardRealtimeService::class)->notifyAppDashboard(
                app: $appId,
                topic: 'logs',
                event: "log.{$normalizedSource}",
                payload: [
                    'source' => $normalizedSource,
                    'level' => $normalizedLevel,
                ],
                throttleSeconds: 2,
            );

            return $entry;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Pop one batch of buffered AppLog entries from Redis and persist them in a single SQLite transaction.
     *
     * @return array{popped: int, inserted: int, pruned: int, apps_notified: int}
     */
    public function flushBufferedBatch(?int $batchSize = null): array
    {
        $rawItems = $this->writeBuffer->popRawAppLogsBatch($batchSize);

        if ($rawItems === []) {
            return [
                'popped' => 0,
                'inserted' => 0,
                'pruned' => 0,
                'apps_notified' => 0,
            ];
        }

        $decodedRows = [];
        $candidateAppIds = [];

        foreach ($rawItems as $raw) {
            $decoded = json_decode($raw, true);
            if (! is_array($decoded)) {
                continue;
            }

            $row = $this->normalizeBufferedRow($decoded);
            if ($row === null) {
                continue;
            }

            $decodedRows[] = $row;
            $candidateAppIds[$row['app_id']] = true;
        }

        if ($decodedRows === []) {
            return [
                'popped' => count($rawItems),
                'inserted' => 0,
                'pruned' => 0,
                'apps_notified' => 0,
            ];
        }

        try {
            /** @var array<int, string> $existingIds */
            $existingIds = App::query()
                ->whereIn('id', array_keys($candidateAppIds))
                ->pluck('id')
                ->all();

            $existingMap = array_fill_keys($existingIds, true);
            $validRows = [];
            /** @var array<string, array{source: string, level: string}> $latestPerApp */
            $latestPerApp = [];

            foreach ($decodedRows as $row) {
                if (! isset($existingMap[$row['app_id']])) {
                    continue;
                }

                $validRows[] = $row;
                $latestPerApp[$row['app_id']] = [
                    'source' => $row['source'],
                    'level' => $row['level'],
                ];
            }

            $prunedTotal = 0;

            if ($validRows !== []) {
                DB::transaction(function () use ($validRows, $latestPerApp, &$prunedTotal): void {
                    foreach (array_chunk($validRows, self::SQLITE_INSERT_CHUNK_SIZE) as $chunk) {
                        AppLog::query()->insert($chunk);
                    }

                    foreach (array_keys($latestPerApp) as $appId) {
                        $prunedTotal += $this->pruneForApp($appId);
                    }
                });
            }

            $notified = 0;
            $realtime = app(DashboardRealtimeService::class);
            foreach ($latestPerApp as $appId => $meta) {
                try {
                    $realtime->notifyAppDashboard(
                        app: $appId,
                        topic: 'logs',
                        event: "log.{$meta['source']}",
                        payload: [
                            'source' => $meta['source'],
                            'level' => $meta['level'],
                        ],
                        throttleSeconds: 2,
                    );
                    $notified++;
                } catch (Throwable) {
                    // Best-effort dashboard notification
                }
            }

            return [
                'popped' => count($rawItems),
                'inserted' => count($validRows),
                'pruned' => $prunedTotal,
                'apps_notified' => $notified,
            ];
        } catch (Throwable $exception) {
            $this->writeBuffer->requeueRawAppLogs($rawItems);

            throw $exception;
        }
    }

    /**
     * Validate and normalize a decoded buffered AppLog payload before bulk SQLite insertion.
     *
     * @param  array<mixed, mixed>  $decoded
     * @return array{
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
     * }|null
     */
    private function normalizeBufferedRow(array $decoded): ?array
    {
        $appId = isset($decoded['app_id']) && is_string($decoded['app_id']) ? trim($decoded['app_id']) : '';
        $action = isset($decoded['action']) && is_string($decoded['action']) ? $decoded['action'] : '';

        if ($appId === '' || $action === '') {
            return null;
        }

        $source = isset($decoded['source']) && is_string($decoded['source']) && in_array($decoded['source'], AppLog::SOURCES, true)
            ? $decoded['source']
            : AppLog::SOURCE_API;

        $level = isset($decoded['level']) && is_string($decoded['level']) && in_array($decoded['level'], AppLog::LEVELS, true)
            ? $decoded['level']
            : AppLog::LEVEL_INFO;

        $context = null;
        if (isset($decoded['context']) && is_string($decoded['context'])) {
            $context = $decoded['context'];
        } elseif (isset($decoded['context']) && is_array($decoded['context']) && count($decoded['context']) > 0) {
            $encoded = json_encode($decoded['context'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $context = is_string($encoded) ? $encoded : null;
        }

        return [
            'app_id' => $appId,
            'source' => $source,
            'level' => $level,
            'action' => Str::limit($action, 160, ''),
            'method' => isset($decoded['method']) && is_string($decoded['method']) ? Str::limit($decoded['method'], 12, '') : null,
            'path' => isset($decoded['path']) && is_string($decoded['path']) ? Str::limit($decoded['path'], 255, '') : null,
            'status_code' => isset($decoded['status_code']) && is_numeric($decoded['status_code']) ? (int) $decoded['status_code'] : null,
            'duration_ms' => isset($decoded['duration_ms']) && is_numeric($decoded['duration_ms']) ? max(0, (int) $decoded['duration_ms']) : null,
            'api_key_role' => isset($decoded['api_key_role']) && is_string($decoded['api_key_role']) ? Str::limit($decoded['api_key_role'], 20, '') : null,
            'ip_address' => isset($decoded['ip_address']) && is_string($decoded['ip_address']) ? Str::limit($decoded['ip_address'], 45, '') : null,
            'message' => isset($decoded['message']) && is_string($decoded['message']) ? Str::limit($decoded['message'], 1000) : null,
            'context' => $context,
            'created_at' => isset($decoded['created_at']) && is_string($decoded['created_at']) && $decoded['created_at'] !== ''
                ? $decoded['created_at']
                : now()->toDateTimeString(),
        ];
    }

    /**
     * Enforce time-based and count-based retention for a single application.
     */
    public function pruneForApp(App|string $app, int $maxEntries = self::MAX_LOGS_PER_APP, int $retentionDays = self::RETENTION_DAYS): int
    {
        $appId = $app instanceof App ? $app->id : $app;
        $deleted = 0;

        if ($retentionDays > 0) {
            $deleted += AppLog::query()
                ->where('app_id', $appId)
                ->where('created_at', '<', now()->subDays($retentionDays))
                ->delete();
        }

        if ($maxEntries > 0) {
            /** @var int|null $thresholdId */
            $thresholdId = AppLog::query()
                ->where('app_id', $appId)
                ->orderByDesc('id')
                ->offset($maxEntries)
                ->limit(1)
                ->value('id');

            if ($thresholdId !== null) {
                $deleted += AppLog::query()
                    ->where('app_id', $appId)
                    ->where('id', '<=', $thresholdId)
                    ->delete();
            }
        }

        return $deleted;
    }

    /**
     * Redact Zenbase secret keys, bearer tokens, and raw secret values from free-form text.
     */
    public function redactSecrets(string $value): string
    {
        $patterns = [
            '/zb_sec_[A-Za-z0-9_\-]+/' => 'zb_sec_[REDACTED]',
            '/zb_token_[A-Za-z0-9_\-]+/' => 'zb_token_[REDACTED]',
            '/Bearer\s+[A-Za-z0-9\-._~+\/]+=*/i' => 'Bearer [REDACTED]',
        ];

        $result = $value;
        foreach ($patterns as $pattern => $replacement) {
            $replaced = preg_replace($pattern, $replacement, $result);
            if (is_string($replaced)) {
                $result = $replaced;
            }
        }

        return $result;
    }

    /**
     * Recursively strip sensitive keys and redact secret strings from context arrays.
     *
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function sanitizeContext(array $context, int $depth = 0): array
    {
        if ($depth > 3) {
            return [];
        }

        $sanitized = [];
        foreach ($context as $key => $value) {
            $normalizedKey = strtolower((string) $key);

            if (in_array($normalizedKey, self::SENSITIVE_KEYS, true)) {
                continue;
            }

            if (is_array($value)) {
                /** @var array<string, mixed> $nested */
                $nested = $value;
                $sanitized[$key] = $this->sanitizeContext($nested, $depth + 1);

                continue;
            }

            if (is_string($value)) {
                $sanitized[$key] = Str::limit($this->redactSecrets($value), 300);

                continue;
            }

            if (is_int($value) || is_float($value) || is_bool($value) || $value === null) {
                $sanitized[$key] = $value;
            }
        }

        return $sanitized;
    }
}
