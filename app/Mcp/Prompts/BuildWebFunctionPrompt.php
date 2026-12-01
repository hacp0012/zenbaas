<?php

namespace App\Mcp\Prompts;

use App\Mcp\Support\McpAppContext;
use App\Modules\Database\Engines\NoSqlDatabaseEngine;
use App\Services\TenantManagerService;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Prompt;
use Laravel\Mcp\Server\Prompts\Argument;

#[Name('build-web-function')]
#[Description('Guide an AI agent to design and write a sandbox-compliant Zenbase Serverless Web Function (JavaScript Node.js or PHP 8.5) using the application\'s collections and official IDE stubs.')]
class BuildWebFunctionPrompt extends Prompt
{
    public function __construct(
        public McpAppContext $context,
        public TenantManagerService $tenantManager,
        public NoSqlDatabaseEngine $databaseEngine,
    ) {}

    /**
     * Handle the prompt request.
     */
    public function handle(Request $request): Response
    {
        $app = $this->context->app();
        $this->tenantManager->connect($app);

        $functionName = (string) $request->get('function_name', 'my-function');
        $goal = (string) $request->get('goal', 'Décrire l\'objectif métier de la Web Function.');
        $runtime = strtolower(trim((string) $request->get('runtime', 'js')));
        if (! in_array($runtime, ['js', 'php'], true)) {
            $runtime = 'js';
        }

        $collectionNames = array_column($this->databaseEngine->listCollections(), 'name');
        $collectionsList = $collectionNames !== [] ? implode(', ', $collectionNames) : '(aucune collection existante)';
        $globalEnvKeys = is_array($app->settings['env_variables'] ?? null)
            ? array_map('strval', array_keys($app->settings['env_variables']))
            : [];
        $envList = $globalEnvKeys !== [] ? implode(', ', $globalEnvKeys) : '(aucune variable globale)';

        if ($runtime === 'js') {
            return Response::text(<<<MARKDOWN
Écris une **Web Function JavaScript (Node.js worker_threads) Serverless Zenbase** nommée `{$functionName}` pour l'application **{$app->name}**.

### Objectif
{$goal}

### Contexte de l'application
- **Runtime** : `js` (Node.js `worker_threads` — recommandé)
- **Collections disponibles** : {$collectionsList}
- **Variables d'environnement globales (noms)** : {$envList}

### Règles strictes du Sandbox JavaScript Zenbase
1. Lis d'abord les ressources `zenbase://docs/function-js-stubs` et `zenbase://docs/web-functions` pour l'API exacte de `context` (`await context.database.collection(...)`, `await context.storage`, `context.auth` — session sync `check/user/id/email` + reset mot de passe async `forgotPassword/generatePasswordReset/verifyPasswordReset/resetPassword`, `context.env.CLE`, `await context.mail`, `await context.http`, `await context.realtime`, `await context.push`).
2. Exporte un gestionnaire par défaut unique : `export default async function (event, context) { ... }` (ou fonction fléchée `export default async (event, context) => { ... }`). Aucun autre `export` ni `import`.
3. N'utilise jamais d'API interdites (`require`, `import`, `process`, `child_process`, `worker_threads`, `globalThis`, `global`, `eval`, `Function`, `constructor.constructor`, `Reflect.construct`, `WebAssembly`, `fetch` natif).
4. Parallélise les appels indépendants avec `await Promise.all([...])` pour bénéficier du micro-batching RPC.
5. Retourne un objet `{ status: 200, data: ... }` ou directement les données JSON (timeout max : 5 secondes).
6. Si le tool `upsert_function` est disponible, déploie avec `runtime: "js"` et propose de tester la fonction avec `invoke_function`.
MARKDOWN);
        }

        return Response::text(<<<MARKDOWN
Écris une **Web Function PHP Serverless Zenbase** nommée `{$functionName}` pour l'application **{$app->name}**.

### Objectif
{$goal}

### Contexte de l'application
- **Runtime** : `php` (PHP 8.5)
- **Collections disponibles** : {$collectionsList}
- **Variables d'environnement globales (noms)** : {$envList}

### Règles strictes du Sandbox PHP Zenbase
1. Lis d'abord les ressources `zenbase://docs/function-stubs` et `zenbase://docs/web-functions` pour l'API exacte de `\$context` (`\$context->database->collection(...)`, `\$context->storage`, `\$context->auth` — session + reset mot de passe `forgotPassword/generatePasswordReset/verifyPasswordReset/resetPassword`, `\$context->env['CLE']`, `\$context->mail`, `\$context->http`, `\$context->realtime`, `\$context->push`).
2. Le script doit commencer immédiatement par `return function (\$event, \$context) { ... };` (sans `use`, sans PHPDoc avant `return`, sans type-hint natif `\Zenbase\Context`). Place `/** @var \Zenbase\Context \$context */` à l'intérieur de la closure.
3. N'utilise jamais de fonctions interdites (`exec`, `shell_exec`, `eval`, `include`, `require`, `file_get_contents`, `curl_exec`, `getenv`, etc.).
4. Retourne un tableau `['status' => 200, 'data' => ...]` ou directement les données JSON (timeout max : 5 secondes).
5. Si le tool `upsert_function` est disponible, propose de déployer (`runtime: "php"`) et tester la fonction avec `invoke_function`.
MARKDOWN);
    }

    /**
     * Get the prompt's arguments.
     *
     * @return array<int, Argument>
     */
    public function arguments(): array
    {
        return [
            new Argument(
                name: 'function_name',
                description: 'Target Web Function slug (alphanumeric, underscores, hyphens).',
                required: true,
            ),
            new Argument(
                name: 'goal',
                description: 'Business logic or endpoint behavior to implement.',
                required: true,
            ),
            new Argument(
                name: 'runtime',
                description: 'Execution runtime: "js" (Node.js worker_threads, default) or "php" (PHP 8.5).',
                required: false,
            ),
        ];
    }
}
