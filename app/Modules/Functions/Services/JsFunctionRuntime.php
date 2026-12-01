<?php

namespace App\Modules\Functions\Services;

use App\Models\App;
use App\Modules\Functions\Contracts\FunctionRuntimeInterface;
use App\Modules\Functions\Models\AppFunction;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Throwable;

class JsFunctionRuntime implements FunctionRuntimeInterface
{
    public const MAX_CODE_BYTES = 131_072;

    /**
     * Forbidden JS patterns mirroring the Node.js static validator.
     *
     * @var array<int, array{pattern: string, label: string}>
     */
    private const FORBIDDEN_PATTERNS = [
        ['pattern' => '/\bimport\s+[\s\S]*?\bfrom\b|\bimport\s+[\'"`]|\bimport\s*\(/', 'label' => 'import'],
        ['pattern' => '/\brequire\s*\(/', 'label' => 'require()'],
        ['pattern' => '/\bprocess\b/', 'label' => 'process'],
        ['pattern' => '/\bchild_process\b/', 'label' => 'child_process'],
        ['pattern' => '/\bworker_threads\b/', 'label' => 'worker_threads'],
        ['pattern' => '/\bglobalThis\b/', 'label' => 'globalThis'],
        ['pattern' => '/\bglobal\b/', 'label' => 'global'],
        ['pattern' => '/\b__dirname\b/', 'label' => '__dirname'],
        ['pattern' => '/\b__filename\b/', 'label' => '__filename'],
        ['pattern' => '/\beval\s*\(/', 'label' => 'eval()'],
        ['pattern' => '/\bnew\s+Function\s*\(|\bFunction\s*\(/', 'label' => 'Function()'],
        ['pattern' => '/\.constructor\s*\.\s*constructor\b/', 'label' => 'constructor escape'],
        ['pattern' => '/\bReflect\s*\.\s*construct\b/', 'label' => 'Reflect.construct()'],
        ['pattern' => '/\bWebAssembly\b/', 'label' => 'WebAssembly'],
    ];

    public function __construct(
        private ?FunctionContextRpcDispatcher $rpcDispatcher = null,
    ) {
        $this->rpcDispatcher ??= new FunctionContextRpcDispatcher;
    }

    public function name(): string
    {
        return AppFunction::RUNTIME_JS;
    }

    /**
     * Determine whether the Node.js JS Web Functions runner is enabled and configured.
     */
    public function isConfigured(): bool
    {
        $enabled = (bool) config('zenbase.functions.js_enabled', true);
        $url = trim((string) config('zenbase.functions.js_runner_url', ''));
        $secret = trim((string) config('zenbase.functions.js_runner_secret', ''));

        return $enabled && $url !== '' && $secret !== '';
    }

    public function validateCode(string $code): void
    {
        if (trim($code) === '') {
            throw new InvalidArgumentException('Le code de la fonction JavaScript ne peut pas être vide.');
        }

        if (strlen($code) > self::MAX_CODE_BYTES) {
            throw new InvalidArgumentException('Le code JavaScript dépasse la taille maximale autorisée (128 Ko).');
        }

        $sanitized = $this->stripCommentsAndStrings($code);

        foreach (self::FORBIDDEN_PATTERNS as $rule) {
            if (preg_match($rule['pattern'], $sanitized) === 1) {
                throw new InvalidArgumentException(
                    "Instruction JavaScript interdite par la politique de sécurité Zenbase : {$rule['label']}.",
                );
            }
        }

        if (preg_match('/\[\s*[\'"`]constructor[\'"`]\s*\]/', $code) === 1) {
            throw new InvalidArgumentException(
                'Instruction JavaScript interdite par la politique de sécurité Zenbase : constructor escape.',
            );
        }

        $exportCount = preg_match_all('/\bexport\s+default\b/', $sanitized);
        if ($exportCount === 0) {
            throw new InvalidArgumentException(
                'La fonction JavaScript doit exporter un gestionnaire par défaut : `export default async function (event, context) { ... }`.',
            );
        }

        if ($exportCount > 1) {
            throw new InvalidArgumentException(
                "La fonction JavaScript ne doit contenir qu'un seul `export default`.",
            );
        }

        $withoutDefault = preg_replace('/\bexport\s+default\b/', '', $sanitized, 1) ?? $sanitized;
        if (preg_match('/\bexport\b/', $withoutDefault) === 1) {
            throw new InvalidArgumentException(
                'Seul `export default` est autorisé dans une Web Function JavaScript.',
            );
        }
    }

    public function execute(
        App $app,
        AppFunction $function,
        array $event,
        ZenbaseFunctionContext $context,
    ): array {
        $startTime = microtime(true);

        if (! (bool) config('zenbase.functions.js_enabled', true)) {
            return [
                'status' => 503,
                'data' => null,
                'stdout' => null,
                'error' => 'Le runtime JavaScript (Node.js) est désactivé sur cette instance Zenbase.',
                'duration_ms' => 0.0,
            ];
        }

        $runnerUrl = rtrim((string) config('zenbase.functions.js_runner_url', ''), '/');
        $secret = trim((string) config('zenbase.functions.js_runner_secret', ''));

        if ($runnerUrl === '' || $secret === '') {
            return [
                'status' => 503,
                'data' => null,
                'stdout' => null,
                'error' => 'Le serveur Node.js (ZENBASE_REALTIME_INTERNAL_URL / ZENBASE_REALTIME_SECRET) n\'est pas configuré pour exécuter les Web Functions JavaScript.',
                'duration_ms' => 0.0,
            ];
        }

        $timeoutMs = max(250, min(30_000, (int) config('zenbase.functions.js_timeout_ms', 5000)));
        $maxRpcRounds = max(1, min(100, (int) config('zenbase.functions.js_max_rpc_rounds', 25)));
        $httpTimeoutSeconds = max(3, (int) ceil($timeoutMs / 1000) + 2);

        $dispatcher = $this->rpcDispatcher ?? new FunctionContextRpcDispatcher;

        try {
            $step = $this->postSigned(
                url: "{$runnerUrl}/internal/functions/start",
                secret: $secret,
                payload: [
                    'code' => $function->code,
                    'event' => $event,
                    'env' => $context->env,
                    'auth' => $context->auth->user(),
                    'timeout_ms' => $timeoutMs,
                ],
                timeoutSeconds: $httpTimeoutSeconds,
            );

            $rounds = 0;

            while (($step['state'] ?? null) === 'rpc_batch') {
                $rounds++;
                if ($rounds > $maxRpcRounds) {
                    return [
                        'status' => 500,
                        'data' => null,
                        'stdout' => null,
                        'error' => "Limite de cycles RPC dépassée ({$maxRpcRounds}) lors de l'exécution de la fonction JavaScript.",
                        'duration_ms' => round((microtime(true) - $startTime) * 1000, 2),
                    ];
                }

                $sessionId = is_string($step['session_id'] ?? null) ? $step['session_id'] : '';
                /** @var array<int, array<string, mixed>> $calls */
                $calls = is_array($step['calls'] ?? null) ? $step['calls'] : [];

                $results = $dispatcher->dispatchBatch($context, $calls);

                $step = $this->postSigned(
                    url: "{$runnerUrl}/internal/functions/resume",
                    secret: $secret,
                    payload: [
                        'session_id' => $sessionId,
                        'results' => $results,
                    ],
                    timeoutSeconds: $httpTimeoutSeconds,
                );
            }

            $durationMs = isset($step['duration_ms']) && is_numeric($step['duration_ms'])
                ? round((float) $step['duration_ms'], 2)
                : round((microtime(true) - $startTime) * 1000, 2);

            if (($step['state'] ?? null) !== 'completed') {
                $errorMsg = is_string($step['error'] ?? null)
                    ? $step['error']
                    : 'Réponse invalide reçue du runtime Node.js.';
                $httpStatus = is_int($step['status'] ?? null) && $step['status'] >= 400
                    ? $step['status']
                    : 502;

                return [
                    'status' => $httpStatus,
                    'data' => null,
                    'stdout' => null,
                    'error' => $errorMsg,
                    'duration_ms' => $durationMs,
                ];
            }

            $status = isset($step['status']) && is_numeric($step['status'])
                ? (int) $step['status']
                : 200;

            return [
                'status' => $status,
                'data' => $step['data'] ?? null,
                'stdout' => is_string($step['stdout'] ?? null) && $step['stdout'] !== '' ? $step['stdout'] : null,
                'error' => is_string($step['error'] ?? null) && $step['error'] !== '' ? $step['error'] : null,
                'duration_ms' => $durationMs,
            ];
        } catch (Throwable $e) {
            return [
                'status' => 502,
                'data' => null,
                'stdout' => null,
                'error' => "Erreur de communication avec le runtime Node.js : {$e->getMessage()}",
                'duration_ms' => round((microtime(true) - $startTime) * 1000, 2),
            ];
        }
    }

    /**
     * Send an HMAC-SHA256 signed JSON POST request to the Node.js runner.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function postSigned(string $url, string $secret, array $payload, int $timeoutSeconds): array
    {
        $rawBody = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $timestamp = (string) time();
        $signature = hash_hmac('sha256', "{$timestamp}.{$rawBody}", $secret);

        $response = Http::timeout($timeoutSeconds)
            ->connectTimeout(min(3, $timeoutSeconds))
            ->withHeaders([
                'X-Zenbase-Timestamp' => $timestamp,
                'X-Zenbase-Signature' => "sha256={$signature}",
                'Accept' => 'application/json',
            ])
            ->withBody($rawBody, 'application/json')
            ->post($url);

        $decoded = $response->json();

        if (! $response->successful()) {
            $errorMsg = is_array($decoded) && is_string($decoded['error'] ?? null)
                ? $decoded['error']
                : "Le runtime Node.js a retourné HTTP {$response->status()}.";

            return [
                'state' => 'error',
                'status' => $response->status(),
                'error' => $errorMsg,
            ];
        }

        if (! is_array($decoded)) {
            return [
                'state' => 'error',
                'status' => 502,
                'error' => 'Le runtime Node.js a retourné une réponse non-JSON.',
            ];
        }

        return $decoded;
    }

    /**
     * Strip JS comments and string literal bodies while preserving template literal expressions.
     */
    private function stripCommentsAndStrings(string $code): string
    {
        $len = strlen($code);
        $out = '';

        $i = 0;
        $inSingle = false;
        $inDouble = false;
        $inTemplate = false;
        $inLineComment = false;
        $inBlockComment = false;
        $templateExprDepth = 0;

        while ($i < $len) {
            $ch = $code[$i];
            $next = $i + 1 < $len ? $code[$i + 1] : '';

            if ($inLineComment) {
                if ($ch === "\n") {
                    $inLineComment = false;
                    $out .= "\n";
                } else {
                    $out .= ' ';
                }
                $i++;

                continue;
            }

            if ($inBlockComment) {
                if ($ch === '*' && $next === '/') {
                    $out .= '  ';
                    $inBlockComment = false;
                    $i += 2;

                    continue;
                }
                $out .= $ch === "\n" ? "\n" : ' ';
                $i++;

                continue;
            }

            if ($inSingle) {
                if ($ch === '\\' && $i + 1 < $len) {
                    $out .= '  ';
                    $i += 2;

                    continue;
                }
                if ($ch === "'") {
                    $inSingle = false;
                    $out .= "'";
                } else {
                    $out .= $ch === "\n" ? "\n" : ' ';
                }
                $i++;

                continue;
            }

            if ($inDouble) {
                if ($ch === '\\' && $i + 1 < $len) {
                    $out .= '  ';
                    $i += 2;

                    continue;
                }
                if ($ch === '"') {
                    $inDouble = false;
                    $out .= '"';
                } else {
                    $out .= $ch === "\n" ? "\n" : ' ';
                }
                $i++;

                continue;
            }

            if ($inTemplate && $templateExprDepth === 0) {
                if ($ch === '\\' && $i + 1 < $len) {
                    $out .= '  ';
                    $i += 2;

                    continue;
                }
                if ($ch === '$' && $next === '{') {
                    $templateExprDepth = 1;
                    $out .= '${';
                    $i += 2;

                    continue;
                }
                if ($ch === '`') {
                    $inTemplate = false;
                    $out .= '`';
                } else {
                    $out .= $ch === "\n" ? "\n" : ' ';
                }
                $i++;

                continue;
            }

            if ($ch === '/' && $next === '/') {
                $out .= '  ';
                $inLineComment = true;
                $i += 2;

                continue;
            }

            if ($ch === '/' && $next === '*') {
                $out .= '  ';
                $inBlockComment = true;
                $i += 2;

                continue;
            }

            if ($ch === "'") {
                $inSingle = true;
                $out .= $ch;
                $i++;

                continue;
            }

            if ($ch === '"') {
                $inDouble = true;
                $out .= $ch;
                $i++;

                continue;
            }

            if ($ch === '`') {
                $inTemplate = true;
                $out .= $ch;
                $i++;

                continue;
            }

            if ($inTemplate) {
                if ($ch === '{') {
                    $templateExprDepth++;
                } elseif ($ch === '}') {
                    $templateExprDepth--;
                }
            }

            $out .= $ch;
            $i++;
        }

        return $out;
    }
}
