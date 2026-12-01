<?php

namespace App\Modules\Functions\Services;

use App\Models\App;
use App\Models\AppLog;
use App\Modules\Auth\Models\TenantUser;
use App\Modules\Database\Engines\NoSqlDatabaseEngine;
use App\Modules\Functions\Contracts\FunctionRuntimeInterface;
use App\Modules\Functions\Models\AppFunction;
use App\Modules\Push\Services\PushService;
use App\Modules\Realtime\Services\RealtimePublisherService;
use App\Modules\Storage\Services\StorageManagerService;
use App\Services\AppLogService;
use App\Services\TenantManagerService;
use InvalidArgumentException;
use Throwable;

class FunctionRunnerService
{
    private PhpFunctionRuntime $phpRuntime;

    private JsFunctionRuntime $jsRuntime;

    public function __construct(
        public TenantManagerService $tenantManager,
        public NoSqlDatabaseEngine $databaseEngine,
        public StorageManagerService $storageManager,
        public AppLogService $appLogService,
        public ?RealtimePublisherService $realtimePublisher = null,
        public ?PushService $pushService = null,
        ?PhpFunctionRuntime $phpRuntime = null,
        ?JsFunctionRuntime $jsRuntime = null,
    ) {
        $this->phpRuntime = $phpRuntime ?? new PhpFunctionRuntime;
        $this->jsRuntime = $jsRuntime ?? new JsFunctionRuntime;
    }

    /**
     * Resolve the runtime driver for a given runtime identifier ('php' or 'js').
     *
     * @throws InvalidArgumentException
     */
    public function resolveRuntime(?string $runtime): FunctionRuntimeInterface
    {
        $normalized = strtolower(trim($runtime ?? AppFunction::RUNTIME_PHP));

        return match ($normalized) {
            '', AppFunction::RUNTIME_PHP => $this->phpRuntime,
            AppFunction::RUNTIME_JS => $this->jsRuntime,
            default => throw new InvalidArgumentException("Runtime de Web Function non supporté : [{$normalized}]."),
        };
    }

    /**
     * Determine whether the Node.js JavaScript Web Functions runner is configured.
     */
    public function isJsRuntimeConfigured(): bool
    {
        return $this->jsRuntime->isConfigured();
    }

    /**
     * Validate user-submitted function code against the sandbox rules for its runtime.
     *
     * @throws InvalidArgumentException
     */
    public function validateCode(string $code, string $runtime = AppFunction::RUNTIME_PHP): void
    {
        $this->resolveRuntime($runtime)->validateCode($code);
    }

    /**
     * Execute a serverless Web Function (PHP or JavaScript) inside the isolated tenant context and record execution logs.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $headers
     * @return array{status: int, data: mixed, error: string|null, duration_ms: float}
     */
    public function execute(
        App $app,
        AppFunction $function,
        array $payload = [],
        array $headers = [],
        ?TenantUser $tenantUser = null,
    ): array {
        if (! $function->is_active) {
            $errorMessage = "La fonction [{$function->name}] est désactivée.";
            $this->recordUnifiedLog($app, $function, 403, 0.0, null, $errorMessage);

            return [
                'status' => 403,
                'data' => null,
                'error' => $errorMessage,
                'duration_ms' => 0.0,
            ];
        }

        $startTime = microtime(true);

        try {
            $runtime = $this->resolveRuntime($function->runtime);
            $runtime->validateCode($function->code);
            $this->tenantManager->connect($app);

            $globalEnv = is_array($app->settings['env_variables'] ?? null)
                ? $app->settings['env_variables']
                : [];
            $functionEnv = is_array($function->env_variables) ? $function->env_variables : [];

            $context = new ZenbaseFunctionContext(
                $app,
                $this->databaseEngine,
                $this->storageManager,
                array_merge($globalEnv, $functionEnv),
                $tenantUser,
                $this->realtimePublisher,
                $this->pushService,
            );

            $event = [
                ...$payload,
                'payload' => $payload,
                'headers' => $headers,
            ];

            $result = $runtime->execute($app, $function, $event, $context);

            $status = $result['status'];
            $responseData = $result['data'];
            $stdout = $result['stdout'];
            $error = $result['error'];
            $durationMs = $result['duration_ms'];

            $outputText = null;
            if ($error === null) {
                $outputText = $stdout !== null && $stdout !== ''
                    ? $stdout
                    : (json_encode($responseData, JSON_UNESCAPED_UNICODE) ?: null);
            } elseif ($stdout !== null && $stdout !== '') {
                $outputText = $stdout;
            }

            $this->appendLog($function, [
                'timestamp' => now()->toIso8601String(),
                'status' => $status,
                'duration_ms' => $durationMs,
                'output' => $outputText,
                'error' => $error,
            ]);

            $this->recordUnifiedLog($app, $function, $status, $durationMs, $outputText, $error);

            return [
                'status' => $status,
                'data' => $responseData,
                'error' => $error,
                'duration_ms' => $durationMs,
            ];
        } catch (Throwable $e) {
            $durationMs = round((microtime(true) - $startTime) * 1000, 2);

            $this->appendLog($function, [
                'timestamp' => now()->toIso8601String(),
                'status' => 500,
                'duration_ms' => $durationMs,
                'output' => null,
                'error' => $e->getMessage(),
            ]);

            $this->recordUnifiedLog($app, $function, 500, $durationMs, null, $e->getMessage());

            return [
                'status' => 500,
                'data' => null,
                'error' => $e->getMessage(),
                'duration_ms' => $durationMs,
            ];
        }
    }

    /**
     * Append an execution log entry to the function's history (retaining the latest 50 logs).
     *
     * @param  array<string, mixed>  $entry
     */
    private function appendLog(AppFunction $function, array $entry): void
    {
        $status = is_int($entry['status'] ?? null) ? $entry['status'] : 200;
        $level = $status >= 500
            ? AppLog::LEVEL_ERROR
            : ($status >= 400 ? AppLog::LEVEL_WARNING : AppLog::LEVEL_INFO);

        if (! $this->appLogService->shouldRecord(AppLog::SOURCE_FUNCTIONS, $level)) {
            return;
        }

        $logs = is_array($function->logs) ? $function->logs : [];
        array_unshift($logs, $entry);
        $function->update([
            'logs' => array_slice($logs, 0, 50),
        ]);
    }

    /**
     * Record a unified per-application function log when invoked outside the API v1 gateway (Dashboard IDE or MCP).
     */
    private function recordUnifiedLog(
        App $app,
        AppFunction $function,
        int $status,
        float $durationMs,
        ?string $output,
        ?string $error,
    ): void {
        $request = request();

        // API v1 invocations are already recorded by RecordAppActivityLog middleware
        if ($request->is('api/v1/functions/*')) {
            return;
        }

        $trigger = $request->is('mcp') || $request->is('mcp/*') ? 'mcp' : 'dashboard';
        $level = $status >= 500
            ? AppLog::LEVEL_ERROR
            : ($status >= 400 ? AppLog::LEVEL_WARNING : AppLog::LEVEL_INFO);

        $context = [
            'function_id' => $function->id,
            'function_name' => $function->name,
            'runtime' => $function->runtime ?: AppFunction::RUNTIME_PHP,
            'trigger' => $trigger,
        ];

        if ($output !== null && $output !== '') {
            $context['output_preview'] = $output;
        }

        $this->appLogService->record(
            app: $app,
            source: AppLog::SOURCE_FUNCTIONS,
            level: $level,
            action: "function.invoke:{$function->name}",
            method: 'EXEC',
            path: "/functions/{$function->name}",
            statusCode: $status,
            durationMs: (int) round($durationMs),
            apiKeyRole: $trigger,
            ipAddress: $request->ip(),
            message: $error ?? "Exécution de la fonction [{$function->name}] terminée (HTTP {$status}).",
            context: $context,
        );
    }
}
