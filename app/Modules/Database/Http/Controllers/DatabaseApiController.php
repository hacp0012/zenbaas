<?php

namespace App\Modules\Database\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\App;
use App\Modules\Auth\Models\TenantUser;
use App\Modules\Database\Engines\NoSqlDatabaseEngine;
use App\Modules\Database\Rules\CollectionRulesService;
use App\Modules\Database\Rules\RuleAccessDeniedException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class DatabaseApiController extends Controller
{
    public function __construct(
        public NoSqlDatabaseEngine $engine,
        public CollectionRulesService $rulesService,
    ) {}

    /**
     * List all collections for the current application (omits internal rules expressions for public keys).
     */
    public function indexCollections(Request $request): JsonResponse
    {
        $collections = $this->engine->listCollections();

        if (! $this->isSecretKey($request)) {
            $collections = array_map(static function (array $collection): array {
                unset($collection['rules']);

                return $collection;
            }, $collections);
        }

        return response()->json([
            'data' => $collections,
            'error' => null,
        ]);
    }

    /**
     * Create a new collection in the current application's SQLite database (requires secret key).
     */
    public function storeCollection(Request $request): JsonResponse
    {
        if (! $this->isSecretKey($request)) {
            return $this->secretKeyRequiredResponse('La création de collection via l\'API nécessite la clé secrète zb_sec_...');
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:64', 'regex:/^[a-zA-Z0-9_-]+$/'],
            'schema' => ['nullable', 'array'],
            'rules' => ['nullable', 'array'],
        ]);

        try {
            $name = $this->engine->createCollection($validated['name'], $validated['schema'] ?? null);
            $schema = $this->engine->getCollectionSchema($name);
            $rules = null;

            if (array_key_exists('rules', $validated)) {
                $normalizedRules = $this->rulesService->normalizeAndValidate($validated['rules']);
                $rules = $this->engine->updateCollectionRules($name, $normalizedRules);
            }

            return response()->json([
                'data' => [
                    'name' => $name,
                    'schema' => $schema,
                    'rules' => $rules,
                ],
                'error' => null,
            ], 201);
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'data' => null,
                'error' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Get the schema of a collection (or null if schema-less).
     */
    public function showCollectionSchema(string $collection): JsonResponse
    {
        try {
            return response()->json([
                'data' => [
                    'collection' => $collection,
                    'schema' => $this->engine->getCollectionSchema($collection),
                ],
                'error' => null,
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'data' => null,
                'error' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Update or clear the schema of a collection (requires secret key).
     */
    public function updateCollectionSchema(Request $request, string $collection): JsonResponse
    {
        if (! $this->isSecretKey($request)) {
            return $this->secretKeyRequiredResponse('La modification du schéma d\'une collection nécessite la clé secrète zb_sec_...');
        }

        try {
            $schemaInput = $request->input('schema');
            $schema = is_array($schemaInput) ? $schemaInput : null;
            $updated = $this->engine->updateCollectionSchema($collection, $schema);

            return response()->json([
                'data' => [
                    'collection' => $collection,
                    'schema' => $updated,
                ],
                'error' => null,
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'data' => null,
                'error' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Get the security rules configured on a collection (requires secret key).
     */
    public function showCollectionRules(Request $request, string $collection): JsonResponse
    {
        if (! $this->isSecretKey($request)) {
            return $this->secretKeyRequiredResponse('La lecture des règles de sécurité nécessite la clé secrète zb_sec_...');
        }

        try {
            $app = $this->currentApp($request);

            return response()->json([
                'data' => [
                    'collection' => $collection,
                    'rules' => $this->engine->getCollectionRules($collection),
                    'default_policy' => $app->databaseSettings()['default_rules_policy'],
                ],
                'error' => null,
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'data' => null,
                'error' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Create, update, or clear the security rules of a collection (requires secret key).
     */
    public function updateCollectionRules(Request $request, string $collection): JsonResponse
    {
        if (! $this->isSecretKey($request)) {
            return $this->secretKeyRequiredResponse('La modification des règles de sécurité nécessite la clé secrète zb_sec_...');
        }

        try {
            $rulesInput = $request->input('rules');

            if ($rulesInput === null && ($request->has('preset') || $request->has('list') || $request->has('get') || $request->has('create') || $request->has('update') || $request->has('delete'))) {
                $rulesInput = $request->only(['preset', 'list', 'get', 'create', 'update', 'delete']);
            }

            $normalized = $this->rulesService->normalizeAndValidate(
                is_array($rulesInput) ? $rulesInput : null,
            );
            $updated = $this->engine->updateCollectionRules($collection, $normalized);

            return response()->json([
                'data' => [
                    'collection' => $collection,
                    'rules' => $updated,
                ],
                'error' => null,
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'data' => null,
                'error' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Delete a collection and all its documents (requires secret key).
     */
    public function destroyCollection(Request $request, string $collection): JsonResponse
    {
        if (! $this->isSecretKey($request)) {
            return $this->secretKeyRequiredResponse('La suppression d\'une collection nécessite la clé secrète zb_sec_...');
        }

        try {
            $this->engine->deleteCollection($collection);

            return response()->json([
                'data' => ['deleted' => true, 'collection' => $collection],
                'error' => null,
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'data' => null,
                'error' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Query documents in a collection (enforces `list` security rule with SQLite JSON1 pushdown for public keys).
     */
    public function indexRecords(Request $request, string $collection): JsonResponse
    {
        try {
            $ruleConstraint = null;

            if (! $this->isSecretKey($request)) {
                $ruleConstraint = $this->rulesService->authorizeList(
                    $this->currentApp($request),
                    $collection,
                    $this->currentTenantUser($request),
                );
            }

            $filters = [];
            $rawWhere = $request->input('where');

            if (is_string($rawWhere) && $rawWhere !== '') {
                $decoded = json_decode($rawWhere, true);
                if (is_array($decoded)) {
                    $filters = $decoded;
                }
            } elseif (is_array($rawWhere)) {
                $filters = $rawWhere;
            }

            $orderBy = $request->string('orderBy')->toString() ?: null;
            $direction = $request->string('direction', 'asc')->toString();
            $limit = $request->filled('limit') ? $request->integer('limit') : null;
            $offset = $request->filled('offset') ? $request->integer('offset') : null;

            $records = $this->engine->query($collection, $filters, $orderBy, $direction, $limit, $offset, $ruleConstraint);

            return response()->json([
                'data' => $records,
                'error' => null,
            ]);
        } catch (RuleAccessDeniedException $e) {
            return $this->forbiddenResponse($e->getMessage());
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'data' => null,
                'error' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Count documents matching optional filters inside a collection (enforces `list` security rule).
     */
    public function countRecords(Request $request, string $collection): JsonResponse
    {
        try {
            $ruleConstraint = null;

            if (! $this->isSecretKey($request)) {
                $ruleConstraint = $this->rulesService->authorizeList(
                    $this->currentApp($request),
                    $collection,
                    $this->currentTenantUser($request),
                );
            }

            $filters = [];
            $rawWhere = $request->input('where');

            if (is_string($rawWhere) && $rawWhere !== '') {
                $decoded = json_decode($rawWhere, true);
                if (is_array($decoded)) {
                    $filters = $decoded;
                }
            } elseif (is_array($rawWhere)) {
                $filters = $rawWhere;
            }

            return response()->json([
                'data' => [
                    'collection' => $collection,
                    'count' => $this->engine->count($collection, $filters, $ruleConstraint),
                ],
                'error' => null,
            ]);
        } catch (RuleAccessDeniedException $e) {
            return $this->forbiddenResponse($e->getMessage());
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'data' => null,
                'error' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Paginate documents inside a collection with optional search and sorting (enforces `list` security rule).
     */
    public function paginateRecords(Request $request, string $collection): JsonResponse
    {
        try {
            $ruleConstraint = null;

            if (! $this->isSecretKey($request)) {
                $ruleConstraint = $this->rulesService->authorizeList(
                    $this->currentApp($request),
                    $collection,
                    $this->currentTenantUser($request),
                );
            }

            $page = max(1, $request->integer('page', 1));
            $perPage = max(1, min($request->integer('per_page', 25), 250));
            $search = $request->string('search')->toString() ?: null;
            $orderBy = $request->string('orderBy', 'created_at')->toString() ?: 'created_at';
            $direction = $request->string('direction', 'desc')->toString();

            $paginated = $this->engine->paginate($collection, $page, $perPage, $search, $orderBy, $direction, $ruleConstraint);

            return response()->json([
                'data' => $paginated,
                'error' => null,
            ]);
        } catch (RuleAccessDeniedException $e) {
            return $this->forbiddenResponse($e->getMessage());
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'data' => null,
                'error' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Create a new document in a collection (enforces `create` security rule).
     */
    public function storeRecord(Request $request, string $collection): JsonResponse
    {
        try {
            $payload = $request->input('data');

            if (! is_array($payload)) {
                $payload = $request->all();
            }

            if (! $this->isSecretKey($request)) {
                $this->rulesService->authorizeRecordAction(
                    app: $this->currentApp($request),
                    collection: $collection,
                    operation: 'create',
                    user: $this->currentTenantUser($request),
                    input: $payload,
                );
            }

            $record = $this->engine->create($collection, $payload);

            return response()->json([
                'data' => $record,
                'error' => null,
            ], 201);
        } catch (RuleAccessDeniedException $e) {
            return $this->forbiddenResponse($e->getMessage());
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'data' => null,
                'error' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Retrieve a single document by ID from a collection (enforces `get` security rule).
     */
    public function showRecord(Request $request, string $collection, string $recordId): JsonResponse
    {
        try {
            $record = $this->engine->find($collection, $recordId);

            if (! $record) {
                return response()->json([
                    'data' => null,
                    'error' => 'Document introuvable.',
                ], 404);
            }

            if (! $this->isSecretKey($request)) {
                $this->rulesService->authorizeRecordAction(
                    app: $this->currentApp($request),
                    collection: $collection,
                    operation: 'get',
                    user: $this->currentTenantUser($request),
                    doc: $record,
                );
            }

            return response()->json([
                'data' => $record,
                'error' => null,
            ]);
        } catch (RuleAccessDeniedException $e) {
            return $this->forbiddenResponse($e->getMessage());
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'data' => null,
                'error' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Update a document by ID in a collection (enforces `update` rule, or `create` rule when upserting).
     */
    public function updateRecord(Request $request, string $collection, string $recordId): JsonResponse
    {
        try {
            $payload = $request->input('data');

            if (! is_array($payload)) {
                $payload = $request->except(['_replace', '_upsert']);
            }

            $replace = $request->boolean('_replace', false);
            $upsert = $request->boolean('_upsert', false);

            if (! $this->isSecretKey($request)) {
                $existing = $this->engine->find($collection, $recordId);

                if ($existing !== null) {
                    $existingPayload = is_array($existing['data'] ?? null) ? $existing['data'] : [];
                    $cleanPayload = $payload;
                    unset($cleanPayload['id'], $cleanPayload['collection'], $cleanPayload['created_at'], $cleanPayload['updated_at']);
                    $merged = $replace ? $cleanPayload : array_replace($existingPayload, $cleanPayload);

                    $changed = [];
                    $allKeys = array_unique([...array_keys($existingPayload), ...array_keys($merged)]);
                    foreach ($allKeys as $key) {
                        $hadOld = array_key_exists($key, $existingPayload);
                        $hasNew = array_key_exists($key, $merged);
                        if ($hadOld !== $hasNew || ($hadOld && $existingPayload[$key] !== $merged[$key])) {
                            $changed[] = (string) $key;
                        }
                    }

                    $this->rulesService->authorizeRecordAction(
                        app: $this->currentApp($request),
                        collection: $collection,
                        operation: 'update',
                        user: $this->currentTenantUser($request),
                        doc: $existing,
                        input: $merged,
                        changed: $changed,
                    );
                } elseif ($upsert) {
                    $this->rulesService->authorizeRecordAction(
                        app: $this->currentApp($request),
                        collection: $collection,
                        operation: 'create',
                        user: $this->currentTenantUser($request),
                        input: $payload,
                    );
                } else {
                    return response()->json([
                        'data' => null,
                        'error' => 'Document introuvable.',
                    ], 404);
                }
            }

            $record = $this->engine->update($collection, $recordId, $payload, $replace);

            if (! $record) {
                if ($upsert) {
                    $created = $this->engine->create($collection, $payload, $recordId);

                    return response()->json([
                        'data' => $created,
                        'error' => null,
                    ], 201);
                }

                return response()->json([
                    'data' => null,
                    'error' => 'Document introuvable.',
                ], 404);
            }

            return response()->json([
                'data' => $record,
                'error' => null,
            ]);
        } catch (RuleAccessDeniedException $e) {
            return $this->forbiddenResponse($e->getMessage());
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'data' => null,
                'error' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Delete a document by ID from a collection (enforces `delete` security rule).
     */
    public function destroyRecord(Request $request, string $collection, string $recordId): JsonResponse
    {
        try {
            if (! $this->isSecretKey($request)) {
                $existing = $this->engine->find($collection, $recordId);

                if (! $existing) {
                    return response()->json([
                        'data' => null,
                        'error' => 'Document introuvable.',
                    ], 404);
                }

                $this->rulesService->authorizeRecordAction(
                    app: $this->currentApp($request),
                    collection: $collection,
                    operation: 'delete',
                    user: $this->currentTenantUser($request),
                    doc: $existing,
                );
            }

            $deleted = $this->engine->delete($collection, $recordId);

            if (! $deleted) {
                return response()->json([
                    'data' => null,
                    'error' => 'Document introuvable.',
                ], 404);
            }

            return response()->json([
                'data' => ['deleted' => true, 'id' => $recordId],
                'error' => null,
            ]);
        } catch (RuleAccessDeniedException $e) {
            return $this->forbiddenResponse($e->getMessage());
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'data' => null,
                'error' => $e->getMessage(),
            ], 422);
        }
    }

    private function isSecretKey(Request $request): bool
    {
        return (string) $request->attributes->get('api_key_role', 'public') === 'secret';
    }

    private function currentApp(Request $request): App
    {
        /** @var App $app */
        $app = $request->attributes->get('current_app');

        return $app;
    }

    private function currentTenantUser(Request $request): ?TenantUser
    {
        $user = $request->attributes->get('current_tenant_user');

        return $user instanceof TenantUser ? $user : null;
    }

    private function secretKeyRequiredResponse(string $message): JsonResponse
    {
        return response()->json([
            'data' => null,
            'error' => $message,
        ], 403);
    }

    private function forbiddenResponse(string $message): JsonResponse
    {
        return response()->json([
            'data' => null,
            'error' => $message,
        ], 403);
    }
}
