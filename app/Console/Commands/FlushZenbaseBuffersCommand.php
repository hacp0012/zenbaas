<?php

namespace App\Console\Commands;

use App\Services\AppLogService;
use App\Services\RedisWriteBufferService;
use Illuminate\Console\Command;
use Throwable;

class FlushZenbaseBuffersCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'zenbase:flush-buffers
                            {--batch= : Number of buffered AppLog entries to flush per batch (defaults to config)}
                            {--max-batches=20 : Maximum number of AppLog batches to process per cycle}
                            {--daemon : Run continuously in a loop (recommended under systemd or Supervisor)}
                            {--sleep=2 : Seconds to sleep between idle cycles when running with --daemon}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Flush asynchronous Redis buffers (AppLogs and API call counters) into the central SQLite database in batched transactions.';

    private bool $shouldStop = false;

    /**
     * Execute the console command.
     */
    public function handle(AppLogService $appLogService, RedisWriteBufferService $writeBuffer): int
    {
        if (! $writeBuffer->isRedisEnabled()) {
            $this->line('Zenbase Redis write buffers are disabled (ZENBASE_BUFFER_DRIVER=sync). Nothing to flush.');

            return self::SUCCESS;
        }

        $rawBatch = $this->option('batch');
        $batchSize = is_numeric($rawBatch) && (int) $rawBatch > 0
            ? (int) $rawBatch
            : (int) config('zenbase.performance.flush_batch_size', 500);
        $maxBatches = max(1, (int) $this->option('max-batches'));
        $daemon = (bool) $this->option('daemon');
        $sleepSeconds = max(1, min(60, (int) $this->option('sleep')));

        if ($daemon) {
            $this->registerSignalHandlers();
            $this->info("Zenbase buffer flusher started in daemon mode (batch={$batchSize}, sleep={$sleepSeconds}s).");
        }

        do {
            try {
                $cycle = $this->runFlushCycle($appLogService, $writeBuffer, $batchSize, $maxBatches);

                if ($cycle['logs_inserted'] > 0 || $cycle['calls_applied'] > 0) {
                    $this->info(sprintf(
                        'Flushed %d app log(s) (pruned %d) and %d API call(s) across %d app(s).',
                        $cycle['logs_inserted'],
                        $cycle['logs_pruned'],
                        $cycle['calls_applied'],
                        $cycle['apps_updated'],
                    ));
                } elseif (! $daemon) {
                    $this->line('Buffers are already empty.');
                }
            } catch (Throwable $exception) {
                $this->error('Buffer flush cycle failed: '.$exception->getMessage());

                if (! $daemon) {
                    return self::FAILURE;
                }
            }

            if ($daemon && ! $this->shouldStop) {
                $this->sleepInterruptibly($sleepSeconds);
            }
        } while ($daemon && ! $this->shouldStop);

        return self::SUCCESS;
    }

    /**
     * Execute a single flush cycle for both AppLogs and API call counters.
     *
     * @return array{logs_inserted: int, logs_pruned: int, calls_applied: int, apps_updated: int}
     */
    private function runFlushCycle(
        AppLogService $appLogService,
        RedisWriteBufferService $writeBuffer,
        int $batchSize,
        int $maxBatches,
    ): array {
        $logsInserted = 0;
        $logsPruned = 0;

        for ($i = 0; $i < $maxBatches; $i++) {
            $result = $appLogService->flushBufferedBatch($batchSize);
            $logsInserted += $result['inserted'];
            $logsPruned += $result['pruned'];

            if ($result['popped'] < $batchSize) {
                break;
            }
        }

        $callsResult = $writeBuffer->flushApiCallCounts();

        return [
            'logs_inserted' => $logsInserted,
            'logs_pruned' => $logsPruned,
            'calls_applied' => $callsResult['total_calls'],
            'apps_updated' => $callsResult['apps_updated'],
        ];
    }

    /**
     * Register POSIX signal handlers for graceful daemon shutdown when pcntl is available.
     */
    private function registerSignalHandlers(): void
    {
        if (! function_exists('pcntl_async_signals') || ! function_exists('pcntl_signal')) {
            return;
        }

        pcntl_async_signals(true);

        $handler = function (): void {
            $this->shouldStop = true;
        };

        if (defined('SIGTERM')) {
            pcntl_signal(SIGTERM, $handler);
        }

        if (defined('SIGINT')) {
            pcntl_signal(SIGINT, $handler);
        }
    }

    /**
     * Sleep in short slices so daemon shutdown signals are handled promptly.
     */
    private function sleepInterruptibly(int $seconds): void
    {
        for ($i = 0; $i < $seconds; $i++) {
            if ($this->shouldStop) {
                break;
            }

            sleep(1);
        }
    }
}
