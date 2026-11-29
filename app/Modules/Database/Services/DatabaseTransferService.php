<?php

namespace App\Modules\Database\Services;

use App\Models\App;
use App\Modules\Database\Engines\NoSqlDatabaseEngine;
use App\Modules\Database\Rules\CollectionRulesService;
use App\Services\TenantManagerService;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use JsonException;

class DatabaseTransferService
{
    public const EXPORT_FORMAT = 'zenbase-database-export';

    public const EXPORT_VERSION = 1;

    public function __construct(
        public TenantManagerService $tenantManager,
        public NoSqlDatabaseEngine $engine,
        public CollectionRulesService $rulesService,
    ) {}

    /**
     * Export selected collections (and optionally their schemas and security rules) from an application's tenant SQLite database.
     *
     * @param  array<int, string>  $collectionNames
     * @return array<string, mixed>
     */
    public function exportCollections(
        App $app,
        array $collectionNames,
        bool $includeSchemas = true,
        bool $includeRules = true,
    ): array {
        $this->tenantManager->connect($app);

        $availableCollections = collect($this->engine->listCollections())->keyBy('name');

        $selected = array_values(array_unique(array_filter(
            array_map(fn (string $name): string => trim($name), $collectionNames),
            fn (string $name): bool => $name !== '',
        )));

        if ($selected === []) {
            throw new InvalidArgumentException('Veuillez sélectionner au moins une collection à exporter.');
        }

        foreach ($selected as $name) {
            if (! $availableCollections->has($name)) {
                throw new InvalidArgumentException("La collection « {$name} » est introuvable dans cette application.");
            }
        }

        $db = DB::connection('tenant');
        $exportedCollections = [];
        $totalRecords = 0;

        foreach ($selected as $name) {
            $schema = $includeSchemas ? $this->engine->getCollectionSchema($name) : null;
            $rules = $includeRules ? $this->engine->getCollectionRules($name) : null;

            $rows = $db->table('records')
                ->where('collection', $name)
                ->orderBy('created_at')
                ->orderBy('id')
                ->get();

            $records = [];

            foreach ($rows as $row) {
                $decoded = is_string($row->data) ? json_decode($row->data, true) : (array) $row->data;

                $records[] = [
                    'id' => (string) $row->id,
                    'data' => is_array($decoded) ? $decoded : [],
                    'created_at' => isset($row->created_at) ? (string) $row->created_at : null,
                    'updated_at' => isset($row->updated_at) ? (string) $row->updated_at : null,
                ];
            }

            $totalRecords += count($records);

            $exportedCollections[] = [
                'name' => $name,
                'schema' => $schema,
                'rules' => $rules,
                'records_count' => count($records),
                'records' => $records,
            ];
        }

        return [
            'format' => self::EXPORT_FORMAT,
            'version' => self::EXPORT_VERSION,
            'app' => [
                'id' => $app->id,
                'name' => $app->name,
            ],
            'database_settings' => $includeRules ? $app->databaseSettings() : null,
            'exported_at' => now()->toIso8601String(),
            'collections_count' => count($exportedCollections),
            'records_count' => $totalRecords,
            'collections' => $exportedCollections,
        ];
    }

    /**
     * Parse and validate a JSON database export payload into a normalized structure.
     *
     * @return array{
     *     format: string,
     *     version: int,
     *     source_app: array{id: string|null, name: string|null}|null,
     *     database_settings: array{default_rules_policy: 'open'|'deny'}|null,
     *     exported_at: string|null,
     *     warnings: array<int, string>,
     *     collections: array<int, array{
     *         name: string,
     *         schema: array{strict: bool, fields: array<int, array{name: string, type: string, required: bool, default?: mixed, description?: string|null}>}|null,
     *         rules: array{preset: string, list: string, get: string, create: string, update: string, delete: string}|null,
     *         records: array<int, array{id: string|null, data: array<string, mixed>, created_at: string|null, updated_at: string|null}>
     *     }>
     * }
     */
    public function parseImportPayload(string $rawJson): array
    {
        try {
            $decoded = json_decode($rawJson, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new InvalidArgumentException('Le fichier importé ne contient pas un JSON valide : '.$e->getMessage());
        }

        if (! is_array($decoded)) {
            throw new InvalidArgumentException('Le fichier JSON doit contenir un objet racine.');
        }

        $warnings = [];
        $format = is_string($decoded['format'] ?? null) ? $decoded['format'] : 'generic-json';
        $version = is_int($decoded['version'] ?? null) ? $decoded['version'] : 1;

        $sourceApp = null;
        if (is_array($decoded['app'] ?? null)) {
            $sourceApp = [
                'id' => is_string($decoded['app']['id'] ?? null) ? $decoded['app']['id'] : null,
                'name' => is_string($decoded['app']['name'] ?? null) ? $decoded['app']['name'] : null,
            ];
        }

        $databaseSettings = null;
        if (is_array($decoded['database_settings'] ?? null)) {
            $rawPolicy = $decoded['database_settings']['default_rules_policy'] ?? null;
            if ($rawPolicy === 'open' || $rawPolicy === 'deny') {
                $databaseSettings = [
                    'default_rules_policy' => $rawPolicy,
                ];
            }
        }

        $exportedAt = is_string($decoded['exported_at'] ?? null) ? $decoded['exported_at'] : null;

        /** @var array<string, array{name: string, schema: array{strict: bool, fields: array<int, array{name: string, type: string, required: bool, default?: mixed, description?: string|null}>}|null, rules: array{preset: string, list: string, get: string, create: string, update: string, delete: string}|null, records: array<int, array{id: string|null, data: array<string, mixed>, created_at: string|null, updated_at: string|null}>}> $normalizedByName */
        $normalizedByName = [];

        if (isset($decoded['collections']) && is_array($decoded['collections'])) {
            $rawCollections = $decoded['collections'];

            if (array_is_list($rawCollections)) {
                foreach ($rawCollections as $index => $entry) {
                    if (! is_array($entry) || ! is_string($entry['name'] ?? null)) {
                        throw new InvalidArgumentException("Entrée de collection invalide à l'index {$index} : la propriété « name » est requise.");
                    }

                    $name = $this->validateCollectionName($entry['name']);
                    $rawSchema = is_array($entry['schema'] ?? null) ? $entry['schema'] : null;
                    $schema = $this->engine->normalizeSchema($rawSchema);
                    $rules = $this->parseCollectionRules($name, $entry['rules'] ?? null);
                    $rawRecords = isset($entry['records']) && is_array($entry['records']) ? $entry['records'] : [];

                    $this->mergeParsedCollection($normalizedByName, $name, $schema, $rules, $rawRecords, $warnings);
                }
            } else {
                foreach ($rawCollections as $collectionName => $entry) {
                    if (! is_string($collectionName)) {
                        continue;
                    }

                    $name = $this->validateCollectionName($collectionName);
                    $rawSchema = is_array($entry) && is_array($entry['schema'] ?? null) ? $entry['schema'] : null;
                    $schema = $this->engine->normalizeSchema($rawSchema);
                    $rules = is_array($entry) ? $this->parseCollectionRules($name, $entry['rules'] ?? null) : null;
                    $rawRecords = is_array($entry) && isset($entry['records']) && is_array($entry['records'])
                        ? $entry['records']
                        : (is_array($entry) && array_is_list($entry) ? $entry : []);

                    $this->mergeParsedCollection($normalizedByName, $name, $schema, $rules, $rawRecords, $warnings);
                }
            }
        } else {
            // Support simplified map format: { "products": [ { ... }, ... ], "todos": [ ... ] }
            foreach ($decoded as $collectionName => $entries) {
                if (! is_string($collectionName) || ! is_array($entries) || ! array_is_list($entries)) {
                    throw new InvalidArgumentException(
                        'Format de fichier non reconnu : attendez un export Zenbase (clé « collections ») ou un objet associant chaque nom de collection à un tableau de documents.'
                    );
                }

                $name = $this->validateCollectionName($collectionName);
                $this->mergeParsedCollection($normalizedByName, $name, null, null, $entries, $warnings);
            }
        }

        if ($normalizedByName === []) {
            throw new InvalidArgumentException('Aucune collection exploitable trouvée dans le fichier importé.');
        }

        return [
            'format' => $format,
            'version' => $version,
            'source_app' => $sourceApp,
            'database_settings' => $databaseSettings,
            'exported_at' => $exportedAt,
            'warnings' => $warnings,
            'collections' => array_values($normalizedByName),
        ];
    }

    /**
     * Inspect an import file against the current application database to detect existing collections,
     * schema field overlaps/conflicts, and duplicate documents before importing.
     *
     * @param  array<string, array<int, string>>  $dedupeFields
     * @return array<string, mixed>
     */
    public function analyzeImport(
        App $app,
        string $rawJson,
        array $dedupeFields = [],
        bool $dedupeByContent = true,
    ): array {
        $this->tenantManager->connect($app);

        $parsed = $this->parseImportPayload($rawJson);
        $existingCollections = collect($this->engine->listCollections())->keyBy('name');

        $analyzedCollections = [];
        $totalIncomingRecords = 0;
        $totalDuplicateRecords = 0;
        $totalNewRecords = 0;
        $existingCollectionHits = 0;
        $collectionsWithRulesCount = 0;

        foreach ($parsed['collections'] as $collection) {
            $name = $collection['name'];
            $existingMeta = $existingCollections->get($name);
            $exists = is_array($existingMeta);

            if ($exists) {
                $existingCollectionHits++;
            }

            /** @var array{strict: bool, fields: array<int, array{name: string, type: string, required: bool, default?: mixed, description?: string|null}>}|null $existingSchema */
            $existingSchema = $exists ? ($existingMeta['schema'] ?? null) : null;
            $incomingSchema = $collection['schema'];

            $existingRules = $exists ? $this->engine->getCollectionRules($name) : null;
            $incomingRules = $collection['rules'];
            if ($incomingRules !== null) {
                $collectionsWithRulesCount++;
            }

            $schemaAnalysis = $this->analyzeSchemaOverlap($existingSchema, $incomingSchema);

            $collectionDedupeFields = $this->sanitizeDedupeFields($dedupeFields[$name] ?? []);
            $existingState = $exists
                ? $this->loadExistingCollectionIndex($name, $collectionDedupeFields)
                : ['ids' => [], 'content_hashes' => [], 'field_signatures' => [], 'count' => 0];

            $seenIds = $existingState['ids'];
            $seenHashes = $existingState['content_hashes'];
            $seenFieldSigs = $existingState['field_signatures'];

            $detectedFields = [];
            $duplicateById = 0;
            $duplicateByField = 0;
            $duplicateByContent = 0;
            $duplicateTotal = 0;
            $sampleDuplicates = [];

            foreach ($collection['records'] as $index => $record) {
                foreach (array_keys($record['data']) as $fieldName) {
                    if (preg_match('/^[a-zA-Z0-9_]+$/', $fieldName)) {
                        $detectedFields[$fieldName] = true;
                    }
                }

                $id = $record['id'];
                $contentHash = $this->canonicalHash($record['data']);
                $fieldSignature = $this->buildFieldSignature($record['data'], $collectionDedupeFields);

                $reasons = [];

                if ($id !== null && isset($seenIds[$id])) {
                    $duplicateById++;
                    $reasons[] = 'id';
                }

                if ($fieldSignature !== null && isset($seenFieldSigs[$fieldSignature])) {
                    $duplicateByField++;
                    $reasons[] = 'fields';
                }

                if ($dedupeByContent && isset($seenHashes[$contentHash])) {
                    $duplicateByContent++;
                    $reasons[] = 'content';
                }

                if ($reasons !== []) {
                    $duplicateTotal++;

                    if (count($sampleDuplicates) < 5) {
                        $sampleDuplicates[] = [
                            'index' => $index + 1,
                            'id' => $id,
                            'reasons' => $reasons,
                        ];
                    }
                } else {
                    if ($id !== null) {
                        $seenIds[$id] = true;
                    }
                    $seenHashes[$contentHash] = true;
                    if ($fieldSignature !== null) {
                        $seenFieldSigs[$fieldSignature] = true;
                    }
                }
            }

            $incomingCount = count($collection['records']);
            $newCount = max(0, $incomingCount - $duplicateTotal);

            $totalIncomingRecords += $incomingCount;
            $totalDuplicateRecords += $duplicateTotal;
            $totalNewRecords += $newCount;

            $detectedFieldList = array_keys($detectedFields);
            sort($detectedFieldList);

            $analyzedCollections[] = [
                'name' => $name,
                'exists' => $exists,
                'existing_count' => $existingState['count'],
                'incoming_count' => $incomingCount,
                'new_records_count' => $newCount,
                'duplicate_total_count' => $duplicateTotal,
                'duplicate_id_count' => $duplicateById,
                'duplicate_field_count' => $duplicateByField,
                'duplicate_content_count' => $duplicateByContent,
                'has_incoming_schema' => $incomingSchema !== null,
                'has_existing_schema' => $existingSchema !== null,
                'schema_analysis' => $schemaAnalysis,
                'has_incoming_rules' => $incomingRules !== null,
                'has_existing_rules' => $existingRules !== null,
                'incoming_rules_preset' => $incomingRules['preset'] ?? null,
                'existing_rules_preset' => $existingRules['preset'] ?? null,
                'rules_differs' => $incomingRules !== null && $existingRules !== null && $this->rulesDiffer($existingRules, $incomingRules),
                'detected_fields' => array_slice($detectedFieldList, 0, 50),
                'active_dedupe_fields' => $collectionDedupeFields,
                'sample_duplicates' => $sampleDuplicates,
            ];
        }

        return [
            'format' => $parsed['format'],
            'version' => $parsed['version'],
            'source_app' => $parsed['source_app'],
            'incoming_database_settings' => $parsed['database_settings'],
            'existing_database_settings' => $app->databaseSettings(),
            'exported_at' => $parsed['exported_at'],
            'warnings' => $parsed['warnings'],
            'summary' => [
                'collections_count' => count($analyzedCollections),
                'existing_collections_count' => $existingCollectionHits,
                'new_collections_count' => count($analyzedCollections) - $existingCollectionHits,
                'collections_with_rules_count' => $collectionsWithRulesCount,
                'incoming_records_count' => $totalIncomingRecords,
                'duplicate_records_count' => $totalDuplicateRecords,
                'new_records_count' => $totalNewRecords,
            ],
            'collections' => $analyzedCollections,
        ];
    }

    /**
     * Execute a validated database import with configurable collection, schema, rules, and duplicate-record handling.
     *
     * @param  array{
     *     selected_collections?: array<int, string>|null,
     *     collection_conflict_mode?: 'merge'|'skip'|'replace',
     *     schema_conflict_mode?: 'keep_existing'|'merge_fields'|'overwrite',
     *     rules_conflict_mode?: 'keep_existing'|'overwrite'|'skip',
     *     import_rules_policy?: bool,
     *     record_duplicate_mode?: 'skip'|'overwrite',
     *     dedupe_by_content?: bool,
     *     dedupe_fields?: array<string, array<int, string>>
     * }  $options
     * @return array{
     *     collections_created: int,
     *     collections_merged: int,
     *     collections_replaced: int,
     *     collections_skipped: int,
     *     schemas_updated: int,
     *     rules_updated: int,
     *     rules_policy_updated: bool,
     *     records_inserted: int,
     *     records_updated: int,
     *     records_skipped_duplicates: int,
     *     duplicates_by_id: int,
     *     duplicates_by_field: int,
     *     duplicates_by_content: int,
     *     details: array<int, array<string, mixed>>
     * }
     */
    public function executeImport(App $app, string $rawJson, array $options = []): array
    {
        $this->tenantManager->connect($app);

        $parsed = $this->parseImportPayload($rawJson);

        $selectedCollections = isset($options['selected_collections']) && $options['selected_collections'] !== []
            ? array_values(array_unique(array_map(fn (string $name): string => trim($name), $options['selected_collections'])))
            : null;

        $collectionConflictMode = $options['collection_conflict_mode'] ?? 'merge';
        $schemaConflictMode = $options['schema_conflict_mode'] ?? 'merge_fields';
        $rulesConflictMode = $options['rules_conflict_mode'] ?? 'keep_existing';
        $importRulesPolicy = (bool) ($options['import_rules_policy'] ?? false);
        $recordDuplicateMode = $options['record_duplicate_mode'] ?? 'skip';
        $dedupeByContent = (bool) ($options['dedupe_by_content'] ?? true);
        $dedupeFields = $options['dedupe_fields'] ?? [];

        $collectionsToProcess = array_values(array_filter(
            $parsed['collections'],
            fn (array $col): bool => $selectedCollections === null || in_array($col['name'], $selectedCollections, true),
        ));

        if ($collectionsToProcess === []) {
            throw new InvalidArgumentException('Veuillez sélectionner au moins une collection à importer.');
        }

        $report = [
            'collections_created' => 0,
            'collections_merged' => 0,
            'collections_replaced' => 0,
            'collections_skipped' => 0,
            'schemas_updated' => 0,
            'rules_updated' => 0,
            'rules_policy_updated' => false,
            'records_inserted' => 0,
            'records_updated' => 0,
            'records_skipped_duplicates' => 0,
            'duplicates_by_id' => 0,
            'duplicates_by_field' => 0,
            'duplicates_by_content' => 0,
            'details' => [],
        ];

        $existingCollections = collect($this->engine->listCollections())->keyBy('name');

        DB::connection('tenant')->transaction(function () use (
            $collectionsToProcess,
            $existingCollections,
            $collectionConflictMode,
            $schemaConflictMode,
            $rulesConflictMode,
            $recordDuplicateMode,
            $dedupeByContent,
            $dedupeFields,
            &$report,
        ): void {
            $db = DB::connection('tenant');

            foreach ($collectionsToProcess as $collection) {
                $name = $collection['name'];
                $incomingSchema = $collection['schema'];
                $incomingRules = $collection['rules'];
                $exists = $existingCollections->has($name);

                $colDetail = [
                    'name' => $name,
                    'action' => 'created',
                    'inserted' => 0,
                    'updated' => 0,
                    'skipped_duplicates' => 0,
                    'schema_action' => 'unchanged',
                    'rules_action' => 'unchanged',
                ];

                if ($exists && $collectionConflictMode === 'skip') {
                    $report['collections_skipped']++;
                    $colDetail['action'] = 'skipped';
                    $colDetail['skipped_duplicates'] = count($collection['records']);
                    $report['details'][] = $colDetail;

                    continue;
                }

                if ($exists && $collectionConflictMode === 'replace') {
                    $previousRules = $this->engine->getCollectionRules($name);

                    $this->engine->deleteCollection($name);
                    $this->engine->createCollection($name, $incomingSchema);
                    $report['collections_replaced']++;
                    $colDetail['action'] = 'replaced';
                    if ($incomingSchema !== null) {
                        $report['schemas_updated']++;
                        $colDetail['schema_action'] = 'replaced';
                    }

                    if ($rulesConflictMode === 'skip') {
                        if ($previousRules !== null) {
                            $this->engine->updateCollectionRules($name, $previousRules);
                            $colDetail['rules_action'] = 'kept';
                        } else {
                            $colDetail['rules_action'] = 'skipped';
                        }
                    } elseif ($rulesConflictMode === 'keep_existing' && $previousRules !== null) {
                        $this->engine->updateCollectionRules($name, $previousRules);
                        $colDetail['rules_action'] = 'kept';
                    } elseif ($incomingRules !== null) {
                        $this->engine->updateCollectionRules($name, $incomingRules);
                        $report['rules_updated']++;
                        $colDetail['rules_action'] = 'replaced';
                    }

                    $exists = false;
                } elseif (! $exists) {
                    $this->engine->createCollection($name, $incomingSchema);
                    $report['collections_created']++;
                    $colDetail['action'] = 'created';
                    if ($incomingSchema !== null) {
                        $report['schemas_updated']++;
                        $colDetail['schema_action'] = 'created';
                    }

                    if ($incomingRules !== null) {
                        if ($rulesConflictMode === 'skip') {
                            $colDetail['rules_action'] = 'skipped';
                        } else {
                            $this->engine->updateCollectionRules($name, $incomingRules);
                            $report['rules_updated']++;
                            $colDetail['rules_action'] = 'created';
                        }
                    }
                } else {
                    $report['collections_merged']++;
                    $colDetail['action'] = 'merged';

                    if ($incomingSchema !== null) {
                        $existingSchema = $this->engine->getCollectionSchema($name);

                        if ($schemaConflictMode === 'overwrite' || $existingSchema === null) {
                            $this->engine->updateCollectionSchema($name, $incomingSchema);
                            $report['schemas_updated']++;
                            $colDetail['schema_action'] = 'overwritten';
                        } elseif ($schemaConflictMode === 'merge_fields') {
                            $mergedSchema = $this->mergeSchemasWithoutDuplicates($existingSchema, $incomingSchema);
                            if ($mergedSchema !== $existingSchema) {
                                $this->engine->updateCollectionSchema($name, $mergedSchema);
                                $report['schemas_updated']++;
                                $colDetail['schema_action'] = 'merged';
                            }
                        }
                    }

                    if ($incomingRules !== null) {
                        if ($rulesConflictMode === 'skip') {
                            $colDetail['rules_action'] = 'skipped';
                        } else {
                            $existingRules = $this->engine->getCollectionRules($name);

                            if ($rulesConflictMode === 'overwrite' || $existingRules === null) {
                                $this->engine->updateCollectionRules($name, $incomingRules);
                                $report['rules_updated']++;
                                $colDetail['rules_action'] = $existingRules === null ? 'created' : 'overwritten';
                            } else {
                                $colDetail['rules_action'] = 'kept';
                            }
                        }
                    }
                }

                $collectionDedupeFields = $this->sanitizeDedupeFields($dedupeFields[$name] ?? []);
                $indexState = $exists
                    ? $this->loadExistingCollectionIndex($name, $collectionDedupeFields)
                    : ['ids' => [], 'content_hashes' => [], 'field_signatures' => [], 'count' => 0];

                /** @var array<string, string> $existingIdsMap */
                $existingIdsMap = $indexState['ids'];
                /** @var array<string, string> $existingContentMap */
                $existingContentMap = $indexState['content_hashes'];
                /** @var array<string, string> $existingFieldMap */
                $existingFieldMap = $indexState['field_signatures'];

                foreach ($collection['records'] as $record) {
                    $incomingId = $record['id'];
                    $contentHash = $this->canonicalHash($record['data']);
                    $fieldSignature = $this->buildFieldSignature($record['data'], $collectionDedupeFields);

                    $matchedExistingId = null;
                    $matchedById = false;
                    $matchedByField = false;
                    $matchedByContent = false;

                    if ($incomingId !== null && isset($existingIdsMap[$incomingId])) {
                        $matchedById = true;
                        $matchedExistingId = $existingIdsMap[$incomingId];
                    }

                    if ($fieldSignature !== null && isset($existingFieldMap[$fieldSignature])) {
                        $matchedByField = true;
                        $matchedExistingId ??= $existingFieldMap[$fieldSignature];
                    }

                    if ($dedupeByContent && isset($existingContentMap[$contentHash])) {
                        $matchedByContent = true;
                        $matchedExistingId ??= $existingContentMap[$contentHash];
                    }

                    $isDuplicate = $matchedById || $matchedByField || $matchedByContent;

                    if ($isDuplicate) {
                        if ($matchedById) {
                            $report['duplicates_by_id']++;
                        }
                        if ($matchedByField) {
                            $report['duplicates_by_field']++;
                        }
                        if ($matchedByContent) {
                            $report['duplicates_by_content']++;
                        }

                        if ($recordDuplicateMode === 'overwrite' && $matchedExistingId !== null) {
                            $updated = $this->engine->update($name, $matchedExistingId, $record['data'], true);
                            if ($updated !== null) {
                                $newHash = $this->canonicalHash($updated['data']);
                                $existingContentMap[$newHash] = $matchedExistingId;
                                $newFieldSig = $this->buildFieldSignature($updated['data'], $collectionDedupeFields);
                                if ($newFieldSig !== null) {
                                    $existingFieldMap[$newFieldSig] = $matchedExistingId;
                                }
                                $report['records_updated']++;
                                $colDetail['updated']++;
                            }
                        } else {
                            $report['records_skipped_duplicates']++;
                            $colDetail['skipped_duplicates']++;
                        }

                        continue;
                    }

                    $created = $this->engine->create($name, $record['data'], $incomingId);
                    $createdId = (string) $created['id'];

                    if ($record['created_at'] !== null || $record['updated_at'] !== null) {
                        $timestamps = [];
                        if ($record['created_at'] !== null) {
                            $timestamps['created_at'] = $record['created_at'];
                        }
                        if ($record['updated_at'] !== null) {
                            $timestamps['updated_at'] = $record['updated_at'];
                        }

                        $db->table('records')
                            ->where('collection', $name)
                            ->where('id', $createdId)
                            ->update($timestamps);
                    }

                    $existingIdsMap[$createdId] = $createdId;
                    $createdHash = $this->canonicalHash($created['data']);
                    $existingContentMap[$createdHash] = $createdId;
                    $createdFieldSig = $this->buildFieldSignature($created['data'], $collectionDedupeFields);
                    if ($createdFieldSig !== null) {
                        $existingFieldMap[$createdFieldSig] = $createdId;
                    }

                    $report['records_inserted']++;
                    $colDetail['inserted']++;
                }

                $report['details'][] = $colDetail;
            }
        });

        if (
            $importRulesPolicy
            && $rulesConflictMode !== 'skip'
            && $parsed['database_settings'] !== null
        ) {
            $incomingPolicy = $parsed['database_settings']['default_rules_policy'];
            $currentPolicy = $app->databaseSettings()['default_rules_policy'];

            if ($incomingPolicy !== $currentPolicy) {
                $settings = is_array($app->settings) ? $app->settings : [];
                $databaseSettings = is_array($settings['database'] ?? null) ? $settings['database'] : [];
                $databaseSettings['default_rules_policy'] = $incomingPolicy;
                $settings['database'] = $databaseSettings;

                $app->update(['settings' => $settings]);
                $report['rules_policy_updated'] = true;
            }
        }

        return $report;
    }

    /**
     * Merge a parsed collection into the normalized map, keeping warnings on duplicate collection definitions in the same file.
     *
     * @param  array<string, array{name: string, schema: array{strict: bool, fields: array<int, array{name: string, type: string, required: bool, default?: mixed, description?: string|null}>}|null, rules: array{preset: string, list: string, get: string, create: string, update: string, delete: string}|null, records: array<int, array{id: string|null, data: array<string, mixed>, created_at: string|null, updated_at: string|null}>}>  $normalizedByName
     * @param  array{strict: bool, fields: array<int, array{name: string, type: string, required: bool, default?: mixed, description?: string|null}>}|null  $schema
     * @param  array{preset: string, list: string, get: string, create: string, update: string, delete: string}|null  $rules
     * @param  array<int, mixed>  $rawRecords
     * @param  array<int, string>  $warnings
     */
    private function mergeParsedCollection(
        array &$normalizedByName,
        string $name,
        ?array $schema,
        ?array $rules,
        array $rawRecords,
        array &$warnings,
    ): void {
        $records = [];

        foreach ($rawRecords as $idx => $rawRecord) {
            if (! is_array($rawRecord)) {
                throw new InvalidArgumentException("Document invalide dans la collection « {$name} » (ligne ".($idx + 1).') : un objet JSON est attendu.');
            }

            $recordId = null;
            if (isset($rawRecord['id']) && is_string($rawRecord['id'])) {
                $candidateId = trim($rawRecord['id']);
                if ($candidateId !== '' && strlen($candidateId) <= 64 && preg_match('/^[a-zA-Z0-9_-]+$/', $candidateId)) {
                    $recordId = $candidateId;
                }
            }

            $createdAt = isset($rawRecord['created_at']) && is_string($rawRecord['created_at']) && trim($rawRecord['created_at']) !== ''
                ? trim($rawRecord['created_at'])
                : null;
            $updatedAt = isset($rawRecord['updated_at']) && is_string($rawRecord['updated_at']) && trim($rawRecord['updated_at']) !== ''
                ? trim($rawRecord['updated_at'])
                : null;

            if (isset($rawRecord['data']) && is_array($rawRecord['data'])) {
                $rawPayload = $rawRecord['data'];
            } else {
                $rawPayload = $rawRecord;
                unset($rawPayload['id'], $rawPayload['collection'], $rawPayload['created_at'], $rawPayload['updated_at']);
            }

            /** @var array<string, mixed> $payload */
            $payload = [];
            foreach ($rawPayload as $payloadKey => $payloadValue) {
                $payload[(string) $payloadKey] = $payloadValue;
            }

            $records[] = [
                'id' => $recordId,
                'data' => $payload,
                'created_at' => $createdAt,
                'updated_at' => $updatedAt,
            ];
        }

        if (isset($normalizedByName[$name])) {
            $warnings[] = "La collection « {$name} » apparaît plusieurs fois dans le fichier importé : ses entrées ont été fusionnées pour éviter les doublons.";

            $existingSchema = $normalizedByName[$name]['schema'];
            if ($schema !== null) {
                $normalizedByName[$name]['schema'] = $existingSchema !== null
                    ? $this->mergeSchemasWithoutDuplicates($existingSchema, $schema)
                    : $schema;
            }

            if ($rules !== null) {
                $normalizedByName[$name]['rules'] = $rules;
            }

            $normalizedByName[$name]['records'] = [
                ...$normalizedByName[$name]['records'],
                ...$records,
            ];

            return;
        }

        $normalizedByName[$name] = [
            'name' => $name,
            'schema' => $schema,
            'rules' => $rules,
            'records' => $records,
        ];
    }

    /**
     * Parse and validate optional collection security rules from an import entry.
     *
     * @return array{preset: string, list: string, get: string, create: string, update: string, delete: string}|null
     */
    private function parseCollectionRules(string $collectionName, mixed $rawRules): ?array
    {
        if ($rawRules === null) {
            return null;
        }

        if (! is_array($rawRules)) {
            throw new InvalidArgumentException("Règles de sécurité invalides sur la collection « {$collectionName} » : un objet JSON est attendu.");
        }

        if ($rawRules === []) {
            return null;
        }

        try {
            return $this->rulesService->normalizeAndValidate($rawRules);
        } catch (InvalidArgumentException $e) {
            throw new InvalidArgumentException("Règles de sécurité invalides sur la collection « {$collectionName} » : ".$e->getMessage());
        }
    }

    /**
     * Determine whether two normalized collection rule sets differ across CRUD operations.
     *
     * @param  array{preset: string, list: string, get: string, create: string, update: string, delete: string}  $existingRules
     * @param  array{preset: string, list: string, get: string, create: string, update: string, delete: string}  $incomingRules
     */
    private function rulesDiffer(array $existingRules, array $incomingRules): bool
    {
        foreach (CollectionRulesService::OPERATIONS as $operation) {
            if ($existingRules[$operation] !== $incomingRules[$operation]) {
                return true;
            }
        }

        return false;
    }

    /**
     * Validate a collection identifier from an import payload.
     */
    private function validateCollectionName(string $name): string
    {
        $clean = trim($name);

        if ($clean === '' || strlen($clean) > 64 || ! preg_match('/^[a-zA-Z0-9_-]+$/', $clean)) {
            throw new InvalidArgumentException("Nom de collection invalide dans le fichier : [{$name}]. Utilisez uniquement lettres, chiffres, tirets et underscores.");
        }

        return $clean;
    }

    /**
     * Load in-memory lookup indexes for existing records of a collection.
     *
     * @param  array<int, string>  $dedupeFields
     * @return array{ids: array<string, string>, content_hashes: array<string, string>, field_signatures: array<string, string>, count: int}
     */
    private function loadExistingCollectionIndex(string $collection, array $dedupeFields): array
    {
        $rows = DB::connection('tenant')
            ->table('records')
            ->where('collection', $collection)
            ->get(['id', 'data']);

        $ids = [];
        $contentHashes = [];
        $fieldSignatures = [];

        foreach ($rows as $row) {
            $id = (string) $row->id;
            $ids[$id] = $id;

            $decoded = is_string($row->data) ? json_decode($row->data, true) : (array) $row->data;
            $data = is_array($decoded) ? $decoded : [];

            $hash = $this->canonicalHash($data);
            $contentHashes[$hash] ??= $id;

            $sig = $this->buildFieldSignature($data, $dedupeFields);
            if ($sig !== null) {
                $fieldSignatures[$sig] ??= $id;
            }
        }

        return [
            'ids' => $ids,
            'content_hashes' => $contentHashes,
            'field_signatures' => $fieldSignatures,
            'count' => count($rows),
        ];
    }

    /**
     * Compare existing and incoming collection schemas to report duplicate, conflicting, and new fields.
     *
     * @param  array{strict: bool, fields: array<int, array{name: string, type: string, required: bool, default?: mixed, description?: string|null}>}|null  $existingSchema
     * @param  array{strict: bool, fields: array<int, array{name: string, type: string, required: bool, default?: mixed, description?: string|null}>}|null  $incomingSchema
     * @return array{
     *     existing_fields: array<int, string>,
     *     incoming_fields: array<int, string>,
     *     duplicate_fields: array<int, string>,
     *     new_fields: array<int, string>,
     *     conflicting_fields: array<int, array{name: string, existing_type: string, incoming_type: string, existing_required: bool, incoming_required: bool}>
     * }
     */
    private function analyzeSchemaOverlap(?array $existingSchema, ?array $incomingSchema): array
    {
        $existingByName = [];
        foreach ($existingSchema['fields'] ?? [] as $field) {
            $existingByName[$field['name']] = $field;
        }

        $incomingByName = [];
        foreach ($incomingSchema['fields'] ?? [] as $field) {
            $incomingByName[$field['name']] = $field;
        }

        $duplicateFields = [];
        $newFields = [];
        $conflictingFields = [];

        foreach ($incomingByName as $fieldName => $incomingField) {
            if (isset($existingByName[$fieldName])) {
                $duplicateFields[] = $fieldName;
                $existingField = $existingByName[$fieldName];

                if (
                    $existingField['type'] !== $incomingField['type']
                    || $existingField['required'] !== $incomingField['required']
                ) {
                    $conflictingFields[] = [
                        'name' => $fieldName,
                        'existing_type' => $existingField['type'],
                        'incoming_type' => $incomingField['type'],
                        'existing_required' => $existingField['required'],
                        'incoming_required' => $incomingField['required'],
                    ];
                }
            } else {
                $newFields[] = $fieldName;
            }
        }

        return [
            'existing_fields' => array_keys($existingByName),
            'incoming_fields' => array_keys($incomingByName),
            'duplicate_fields' => $duplicateFields,
            'new_fields' => $newFields,
            'conflicting_fields' => $conflictingFields,
        ];
    }

    /**
     * Merge incoming schema fields into an existing schema without duplicating existing field definitions.
     *
     * @param  array{strict: bool, fields: array<int, array{name: string, type: string, required: bool, default?: mixed, description?: string|null}>}  $existingSchema
     * @param  array{strict: bool, fields: array<int, array{name: string, type: string, required: bool, default?: mixed, description?: string|null}>}  $incomingSchema
     * @return array{strict: bool, fields: array<int, array{name: string, type: string, required: bool, default?: mixed, description?: string|null}>}
     */
    private function mergeSchemasWithoutDuplicates(array $existingSchema, array $incomingSchema): array
    {
        $fieldsByName = [];

        foreach ($existingSchema['fields'] as $field) {
            $fieldsByName[$field['name']] = $field;
        }

        foreach ($incomingSchema['fields'] as $field) {
            if (! isset($fieldsByName[$field['name']])) {
                $fieldsByName[$field['name']] = $field;
            }
        }

        return [
            'strict' => $existingSchema['strict'],
            'fields' => array_values($fieldsByName),
        ];
    }

    /**
     * Sanitize a list of field names used for field-level duplicate detection.
     *
     * @param  array<int, mixed>  $fields
     * @return array<int, string>
     */
    private function sanitizeDedupeFields(array $fields): array
    {
        $clean = [];

        foreach ($fields as $field) {
            if (! is_string($field)) {
                continue;
            }

            $trimmed = trim($field);
            if ($trimmed !== '' && preg_match('/^[a-zA-Z0-9_.]+$/', $trimmed)) {
                $clean[] = $trimmed;
            }
        }

        return array_values(array_unique($clean));
    }

    /**
     * Build a deterministic signature for a document based on user-selected unique fields.
     * Returns null if no fields are selected or any selected field is missing/null.
     *
     * @param  array<string, mixed>  $data
     * @param  array<int, string>  $fields
     */
    private function buildFieldSignature(array $data, array $fields): ?string
    {
        if ($fields === []) {
            return null;
        }

        $tuple = [];

        foreach ($fields as $field) {
            $value = data_get($data, $field);
            if ($value === null || $value === '') {
                return null;
            }

            if (is_string($value)) {
                $value = mb_strtolower(trim($value));
            } elseif (is_array($value)) {
                $value = $this->canonicalize($value);
            }

            $tuple[$field] = $value;
        }

        return hash('sha256', (string) json_encode($tuple, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * Compute a deterministic SHA-256 hash of a JSON document payload regardless of key ordering.
     *
     * @param  array<string, mixed>  $data
     */
    private function canonicalHash(array $data): string
    {
        $canonical = $this->canonicalize($data);

        return hash('sha256', (string) json_encode($canonical, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * Recursively sort associative array keys while preserving list ordering.
     */
    private function canonicalize(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (array_is_list($value)) {
            return array_map(fn (mixed $item): mixed => $this->canonicalize($item), $value);
        }

        ksort($value);

        foreach ($value as $k => $v) {
            $value[$k] = $this->canonicalize($v);
        }

        return $value;
    }
}
