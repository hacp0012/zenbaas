<?php

namespace App\Http\Controllers\Dashboard;

use App\Concerns\AuthorizesAppOwnership;
use App\Http\Controllers\Controller;
use App\Models\App;
use App\Modules\Database\Services\DatabaseTransferService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AppDatabaseTransferController extends Controller
{
    use AuthorizesAppOwnership;

    public function __construct(
        public DatabaseTransferService $transferService,
    ) {}

    /**
     * Export selected collections (and optional schemas) as a downloadable JSON file.
     */
    public function export(Request $request, App $app): StreamedResponse|RedirectResponse
    {
        $this->ensureAppOwnership($request, $app);

        $validated = $request->validate([
            'collections' => ['required', 'array', 'min:1'],
            'collections.*' => ['required', 'string', 'max:64', 'regex:/^[a-zA-Z0-9_-]+$/'],
            'include_schemas' => ['sometimes', 'boolean'],
            'include_rules' => ['sometimes', 'boolean'],
        ], [
            'collections.required' => 'Veuillez sélectionner au moins une collection à exporter.',
            'collections.min' => 'Veuillez sélectionner au moins une collection à exporter.',
        ]);

        /** @var array<int, string> $collections */
        $collections = $validated['collections'];
        $includeSchemas = $request->boolean('include_schemas', true);
        $includeRules = $request->boolean('include_rules', true);

        try {
            $payload = $this->transferService->exportCollections($app, $collections, $includeSchemas, $includeRules);
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['collections' => $e->getMessage()])->with('error', $e->getMessage());
        }

        $slug = Str::slug($app->name) ?: 'app';
        $filename = "zenbase-db-{$slug}-".now()->format('Ymd-His').'.json';

        return response()->streamDownload(function () use ($payload): void {
            echo json_encode(
                $payload,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
            );
        }, $filename, [
            'Content-Type' => 'application/json; charset=UTF-8',
        ]);
    }

    /**
     * Analyze an uploaded JSON database file and return duplicate/conflict inspection metrics.
     */
    public function previewImport(Request $request, App $app): JsonResponse
    {
        $this->ensureAppOwnership($request, $app);

        $validated = $request->validate([
            'file' => ['required', 'file', 'max:20480'],
            'dedupe_by_content' => ['sometimes', 'boolean'],
            'dedupe_fields' => ['sometimes', 'nullable', 'string'],
        ], [
            'file.required' => 'Veuillez sélectionner un fichier JSON à analyser.',
            'file.max' => 'Le fichier ne doit pas dépasser 20 Mo.',
        ]);

        $rawJson = $this->readUploadedJson($request);
        if ($rawJson === null) {
            return response()->json([
                'message' => 'Impossible de lire le fichier téléversé.',
            ], 422);
        }

        $dedupeFields = $this->decodeDedupeFieldsMap($validated['dedupe_fields'] ?? null);
        $dedupeByContent = $request->boolean('dedupe_by_content', true);

        try {
            $analysis = $this->transferService->analyzeImport($app, $rawJson, $dedupeFields, $dedupeByContent);

            return response()->json($analysis);
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'errors' => ['file' => [$e->getMessage()]],
            ], 422);
        }
    }

    /**
     * Execute an import from an uploaded JSON file into the application's tenant SQLite database.
     */
    public function import(Request $request, App $app): RedirectResponse
    {
        $this->ensureAppOwnership($request, $app);

        $validated = $request->validate([
            'file' => ['required', 'file', 'max:20480'],
            'selected_collections' => ['sometimes', 'array'],
            'selected_collections.*' => ['string', 'max:64', 'regex:/^[a-zA-Z0-9_-]+$/'],
            'collection_conflict_mode' => ['sometimes', 'string', 'in:merge,skip,replace'],
            'schema_conflict_mode' => ['sometimes', 'string', 'in:keep_existing,merge_fields,overwrite'],
            'rules_conflict_mode' => ['sometimes', 'string', 'in:keep_existing,overwrite,skip'],
            'import_rules_policy' => ['sometimes', 'boolean'],
            'record_duplicate_mode' => ['sometimes', 'string', 'in:skip,overwrite'],
            'dedupe_by_content' => ['sometimes', 'boolean'],
            'dedupe_fields' => ['sometimes', 'nullable', 'string'],
        ], [
            'file.required' => 'Veuillez sélectionner un fichier JSON à importer.',
            'file.max' => 'Le fichier ne doit pas dépasser 20 Mo.',
        ]);

        $rawJson = $this->readUploadedJson($request);
        if ($rawJson === null) {
            return back()->withErrors(['file' => 'Impossible de lire le fichier téléversé.']);
        }

        $dedupeFields = $this->decodeDedupeFieldsMap($validated['dedupe_fields'] ?? null);

        /** @var array<int, string>|null $selectedCollections */
        $selectedCollections = isset($validated['selected_collections']) && is_array($validated['selected_collections'])
            ? $validated['selected_collections']
            : null;

        /** @var 'merge'|'skip'|'replace' $collectionConflictMode */
        $collectionConflictMode = $validated['collection_conflict_mode'] ?? 'merge';
        /** @var 'keep_existing'|'merge_fields'|'overwrite' $schemaConflictMode */
        $schemaConflictMode = $validated['schema_conflict_mode'] ?? 'merge_fields';
        /** @var 'keep_existing'|'overwrite'|'skip' $rulesConflictMode */
        $rulesConflictMode = $validated['rules_conflict_mode'] ?? 'keep_existing';
        /** @var 'skip'|'overwrite' $recordDuplicateMode */
        $recordDuplicateMode = $validated['record_duplicate_mode'] ?? 'skip';

        try {
            $report = $this->transferService->executeImport($app, $rawJson, [
                'selected_collections' => $selectedCollections,
                'collection_conflict_mode' => $collectionConflictMode,
                'schema_conflict_mode' => $schemaConflictMode,
                'rules_conflict_mode' => $rulesConflictMode,
                'import_rules_policy' => $request->boolean('import_rules_policy', false),
                'record_duplicate_mode' => $recordDuplicateMode,
                'dedupe_by_content' => $request->boolean('dedupe_by_content', true),
                'dedupe_fields' => $dedupeFields,
            ]);

            $summaryParts = [
                "{$report['records_inserted']} inséré(s)",
            ];
            if ($report['records_updated'] > 0) {
                $summaryParts[] = "{$report['records_updated']} mis à jour";
            }
            if ($report['records_skipped_duplicates'] > 0) {
                $summaryParts[] = "{$report['records_skipped_duplicates']} doublon(s) ignoré(s)";
            }
            if ($report['rules_updated'] > 0) {
                $summaryParts[] = "{$report['rules_updated']} règle(s) appliquée(s)";
            }
            if ($report['rules_policy_updated']) {
                $summaryParts[] = 'politique DB mise à jour';
            }

            return redirect()
                ->route('dashboard.apps.database.import_export', ['app' => $app->id])
                ->with('importReport', $report)
                ->with('success', 'Importation terminée : '.implode(', ', $summaryParts).'.');
        } catch (InvalidArgumentException $e) {
            return back()
                ->withErrors(['file' => $e->getMessage()])
                ->with('error', $e->getMessage());
        }
    }

    /**
     * Read the raw string contents of the uploaded JSON file.
     */
    private function readUploadedJson(Request $request): ?string
    {
        $file = $request->file('file');
        if ($file === null || ! $file->isValid()) {
            return null;
        }

        $content = file_get_contents($file->getRealPath());

        return is_string($content) ? $content : null;
    }

    /**
     * Decode a JSON-encoded map of collection => dedupe field names.
     *
     * @return array<string, array<int, string>>
     */
    private function decodeDedupeFieldsMap(?string $raw): array
    {
        if ($raw === null || trim($raw) === '') {
            return [];
        }

        $decoded = json_decode($raw, true);
        if (! is_array($decoded)) {
            return [];
        }

        $result = [];
        foreach ($decoded as $collectionName => $fields) {
            if (! is_string($collectionName) || ! is_array($fields)) {
                continue;
            }

            $validFields = [];
            foreach ($fields as $field) {
                if (is_string($field) && trim($field) !== '') {
                    $validFields[] = trim($field);
                }
            }

            if ($validFields !== []) {
                $result[$collectionName] = array_values(array_unique($validFields));
            }
        }

        return $result;
    }
}
