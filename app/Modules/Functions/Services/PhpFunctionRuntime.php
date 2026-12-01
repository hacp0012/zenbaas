<?php

namespace App\Modules\Functions\Services;

use App\Models\App;
use App\Modules\Functions\Contracts\FunctionRuntimeInterface;
use App\Modules\Functions\Models\AppFunction;
use Closure;
use InvalidArgumentException;
use Throwable;

class PhpFunctionRuntime implements FunctionRuntimeInterface
{
    /**
     * List of forbidden PHP functions and keywords in user-provided serverless functions.
     *
     * @var array<int, string>
     */
    private const FORBIDDEN_IDENTIFIERS = [
        'exec',
        'shell_exec',
        'system',
        'passthru',
        'proc_open',
        'popen',
        'pcntl_exec',
        'pcntl_fork',
        'eval',
        'assert',
        'create_function',
        'include',
        'include_once',
        'require',
        'require_once',
        'file_get_contents',
        'file_put_contents',
        'fopen',
        'fwrite',
        'unlink',
        'rmdir',
        'mkdir',
        'chmod',
        'chown',
        'symlink',
        'link',
        'fsockopen',
        'pfsockopen',
        'stream_socket_client',
        'stream_socket_server',
        'curl_exec',
        'curl_multi_exec',
        'dl',
        'phpinfo',
        'getenv',
        'putenv',
        'ini_set',
        'ini_alter',
        'apache_setenv',
        'posix_kill',
        'posix_mkfifo',
        'posix_setpgid',
        'posix_setsid',
        'posix_setuid',
    ];

    public function name(): string
    {
        return AppFunction::RUNTIME_PHP;
    }

    public function validateCode(string $code): void
    {
        $trimmed = trim($code);

        if ($trimmed === '') {
            throw new InvalidArgumentException('Le code de la fonction ne peut pas être vide.');
        }

        if (str_contains($trimmed, '`')) {
            throw new InvalidArgumentException('L\'opérateur backtick (`) est interdit dans les Web Functions.');
        }

        $source = str_starts_with($trimmed, '<?php') ? $trimmed : "<?php\n".$trimmed;
        $tokens = @token_get_all($source);

        $forbiddenLookup = array_flip(self::FORBIDDEN_IDENTIFIERS);

        foreach ($tokens as $token) {
            if (! is_array($token)) {
                continue;
            }

            [$id, $text] = $token;
            $lower = strtolower($text);

            if (in_array($id, [T_EVAL, T_INCLUDE, T_INCLUDE_ONCE, T_REQUIRE, T_REQUIRE_ONCE, T_EXIT], true)) {
                throw new InvalidArgumentException("Instruction PHP interdite dans le sandbox : [{$text}].");
            }

            if ($id === T_STRING && isset($forbiddenLookup[$lower])) {
                throw new InvalidArgumentException("Fonction PHP interdite dans le sandbox : [{$text}()].");
            }
        }

        if (! str_contains($trimmed, 'function')) {
            throw new InvalidArgumentException('Le script doit retourner une fonction anonyme : return function($event, $context) { ... };');
        }
    }

    public function execute(
        App $app,
        AppFunction $function,
        array $event,
        ZenbaseFunctionContext $context,
    ): array {
        $startTime = microtime(true);
        $previousTimeLimit = (int) ini_get('max_execution_time');

        try {
            $closure = $this->compileClosure($function->code);

            @set_time_limit(5);
            ob_start();
            $rawResult = $closure($event, $context);
            $stdout = ob_get_clean() ?: '';

            $durationMs = round((microtime(true) - $startTime) * 1000, 2);

            $status = 200;
            $responseData = $rawResult;

            if (is_array($rawResult) && isset($rawResult['status']) && is_numeric($rawResult['status']) && array_key_exists('data', $rawResult)) {
                $status = (int) $rawResult['status'];
                $responseData = $rawResult['data'];
            }

            return [
                'status' => $status,
                'data' => $responseData,
                'stdout' => $stdout !== '' ? $stdout : null,
                'error' => null,
                'duration_ms' => $durationMs,
            ];
        } catch (Throwable $e) {
            if (ob_get_level() > 0) {
                @ob_end_clean();
            }

            return [
                'status' => 500,
                'data' => null,
                'stdout' => null,
                'error' => $e->getMessage(),
                'duration_ms' => round((microtime(true) - $startTime) * 1000, 2),
            ];
        } finally {
            @set_time_limit($previousTimeLimit);
        }
    }

    /**
     * Compile the validated PHP closure string into an executable Closure.
     */
    private function compileClosure(string $code): Closure
    {
        $cleanCode = preg_replace('/^\s*<\?php\b/i', '', trim($code)) ?? trim($code);

        if (! str_starts_with(ltrim($cleanCode), 'return')) {
            $cleanCode = 'return '.$cleanCode;
        }

        if (! str_ends_with(rtrim($cleanCode), ';')) {
            $cleanCode .= ';';
        }

        $loader = static function () use ($cleanCode): mixed {
            return eval($cleanCode);
        };

        $closure = $loader();

        if (! $closure instanceof Closure) {
            throw new InvalidArgumentException('Le code doit retourner une Closure valide : return function($event, $context) { ... };');
        }

        return $closure;
    }
}
