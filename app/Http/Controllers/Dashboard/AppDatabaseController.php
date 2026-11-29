<?php

namespace App\Http\Controllers\Dashboard;

use App\Concerns\AuthorizesAppOwnership;
use App\Http\Controllers\Controller;
use App\Models\App;
use App\Modules\Auth\Models\TenantUser;
use App\Modules\Database\Engines\NoSqlDatabaseEngine;
use App\Modules\Database\Rules\CollectionRulesService;
use App\Services\TenantManagerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class AppDatabaseController extends Controller
{
    use AuthorizesAppOwnership;

    public function __construct(
        public TenantManagerService $tenantManager,
        public NoSqlDatabaseEngine $engine,
        public CollectionRulesService $rulesService,
    ) {}

    /**
     * Create a new collection in the application's SQLite database (with optional schema).
     */
    public function storeCollection(Request $request, App $app): RedirectResponse
    {
        $this->ensureAppOwnership($request, $app);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:64', 'regex:/^[a-zA-Z0-9_-]+$/'],
            'schema' => ['nullable', 'string'],
        ]);

        $schema = null;
        if (! empty($validated['schema'])) {
            $decodedSchema = json_decode($validated['schema'], true);
            if (is_array($decodedSchema)) {
                $schema = $decodedSchema;
            }
        }

        try {
            $this->tenantManager->connect($app);
            $name = $this->engine->createCollection($validated['name'], $schema);

            return redirect()
                ->route('dashboard.apps.database', ['app' => $app->id, 'collection' => $name])
                ->with('success', "Collection « {$name} » créée.");
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['name' => $e->getMessage()]);
        }
    }

    /**
     * Update or remove the optional schema of a collection.
     */
    public function updateCollectionSchema(Request $request, App $app, string $collection): RedirectResponse
    {
        $this->ensureAppOwnership($request, $app);

        $rawSchema = $request->input('schema');
        $decodedSchema = null;

        if (is_string($rawSchema) && trim($rawSchema) !== '') {
            $parsed = json_decode($rawSchema, true);
            if (! is_array($parsed)) {
                return back()->withErrors(['schema' => 'Le schéma fourni doit être un objet JSON valide.']);
            }
            $decodedSchema = $parsed;
        } elseif (is_array($rawSchema)) {
            $decodedSchema = $rawSchema;
        }

        try {
            $this->tenantManager->connect($app);
            $updated = $this->engine->updateCollectionSchema($collection, $decodedSchema);

            $message = $updated !== null
                ? "Schéma de la collection « {$collection} » enregistré avec succès."
                : "La collection « {$collection} » est désormais sans schéma (Schema-less).";

            return back()->with('success', $message);
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['schema' => $e->getMessage()]);
        }
    }

    /**
     * Update the app-level default security rules policy for collections without explicit rules (`open` or `deny`).
     */
    public function updateRulesPolicy(Request $request, App $app): RedirectResponse
    {
        $this->ensureAppOwnership($request, $app);

        $validated = $request->validate([
            'default_rules_policy' => ['required', 'string', 'in:open,deny'],
        ]);

        $settings = is_array($app->settings) ? $app->settings : [];
        $databaseSettings = is_array($settings['database'] ?? null) ? $settings['database'] : [];
        $databaseSettings['default_rules_policy'] = $validated['default_rules_policy'];
        $settings['database'] = $databaseSettings;

        $app->update(['settings' => $settings]);

        $label = $validated['default_rules_policy'] === 'deny'
            ? 'Fermé par défaut (Production stricte)'
            : 'Ouvert par défaut (Développement)';

        return back()->with('success', "Politique par défaut des règles DB mise à jour : {$label}.");
    }

    /**
     * Update or remove the security rules of a collection from the Dashboard.
     */
    public function updateCollectionRules(Request $request, App $app, string $collection): RedirectResponse
    {
        $this->ensureAppOwnership($request, $app);

        $rawRules = $request->input('rules');
        $decodedRules = null;

        if (is_string($rawRules) && trim($rawRules) !== '') {
            $parsed = json_decode($rawRules, true);
            if (! is_array($parsed)) {
                return back()->withErrors(['rules' => 'Les règles fournies doivent être un objet JSON valide.']);
            }
            $decodedRules = $parsed;
        } elseif (is_array($rawRules)) {
            $decodedRules = $rawRules;
        }

        try {
            $this->tenantManager->connect($app);
            $normalized = $this->rulesService->normalizeAndValidate($decodedRules);
            $updated = $this->engine->updateCollectionRules($collection, $normalized);

            $message = $updated !== null
                ? "Règles de sécurité de la collection « {$collection} » enregistrées."
                : "Règles personnalisées supprimées sur « {$collection} » (politique par défaut active).";

            return back()->with('success', $message);
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['rules' => $e->getMessage()])->with('error', $e->getMessage());
        }
    }

    /**
     * Simulate a collection security rule against mock auth/doc/input payloads in the Dashboard Playground.
     */
    public function simulateCollectionRules(Request $request, App $app, string $collection): JsonResponse
    {
        $this->ensureAppOwnership($request, $app);

        $validated = $request->validate([
            'operation' => ['required', 'string', 'in:list,get,create,update,delete'],
            'expression' => ['nullable', 'string', 'max:512'],
            'tenant_user_id' => ['nullable', 'string', 'max:64'],
            'doc' => ['nullable', 'string'],
            'input' => ['nullable', 'string'],
        ]);

        $doc = null;
        if (isset($validated['doc']) && trim((string) $validated['doc']) !== '') {
            $decodedDoc = json_decode((string) $validated['doc'], true);
            if (! is_array($decodedDoc)) {
                return response()->json([
                    'data' => null,
                    'error' => 'Le JSON `doc` de simulation est invalide.',
                ], 422);
            }
            $doc = $decodedDoc;
        }

        $input = null;
        if (isset($validated['input']) && trim((string) $validated['input']) !== '') {
            $decodedInput = json_decode((string) $validated['input'], true);
            if (! is_array($decodedInput)) {
                return response()->json([
                    'data' => null,
                    'error' => 'Le JSON `input` de simulation est invalide.',
                ], 422);
            }
            $input = $decodedInput;
        }

        try {
            $this->tenantManager->connect($app);

            $tenantUser = null;
            if (isset($validated['tenant_user_id']) && trim((string) $validated['tenant_user_id']) !== '') {
                $tenantUser = TenantUser::query()->find(trim((string) $validated['tenant_user_id']));
            }

            $result = $this->rulesService->simulate(
                app: $app,
                collection: $collection,
                operation: (string) $validated['operation'],
                customExpression: isset($validated['expression']) ? (string) $validated['expression'] : null,
                user: $tenantUser,
                doc: $doc,
                input: $input,
            );

            return response()->json([
                'data' => $result,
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
     * Delete a collection and all its documents from the application's SQLite database.
     */
    public function destroyCollection(Request $request, App $app, string $collection): RedirectResponse
    {
        $this->ensureAppOwnership($request, $app);

        $this->tenantManager->connect($app);
        $this->engine->deleteCollection($collection);

        return redirect()
            ->route('dashboard.apps.database', ['app' => $app->id])
            ->with('success', "Collection « {$collection} » supprimée.");
    }

    /**
     * Insert a new JSON document into a collection from the Dashboard explorer.
     */
    public function storeRecord(Request $request, App $app, string $collection): RedirectResponse
    {
        $this->ensureAppOwnership($request, $app);

        $validated = $request->validate([
            'data' => ['required', 'string'],
            'custom_id' => ['nullable', 'string', 'max:64', 'regex:/^[a-zA-Z0-9_-]+$/'],
        ]);

        $decoded = json_decode($validated['data'], true);

        if (! is_array($decoded)) {
            return back()->withErrors(['data' => 'Le contenu doit être un objet JSON valide.']);
        }

        try {
            $this->tenantManager->connect($app);
            $this->engine->create($collection, $decoded, $validated['custom_id'] ?? null);

            return redirect()
                ->route('dashboard.apps.database', ['app' => $app->id, 'collection' => $collection])
                ->with('success', 'Document JSON inséré avec succès.');
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['data' => $e->getMessage()])->with('error', $e->getMessage());
        }
    }

    /**
     * Update an existing JSON document from the Dashboard explorer.
     */
    public function updateRecord(Request $request, App $app, string $collection, string $recordId): RedirectResponse
    {
        $this->ensureAppOwnership($request, $app);

        $validated = $request->validate([
            'data' => ['required', 'string'],
        ]);

        $decoded = json_decode($validated['data'], true);

        if (! is_array($decoded)) {
            return back()->withErrors(['data' => 'Le contenu doit être un objet JSON valide.']);
        }

        try {
            $this->tenantManager->connect($app);
            $this->engine->update($collection, $recordId, $decoded, true);

            return back()->with('success', "Document « {$recordId} » mis à jour.");
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['data' => $e->getMessage()])->with('error', $e->getMessage());
        }
    }

    /**
     * Delete a single JSON document from a collection.
     */
    public function destroyRecord(Request $request, App $app, string $collection, string $recordId): RedirectResponse
    {
        $this->ensureAppOwnership($request, $app);

        $this->tenantManager->connect($app);
        $this->engine->delete($collection, $recordId);

        return back()->with('success', 'Document supprimé.');
    }
}
