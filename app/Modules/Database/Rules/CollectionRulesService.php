<?php

namespace App\Modules\Database\Rules;

use App\Models\App;
use App\Modules\Auth\Models\TenantUser;
use App\Modules\Database\Engines\NoSqlDatabaseEngine;
use Closure;
use Illuminate\Database\Query\Builder;
use InvalidArgumentException;

/**
 * Manages collection security rule presets, normalization, runtime enforcement,
 * Realtime read-gating, and Dashboard simulation.
 */
class CollectionRulesService
{
    /**
     * Supported CRUD rule operations.
     *
     * @var array<int, string>
     */
    public const OPERATIONS = ['list', 'get', 'create', 'update', 'delete'];

    /**
     * Ready-to-use 1-click security presets inspired by Firebase & PocketBase.
     *
     * @var array<string, array{
     *     key: string,
     *     label: string,
     *     description: string,
     *     rules: array{list: string, get: string, create: string, update: string, delete: string}
     * }>
     */
    public const PRESETS = [
        'public_read_server_write' => [
            'key' => 'public_read_server_write',
            'label' => 'Public (Lecture seule)',
            'description' => 'Lecture ouverte à tous avec zb_pub_ ; écriture réservée au serveur (zb_sec_ ou Web Functions). Idéal pour catalogues, articles, paramètres publics.',
            'rules' => [
                'list' => 'true',
                'get' => 'true',
                'create' => 'false',
                'update' => 'false',
                'delete' => 'false',
            ],
        ],
        'authenticated_full' => [
            'key' => 'authenticated_full',
            'label' => 'Utilisateurs connectés',
            'description' => 'Toutes les opérations CRUD sont réservées aux utilisateurs authentifiés (session zb_token_ valide).',
            'rules' => [
                'list' => 'auth != null',
                'get' => 'auth != null',
                'create' => 'auth != null',
                'update' => 'auth != null',
                'delete' => 'auth != null',
            ],
        ],
        'owner_only' => [
            'key' => 'owner_only',
            'label' => 'Propriétaire uniquement (RLS)',
            'description' => 'Chaque utilisateur ne peut lire, créer, modifier et supprimer que ses propres documents (doc.user_id == auth.id).',
            'rules' => [
                'list' => 'auth != null && doc.user_id == auth.id',
                'get' => 'auth != null && doc.user_id == auth.id',
                'create' => 'auth != null && input.user_id == auth.id',
                'update' => 'auth != null && doc.user_id == auth.id && input.user_id == doc.user_id',
                'delete' => 'auth != null && doc.user_id == auth.id',
            ],
        ],
        'public_read_owner_write' => [
            'key' => 'public_read_owner_write',
            'label' => 'Public lecture / Propriétaire écriture',
            'description' => 'Tout le monde peut lire les documents, mais seul un utilisateur connecté peut créer et modifier/supprimer ses propres entrées.',
            'rules' => [
                'list' => 'true',
                'get' => 'true',
                'create' => 'auth != null && input.user_id == auth.id',
                'update' => 'auth != null && doc.user_id == auth.id && input.user_id == doc.user_id',
                'delete' => 'auth != null && doc.user_id == auth.id',
            ],
        ],
        'server_only' => [
            'key' => 'server_only',
            'label' => 'Serveur uniquement (zb_sec_)',
            'description' => 'Bloque totalement l\'accès direct avec la clé publique zb_pub_. Accessible uniquement via zb_sec_, Web Functions ou Dashboard.',
            'rules' => [
                'list' => 'false',
                'get' => 'false',
                'create' => 'false',
                'update' => 'false',
                'delete' => 'false',
            ],
        ],
    ];

    public function __construct(
        public RuleExpressionParser $parser,
        public RuleEvaluator $evaluator,
        public NoSqlDatabaseEngine $engine,
    ) {}

    /**
     * Return preset catalog metadata for the Dashboard UI and MCP tools.
     *
     * @return array<int, array{
     *     key: string,
     *     label: string,
     *     description: string,
     *     rules: array{list: string, get: string, create: string, update: string, delete: string}
     * }>
     */
    public static function presetCatalog(): array
    {
        return array_values(self::PRESETS);
    }

    /**
     * Normalize and validate a rules definition (by preset key or explicit expressions).
     * Returns null when clearing rules.
     *
     * @param  array<string, mixed>|null  $rulesInput
     * @return array{preset: string, list: string, get: string, create: string, update: string, delete: string}|null
     */
    public function normalizeAndValidate(?array $rulesInput): ?array
    {
        if ($rulesInput === null || $rulesInput === []) {
            return null;
        }

        $presetKey = is_string($rulesInput['preset'] ?? null) ? trim($rulesInput['preset']) : '';

        if ($presetKey !== '' && $presetKey !== 'custom' && array_key_exists($presetKey, self::PRESETS)) {
            $presetRules = self::PRESETS[$presetKey]['rules'];
            $hasOverrides = false;

            foreach (self::OPERATIONS as $op) {
                if (isset($rulesInput[$op]) && is_string($rulesInput[$op]) && trim($rulesInput[$op]) !== '' && trim($rulesInput[$op]) !== $presetRules[$op]) {
                    $hasOverrides = true;
                    break;
                }
            }

            if (! $hasOverrides) {
                return [
                    'preset' => $presetKey,
                    ...$presetRules,
                ];
            }
        }

        $normalized = [
            'preset' => 'custom',
            'list' => 'false',
            'get' => 'false',
            'create' => 'false',
            'update' => 'false',
            'delete' => 'false',
        ];

        $anyProvided = false;

        foreach (self::OPERATIONS as $op) {
            if (! array_key_exists($op, $rulesInput) || $rulesInput[$op] === null) {
                continue;
            }

            $expr = trim((string) $rulesInput[$op]);

            if ($expr === '') {
                continue;
            }

            $anyProvided = true;
            $ast = $this->parser->parse($expr, $op);

            // Also verify `list` expressions can be compiled cleanly to SQLite JSON1 when they reference `doc`
            if ($op === 'list') {
                $analysis = $this->evaluator->analyzeListRule($ast, new RuleContext(auth: [
                    'id' => '00000000-0000-0000-0000-000000000000',
                    'email' => 'probe@zenbase.local',
                    'name' => 'Probe',
                    'auth_method' => 'password',
                    'is_blocked' => false,
                ]));

                if ($analysis['gate'] === 'filter') {
                    $this->evaluator->compileSqlConstraint($analysis['reduced_ast'], new RuleContext(auth: [
                        'id' => '00000000-0000-0000-0000-000000000000',
                        'email' => 'probe@zenbase.local',
                        'name' => 'Probe',
                        'auth_method' => 'password',
                        'is_blocked' => false,
                    ]));
                }
            }

            $normalized[$op] = $expr;
        }

        if (! $anyProvided) {
            return null;
        }

        // Auto-detect matching preset name for cleaner badges
        foreach (self::PRESETS as $key => $preset) {
            $matchesAll = true;
            foreach (self::OPERATIONS as $op) {
                if ($normalized[$op] !== $preset['rules'][$op]) {
                    $matchesAll = false;
                    break;
                }
            }

            if ($matchesAll) {
                $normalized['preset'] = $key;
                break;
            }
        }

        return $normalized;
    }

    /**
     * Resolve the effective rule expression for a given collection and operation.
     */
    public function resolveEffectiveExpression(App $app, string $collection, string $operation): string
    {
        $rules = $this->engine->getCollectionRules($collection);

        if ($rules !== null && isset($rules[$operation]) && trim($rules[$operation]) !== '') {
            return trim($rules[$operation]);
        }

        $defaultPolicy = $app->databaseSettings()['default_rules_policy'];

        return $defaultPolicy === 'deny' ? 'false' : 'true';
    }

    /**
     * Authorize a `list` / `count` / `paginate` request for a public-key client.
     * Returns `null` when fully allowed without row filtering, or a SQLite JSON1 `Closure(Builder): void`
     * to inject into the query. Throws `RuleAccessDeniedException` when unconditionally denied.
     *
     * @return (Closure(Builder): void)|null
     *
     * @throws RuleAccessDeniedException
     */
    public function authorizeList(App $app, string $collection, ?TenantUser $user): ?Closure
    {
        $expression = $this->resolveEffectiveExpression($app, $collection, 'list');

        if ($expression === 'true') {
            return null;
        }

        if ($expression === 'false') {
            throw new RuleAccessDeniedException(
                "Accès en lecture (`list`) refusé sur la collection « {$collection} » par les règles de sécurité.",
                'list',
                $collection,
            );
        }

        $ast = $this->parser->parse($expression, 'list');
        $context = RuleContext::make(user: $user);
        $analysis = $this->evaluator->analyzeListRule($ast, $context);

        if ($analysis['gate'] === 'deny') {
            throw new RuleAccessDeniedException(
                "Accès en lecture (`list`) refusé sur la collection « {$collection} » par les règles de sécurité.",
                'list',
                $collection,
            );
        }

        if ($analysis['gate'] === 'allow') {
            return null;
        }

        return $this->evaluator->compileSqlConstraint($analysis['reduced_ast'], $context)['closure'];
    }

    /**
     * Authorize a single-record operation (`get`, `create`, `update`, `delete`) for a public-key client.
     *
     * @param  array<string, mixed>|null  $doc
     * @param  array<string, mixed>|null  $input
     * @param  array<int, string>  $changed
     *
     * @throws RuleAccessDeniedException
     */
    public function authorizeRecordAction(
        App $app,
        string $collection,
        string $operation,
        ?TenantUser $user,
        ?array $doc = null,
        ?array $input = null,
        array $changed = [],
    ): void {
        $expression = $this->resolveEffectiveExpression($app, $collection, $operation);

        if ($expression === 'true') {
            return;
        }

        if ($expression === 'false') {
            throw new RuleAccessDeniedException(
                "Opération `{$operation}` refusée sur la collection « {$collection} » par les règles de sécurité.",
                $operation,
                $collection,
            );
        }

        $ast = $this->parser->parse($expression, $operation);
        $context = RuleContext::make(user: $user, doc: $doc, input: $input, changed: $changed);

        if (! $this->evaluator->evaluate($ast, $context)) {
            throw new RuleAccessDeniedException(
                "Opération `{$operation}` refusée sur la collection « {$collection} » par les règles de sécurité.",
                $operation,
                $collection,
            );
        }
    }

    /**
     * Determine which registered collections are strictly denied for `list` for the given public Realtime client.
     *
     * @return array<int, string>
     */
    public function deniedRealtimeCollections(App $app, ?TenantUser $user): array
    {
        $collections = $this->engine->listCollections();
        $denied = [];
        $context = RuleContext::make(user: $user);

        foreach ($collections as $collectionInfo) {
            $name = (string) $collectionInfo['name'];
            $expression = $this->resolveEffectiveExpression($app, $name, 'list');

            if ($expression === 'false') {
                $denied[] = $name;

                continue;
            }

            if ($expression === 'true') {
                continue;
            }

            try {
                $ast = $this->parser->parse($expression, 'list');
                $analysis = $this->evaluator->analyzeListRule($ast, $context);

                if ($analysis['gate'] === 'deny') {
                    $denied[] = $name;
                }
            } catch (InvalidArgumentException) {
                $denied[] = $name;
            }
        }

        return $denied;
    }

    /**
     * Simulate a rule expression against mock auth/doc/input data for the Dashboard Playground.
     *
     * @param  array<string, mixed>|null  $doc
     * @param  array<string, mixed>|null  $input
     * @return array{
     *     allowed: bool,
     *     mode: 'allow'|'deny'|'filter',
     *     operation: string,
     *     expression: string,
     *     reason: string,
     *     sql_preview: string|null,
     *     changed: array<int, string>
     * }
     */
    public function simulate(
        App $app,
        string $collection,
        string $operation,
        ?string $customExpression,
        ?TenantUser $user = null,
        ?array $doc = null,
        ?array $input = null,
    ): array {
        if (! in_array($operation, self::OPERATIONS, true)) {
            throw new InvalidArgumentException("Opération de simulation invalide : [{$operation}].");
        }

        $expression = ($customExpression !== null && trim($customExpression) !== '')
            ? trim($customExpression)
            : $this->resolveEffectiveExpression($app, $collection, $operation);

        $ast = $this->parser->parse($expression, $operation);

        $effectiveInput = $input;
        $changed = [];

        if ($operation === 'update' && is_array($doc) && is_array($input)) {
            $merged = array_replace($doc, $input);
            foreach ($input as $key => $val) {
                if (! array_key_exists($key, $doc) || $doc[$key] !== $val) {
                    $changed[] = (string) $key;
                }
            }
            $effectiveInput = $merged;
        }

        $context = RuleContext::make(
            user: $user,
            doc: $doc,
            input: $effectiveInput,
            changed: $changed,
        );

        if ($operation === 'list') {
            $analysis = $this->evaluator->analyzeListRule($ast, $context);

            if ($analysis['gate'] === 'allow') {
                return [
                    'allowed' => true,
                    'mode' => 'allow',
                    'operation' => $operation,
                    'expression' => $expression,
                    'reason' => 'Accès autorisé à tous les documents de la collection sans filtrage supplémentaire.',
                    'sql_preview' => null,
                    'changed' => [],
                ];
            }

            if ($analysis['gate'] === 'deny') {
                return [
                    'allowed' => false,
                    'mode' => 'deny',
                    'operation' => $operation,
                    'expression' => $expression,
                    'reason' => 'Accès refusé (403 Forbidden) pour ce contexte utilisateur avant même la requête SQL.',
                    'sql_preview' => null,
                    'changed' => [],
                ];
            }

            $compiled = $this->evaluator->compileSqlConstraint($analysis['reduced_ast'], $context);
            $docMatches = $doc !== null ? $this->evaluator->evaluate($ast, $context) : true;

            return [
                'allowed' => $docMatches,
                'mode' => 'filter',
                'operation' => $operation,
                'expression' => $expression,
                'reason' => $doc !== null
                    ? ($docMatches
                        ? 'Requête autorisée avec filtrage SQLite JSON1 — le document fourni correspond au filtre et serait retourné.'
                        : 'Requête filtrée par SQLite JSON1 — le document fourni ne correspond pas au filtre et serait masqué.')
                    : 'Requête autorisée avec filtrage SQLite JSON1 automatique sur chaque ligne.',
                'sql_preview' => $compiled['preview'],
                'changed' => [],
            ];
        }

        $allowed = $this->evaluator->evaluate($ast, $context);

        return [
            'allowed' => $allowed,
            'mode' => $allowed ? 'allow' : 'deny',
            'operation' => $operation,
            'expression' => $expression,
            'reason' => $allowed
                ? "Opération `{$operation}` autorisée par la règle évaluée."
                : "Opération `{$operation}` refusée (403 Forbidden) : l'expression a retourné `false`.",
            'sql_preview' => null,
            'changed' => $changed,
        ];
    }
}
