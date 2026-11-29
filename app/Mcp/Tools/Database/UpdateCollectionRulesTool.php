<?php

namespace App\Mcp\Tools\Database;

use App\Mcp\Support\McpAppContext;
use App\Modules\Database\Engines\NoSqlDatabaseEngine;
use App\Modules\Database\Rules\CollectionRulesService;
use App\Services\TenantManagerService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use InvalidArgumentException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Name('update_collection_rules')]
#[Description('Create, update (via preset or custom list/get/create/update/delete expressions), or clear (pass clear: true) the Database Security Rules of a NoSQL collection.')]
#[IsIdempotent]
class UpdateCollectionRulesTool extends Tool
{
    public function __construct(
        public McpAppContext $context,
        public TenantManagerService $tenantManager,
        public NoSqlDatabaseEngine $databaseEngine,
        public CollectionRulesService $rulesService,
    ) {}

    /**
     * Only expose this tool when database writes are enabled.
     */
    public function shouldRegister(): bool
    {
        return $this->context->canWriteDatabase();
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $validated = $request->validate([
            'collection' => ['required', 'string', 'max:64'],
            'clear' => ['nullable', 'boolean'],
            'preset' => ['nullable', 'string', 'in:public_read_server_write,authenticated_full,owner_only,public_read_owner_write,server_only,custom'],
            'list' => ['nullable', 'string', 'max:512'],
            'get' => ['nullable', 'string', 'max:512'],
            'create' => ['nullable', 'string', 'max:512'],
            'update' => ['nullable', 'string', 'max:512'],
            'delete' => ['nullable', 'string', 'max:512'],
        ]);

        $collection = (string) $validated['collection'];
        $app = $this->context->app();
        $this->tenantManager->connect($app);

        try {
            if (($validated['clear'] ?? false) === true) {
                $updated = $this->databaseEngine->updateCollectionRules($collection, null);
            } else {
                $input = array_filter(
                    [
                        'preset' => $validated['preset'] ?? null,
                        'list' => $validated['list'] ?? null,
                        'get' => $validated['get'] ?? null,
                        'create' => $validated['create'] ?? null,
                        'update' => $validated['update'] ?? null,
                        'delete' => $validated['delete'] ?? null,
                    ],
                    static fn (mixed $v): bool => $v !== null && trim((string) $v) !== '',
                );

                $normalized = $this->rulesService->normalizeAndValidate($input === [] ? null : $input);
                $updated = $this->databaseEngine->updateCollectionRules($collection, $normalized);
            }
        } catch (InvalidArgumentException $e) {
            return Response::error($e->getMessage());
        }

        return Response::text(json_encode([
            'collection' => $collection,
            'rules' => $updated,
            'message' => $updated === null
                ? "Règles de sécurité supprimées sur la collection « {$collection} » (politique par défaut active)."
                : "Règles de sécurité de la collection « {$collection} » mises à jour.",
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
            'collection' => $schema->string()
                ->description('Name of the NoSQL collection.')
                ->required(),
            'clear' => $schema->boolean()
                ->description('Set to true to remove custom security rules from this collection.'),
            'preset' => $schema->string()
                ->description('Optional 1-click preset: public_read_server_write, authenticated_full, owner_only, public_read_owner_write, server_only, or custom.')
                ->enum(['public_read_server_write', 'authenticated_full', 'owner_only', 'public_read_owner_write', 'server_only', 'custom']),
            'list' => $schema->string()
                ->description('Rule expression for list/count/paginate (variables: auth, doc). Example: "auth != null && doc.user_id == auth.id".'),
            'get' => $schema->string()
                ->description('Rule expression for single-record read (variables: auth, doc).'),
            'create' => $schema->string()
                ->description('Rule expression for record creation (variables: auth, input). Example: "auth != null && input.user_id == auth.id".'),
            'update' => $schema->string()
                ->description('Rule expression for record update (variables: auth, doc, input, changed).'),
            'delete' => $schema->string()
                ->description('Rule expression for record deletion (variables: auth, doc).'),
        ];
    }
}
