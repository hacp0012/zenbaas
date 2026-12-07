<?php

namespace App\Mcp\Tools\Functions;

use App\Mcp\Support\McpAppContext;
use App\Modules\Functions\Models\AppFunction;
use App\Modules\Functions\Services\FunctionRunnerService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use InvalidArgumentException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('upsert_function')]
#[Description('Create or update a serverless Web Function (JavaScript/Node.js or PHP) after validating its code against the Zenbase sandbox rules. Use JavaScript (runtime: "js") by default for all new Web Functions unless PHP is explicitly requested. Read zenbase://docs/function-js-stubs (JS) or zenbase://docs/function-stubs (PHP) first.')]
#[IsDestructive]
class UpsertFunctionTool extends Tool
{
    public function __construct(
        public McpAppContext $context,
        public FunctionRunnerService $runner,
    ) {}

    /**
     * Only expose this tool when Web Functions management is explicitly allowed.
     */
    public function shouldRegister(): bool
    {
        return $this->context->canManageFunctions();
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:64', 'regex:/^[a-zA-Z0-9_-]+$/'],
            'runtime' => ['nullable', 'string', 'in:php,js'],
            'code' => ['required', 'string'],
            'description' => ['nullable', 'string', 'max:255'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $app = $this->context->app();
        $name = (string) $validated['name'];
        $existing = $app->functions()->where('name', $name)->first();

        $runtime = isset($validated['runtime']) && is_string($validated['runtime'])
            ? $validated['runtime']
            : ($existing instanceof AppFunction ? ($existing->runtime ?: AppFunction::RUNTIME_PHP) : AppFunction::RUNTIME_PHP);

        $rawCode = trim((string) $validated['code']);
        $cleanCode = $runtime === AppFunction::RUNTIME_PHP
            ? (preg_replace('/^\s*<\?php\s*/i', '', $rawCode) ?? $rawCode)
            : $rawCode;

        try {
            $this->runner->validateCode($cleanCode, $runtime);
        } catch (InvalidArgumentException $e) {
            return Response::error("Validation sandbox échouée : {$e->getMessage()}");
        }

        if ($existing instanceof AppFunction) {
            $existing->update([
                'runtime' => $runtime,
                'code' => $cleanCode,
                'description' => array_key_exists('description', $validated)
                    ? $validated['description']
                    : $existing->description,
                'is_active' => array_key_exists('is_active', $validated) && $validated['is_active'] !== null
                    ? (bool) $validated['is_active']
                    : $existing->is_active,
            ]);

            $function = $existing->fresh() ?? $existing;
            $status = 'updated';
        } else {
            $maxFunctions = $app->user?->maxFunctionsPerApp();
            if ($maxFunctions !== null) {
                $currentCount = $app->functions()->count();
                if ($currentCount >= $maxFunctions) {
                    return Response::error(
                        "Limite de Web Functions atteinte pour cette application ({$currentCount} / {$maxFunctions}). Mettez à jour une fonction existante ou demandez une augmentation de quota.",
                    );
                }
            }

            /** @var AppFunction $function */
            $function = $app->functions()->create([
                'name' => $name,
                'runtime' => $runtime,
                'description' => $validated['description'] ?? null,
                'code' => $cleanCode,
                'env_variables' => [],
                'logs' => [],
                'is_active' => array_key_exists('is_active', $validated) && $validated['is_active'] !== null
                    ? (bool) $validated['is_active']
                    : true,
            ]);
            $status = 'created';
        }

        return Response::text(json_encode([
            'status' => $status,
            'function' => [
                'id' => $function->id,
                'name' => $function->name,
                'runtime' => $function->runtime ?: AppFunction::RUNTIME_PHP,
                'description' => $function->description,
                'is_active' => $function->is_active,
                'updated_at' => $function->updated_at?->toIso8601String(),
            ],
            'functions_quota' => $app->functionsQuotaSummary(),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    /**
     * Get the tool's input schema.
     *
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()
                ->description('Function name (alphanumeric, underscores, hyphens, max 64 chars).')
                ->required(),
            'runtime' => $schema->string()
                ->enum(['js', 'php'])
                ->description('Execution runtime: ALWAYS prefer "js" (default for new Web Functions — Node.js worker_threads, export default async function (event, context) { ... }) unless the user explicitly requests "php" (PHP 8.5 closure; legacy fallback if omitted on create).'),
            'code' => $schema->string()
                ->description('Function source code matching the selected runtime and Zenbase sandbox rules.')
                ->required(),
            'description' => $schema->string()
                ->description('Optional short description of what the function does.'),
            'is_active' => $schema->boolean()
                ->description('Whether the function can be invoked (default: true on create, preserved on update).'),
        ];
    }
}
