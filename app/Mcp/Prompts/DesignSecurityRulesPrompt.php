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

#[Name('design-security-rules')]
#[Description('Inspect a collection\'s real schema and current security rules to design production-ready Zenbase Database Security Rules (RLS) for list, get, create, update, and delete.')]
class DesignSecurityRulesPrompt extends Prompt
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

        $collection = trim((string) $request->get('collection', ''));
        $requirements = trim((string) $request->get('requirements', ''));

        $schemaJson = '(collection non précisée ou sans schéma)';
        $currentRulesJson = '(aucune règle définie)';

        if ($collection !== '') {
            try {
                $schema = $this->databaseEngine->getCollectionSchema($collection);
                if ($schema !== null) {
                    $schemaJson = json_encode($schema, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                }

                $rules = $this->databaseEngine->getCollectionRules($collection);
                if ($rules !== null) {
                    $currentRulesJson = json_encode($rules, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                }
            } catch (\InvalidArgumentException) {
                // Keep defaults when collection name is not yet valid
            }
        }

        $defaultPolicy = $app->databaseSettings()['default_rules_policy'];

        return Response::text(<<<MARKDOWN
Conçois des **règles de sécurité de base de données (Collection Security Rules / RLS)** prêtes pour la production pour la collection **{$collection}** de l'application **{$app->name}**.

### Contexte actuel
- **Politique par défaut de l'app (collections sans règles)** : `{$defaultPolicy}`
- **Exigences métier** : {$requirements}

**Schéma actuel :**
```json
{$schemaJson}
```

**Règles actuelles :**
```json
{$currentRulesJson}
```

### Consignes
1. Lis `zenbase://docs/database-rules` pour vérifier la grammaire exacte (`auth`, `doc`, `input`, `changed`, opérateurs `== != > >= < <= && || ! in contains`).
2. Propose les 5 expressions (`list`, `get`, `create`, `update`, `delete`) en appliquant le principe du moindre privilège :
   - Sur `list` : assure-toi que l'expression utilise uniquement `auth` et `doc` pour bénéficier du pushdown SQLite JSON1.
   - Sur `create` : verrouille le champ propriétaire (`input.user_id == auth.id`) et valide les statuts initiaux si nécessaire.
   - Sur `update` : empêche la réattribution du propriétaire (`input.user_id == doc.user_id`) et protège les champs sensibles/immuables avec `!('field' in changed)`.
   - Rappelle que `zb_sec_...` et les Web Functions (`\$context->database`) contournent automatiquement ces règles pour les opérations d'administration.
3. Si l'utilisateur confirme, applique les règles avec `update_collection_rules`.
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
                name: 'collection',
                description: 'Name of the target collection (e.g. orders, posts, profiles).',
                required: true,
            ),
            new Argument(
                name: 'requirements',
                description: 'Access requirements (e.g. "public can read published posts, only author can edit or read drafts").',
                required: false,
            ),
        ];
    }
}
