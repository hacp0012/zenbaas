import { Head, Link, router, usePage } from '@inertiajs/react';
import {
    AlertTriangle,
    ArrowLeftRight,
    CheckCircle2,
    Database,
    Download,
    FileJson,
    FileUp,
    Layers,
    Lock,
    RefreshCw,
    ShieldCheck,
    Sparkles,
    Upload,
} from 'lucide-react';
import { useMemo, useRef, useState } from 'react';
import type { ChangeEvent, FormEvent } from 'react';
import {
    exportMethod,
    importMethod,
    previewImport,
} from '@/actions/App/Http/Controllers/Dashboard/AppDatabaseTransferController';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import type {
    ZenbaseApp,
    ZenbaseCollectionInfo,
    ZenbaseDatabaseSettings,
} from '@/types';

const RULE_PRESET_LABELS: Record<string, string> = {
    public_read_server_write: 'Public (lecture seule)',
    authenticated_full: 'Utilisateurs connectés',
    owner_only: 'Propriétaire uniquement',
    public_read_owner_write: 'Public lecture / Propriétaire écriture',
    server_only: 'Serveur uniquement',
    custom: 'Personnalisées',
};

function formatRulePreset(preset: string | null | undefined): string {
    if (!preset) {
        return 'Règles RLS';
    }

    return RULE_PRESET_LABELS[preset] ?? preset;
}

type SchemaConflictField = {
    name: string;
    existing_type: string;
    incoming_type: string;
    existing_required: boolean;
    incoming_required: boolean;
};

type AnalyzedCollection = {
    name: string;
    exists: boolean;
    existing_count: number;
    incoming_count: number;
    new_records_count: number;
    duplicate_total_count: number;
    duplicate_id_count: number;
    duplicate_field_count: number;
    duplicate_content_count: number;
    has_incoming_schema: boolean;
    has_existing_schema: boolean;
    schema_analysis: {
        existing_fields: string[];
        incoming_fields: string[];
        duplicate_fields: string[];
        new_fields: string[];
        conflicting_fields: SchemaConflictField[];
    };
    has_incoming_rules?: boolean;
    has_existing_rules?: boolean;
    incoming_rules_preset?: string | null;
    existing_rules_preset?: string | null;
    rules_differs?: boolean;
    detected_fields: string[];
    active_dedupe_fields: string[];
    sample_duplicates: Array<{
        index: number;
        id: string | null;
        reasons: string[];
    }>;
};

type ImportAnalysis = {
    format: string;
    version: number;
    source_app: { id: string | null; name: string | null } | null;
    incoming_database_settings?: ZenbaseDatabaseSettings | null;
    existing_database_settings?: ZenbaseDatabaseSettings;
    exported_at: string | null;
    warnings: string[];
    summary: {
        collections_count: number;
        existing_collections_count: number;
        new_collections_count: number;
        collections_with_rules_count?: number;
        incoming_records_count: number;
        duplicate_records_count: number;
        new_records_count: number;
    };
    collections: AnalyzedCollection[];
};

type ImportReport = {
    collections_created: number;
    collections_merged: number;
    collections_replaced: number;
    collections_skipped: number;
    schemas_updated: number;
    rules_updated?: number;
    rules_policy_updated?: boolean;
    records_inserted: number;
    records_updated: number;
    records_skipped_duplicates: number;
    duplicates_by_id: number;
    duplicates_by_field: number;
    duplicates_by_content: number;
    details: Array<{
        name: string;
        action: string;
        inserted: number;
        updated: number;
        skipped_duplicates: number;
        schema_action: string;
        rules_action?: string;
    }>;
};

function getXsrfToken(): string {
    const match = document.cookie
        .split('; ')
        .find((row) => row.startsWith('XSRF-TOKEN='));

    return match ? decodeURIComponent(match.split('=')[1] ?? '') : '';
}

export default function AppDatabaseImportExport({
    app,
    collections,
    databaseSettings,
}: {
    app: ZenbaseApp;
    collections: ZenbaseCollectionInfo[];
    databaseSettings?: ZenbaseDatabaseSettings;
}) {
    const page = usePage<{
        flash?: { importReport?: ImportReport | null };
        errors?: Record<string, string>;
    }>();
    const importReport = page.props.flash?.importReport ?? null;

    // --- Export state ---
    const [selectedExportCollections, setSelectedExportCollections] = useState<
        string[]
    >(() => collections.map((c) => c.name));
    const [includeSchemas, setIncludeSchemas] = useState(true);
    const [includeRules, setIncludeRules] = useState(true);

    // --- Import state ---
    const fileInputRef = useRef<HTMLInputElement | null>(null);
    const [importFile, setImportFile] = useState<File | null>(null);
    const [analyzing, setAnalyzing] = useState(false);
    const [analysisError, setAnalysisError] = useState<string | null>(null);
    const [analysis, setAnalysis] = useState<ImportAnalysis | null>(null);
    const [selectedImportCollections, setSelectedImportCollections] = useState<
        string[]
    >([]);
    const [dedupeFields, setDedupeFields] = useState<Record<string, string[]>>(
        {},
    );
    const [dedupeByContent, setDedupeByContent] = useState(true);
    const [collectionConflictMode, setCollectionConflictMode] = useState<
        'merge' | 'skip' | 'replace'
    >('merge');
    const [schemaConflictMode, setSchemaConflictMode] = useState<
        'keep_existing' | 'merge_fields' | 'overwrite'
    >('merge_fields');
    const [rulesConflictMode, setRulesConflictMode] = useState<
        'keep_existing' | 'overwrite' | 'skip'
    >('keep_existing');
    const [importRulesPolicy, setImportRulesPolicy] = useState(true);
    const [recordDuplicateMode, setRecordDuplicateMode] = useState<
        'skip' | 'overwrite'
    >('skip');
    const [importing, setImporting] = useState(false);

    const exportStats = useMemo(() => {
        const selectedSet = new Set(selectedExportCollections);
        let recordsCount = 0;
        let rulesCount = 0;

        for (const col of collections) {
            if (selectedSet.has(col.name)) {
                recordsCount += col.count;
                if (col.rules) {
                    rulesCount += 1;
                }
            }
        }

        return {
            selectedCount: selectedExportCollections.length,
            totalCount: collections.length,
            recordsCount,
            rulesCount,
        };
    }, [collections, selectedExportCollections]);

    function toggleExportCollection(name: string, checked: boolean) {
        setSelectedExportCollections((prev) => {
            if (checked) {
                return prev.includes(name) ? prev : [...prev, name];
            }

            return prev.filter((item) => item !== name);
        });
    }

    function handleSelectAllExport() {
        setSelectedExportCollections(collections.map((c) => c.name));
    }

    function handleClearAllExport() {
        setSelectedExportCollections([]);
    }

    function handleExportDownload() {
        if (selectedExportCollections.length === 0) {
            return;
        }

        const params = new URLSearchParams();
        for (const name of selectedExportCollections) {
            params.append('collections[]', name);
        }
        params.set('include_schemas', includeSchemas ? '1' : '0');
        params.set('include_rules', includeRules ? '1' : '0');

        const url = `${exportMethod.url(app.id)}?${params.toString()}`;
        window.location.assign(url);
    }

    async function runPreviewAnalysis(
        file: File,
        nextDedupeFields: Record<string, string[]>,
        nextDedupeByContent: boolean,
        resetSelection = false,
    ) {
        setAnalyzing(true);
        setAnalysisError(null);

        try {
            const formData = new FormData();
            formData.append('file', file);
            formData.append(
                'dedupe_by_content',
                nextDedupeByContent ? '1' : '0',
            );
            formData.append('dedupe_fields', JSON.stringify(nextDedupeFields));

            const response = await fetch(previewImport.url(app.id), {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'X-XSRF-TOKEN': getXsrfToken(),
                },
                credentials: 'same-origin',
                body: formData,
            });

            const json = (await response.json()) as ImportAnalysis & {
                message?: string;
            };

            if (!response.ok) {
                setAnalysis(null);
                setAnalysisError(
                    json.message ??
                        "Impossible d'analyser le fichier JSON sélectionné.",
                );

                return;
            }

            setAnalysis(json);

            if (resetSelection) {
                setSelectedImportCollections(
                    json.collections.map((c) => c.name),
                );
            }
        } catch {
            setAnalysis(null);
            setAnalysisError(
                'Erreur réseau lors de la vérification du fichier JSON.',
            );
        } finally {
            setAnalyzing(false);
        }
    }

    function handleFileChange(e: ChangeEvent<HTMLInputElement>) {
        const file = e.target.files?.[0] ?? null;
        setImportFile(file);
        setAnalysis(null);
        setAnalysisError(null);
        setDedupeFields({});

        if (file) {
            void runPreviewAnalysis(file, {}, dedupeByContent, true);
        }
    }

    function toggleImportCollection(name: string, checked: boolean) {
        setSelectedImportCollections((prev) => {
            if (checked) {
                return prev.includes(name) ? prev : [...prev, name];
            }

            return prev.filter((item) => item !== name);
        });
    }

    function toggleDedupeField(collectionName: string, fieldName: string) {
        const current = dedupeFields[collectionName] ?? [];
        const updatedCollectionFields = current.includes(fieldName)
            ? current.filter((f) => f !== fieldName)
            : [...current, fieldName];

        const nextMap: Record<string, string[]> = {
            ...dedupeFields,
            [collectionName]: updatedCollectionFields,
        };

        if (updatedCollectionFields.length === 0) {
            delete nextMap[collectionName];
        }

        setDedupeFields(nextMap);

        if (importFile) {
            void runPreviewAnalysis(
                importFile,
                nextMap,
                dedupeByContent,
                false,
            );
        }
    }

    function handleToggleDedupeByContent(checked: boolean) {
        setDedupeByContent(checked);

        if (importFile) {
            void runPreviewAnalysis(importFile, dedupeFields, checked, false);
        }
    }

    function handleExecuteImport(e: FormEvent) {
        e.preventDefault();

        if (!importFile || selectedImportCollections.length === 0) {
            return;
        }

        const formData = new FormData();
        formData.append('file', importFile);
        for (const name of selectedImportCollections) {
            formData.append('selected_collections[]', name);
        }
        formData.append('collection_conflict_mode', collectionConflictMode);
        formData.append('schema_conflict_mode', schemaConflictMode);
        formData.append('rules_conflict_mode', rulesConflictMode);
        formData.append(
            'import_rules_policy',
            importRulesPolicy && rulesConflictMode !== 'skip' ? '1' : '0',
        );
        formData.append('record_duplicate_mode', recordDuplicateMode);
        formData.append('dedupe_by_content', dedupeByContent ? '1' : '0');
        formData.append('dedupe_fields', JSON.stringify(dedupeFields));

        setImporting(true);
        router.post(importMethod.url(app.id), formData, {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => {
                setImportFile(null);
                setAnalysis(null);
                setDedupeFields({});
                if (fileInputRef.current) {
                    fileInputRef.current.value = '';
                }
            },
            onFinish: () => {
                setImporting(false);
            },
        });
    }

    return (
        <>
            <Head title={`Import & Export Base de données — ${app.name}`} />

            <div className="space-y-6">
                {/* Page Header */}
                <div className="flex flex-wrap items-center justify-between gap-4">
                    <div>
                        <h2 className="flex items-center gap-2 text-lg font-semibold tracking-tight">
                            <ArrowLeftRight className="size-5 text-emerald-600 dark:text-emerald-400" />
                            Import &amp; Export de la Base de données
                        </h2>
                        <p className="mt-0.5 text-sm text-muted-foreground">
                            Exportez sélectivement vos collections en JSON ou
                            importez une sauvegarde avec vérification des
                            collections, des champs de schéma et protection
                            anti-doublons.
                        </p>
                    </div>
                    <Button variant="outline" size="sm" asChild>
                        <Link href={`/dashboard/apps/${app.id}/database`}>
                            <Database className="mr-2 size-4" />
                            Explorateur NoSQL
                        </Link>
                    </Button>
                </div>

                {/* Last Import Report Banner */}
                {importReport && (
                    <Card className="border-emerald-500/30 bg-emerald-500/5">
                        <CardHeader className="pb-3">
                            <CardTitle className="flex items-center gap-2 text-base text-emerald-700 dark:text-emerald-300">
                                <CheckCircle2 className="size-5" />
                                Rapport de la dernière importation
                            </CardTitle>
                            <CardDescription>
                                {importReport.records_inserted} document(s)
                                inséré(s), {importReport.records_updated} mis à
                                jour, {importReport.records_skipped_duplicates}{' '}
                                doublon(s) ignoré(s)
                                {(importReport.rules_updated ?? 0) > 0
                                    ? ` et ${importReport.rules_updated} règle(s) de sécurité appliquée(s)`
                                    : ''}
                                {importReport.rules_policy_updated
                                    ? ' (politique DB mise à jour)'
                                    : ''}
                                .
                            </CardDescription>
                        </CardHeader>
                        <CardContent className="space-y-3">
                            <div className="grid gap-2.5 sm:grid-cols-5">
                                <div className="rounded-lg border bg-background/80 p-3">
                                    <div className="text-[11px] text-muted-foreground">
                                        Collections créées / fusionnées
                                    </div>
                                    <div className="mt-1 font-mono text-base font-semibold">
                                        {importReport.collections_created} /{' '}
                                        {importReport.collections_merged}
                                    </div>
                                </div>
                                <div className="rounded-lg border bg-background/80 p-3">
                                    <div className="text-[11px] text-muted-foreground">
                                        Documents insérés
                                    </div>
                                    <div className="mt-1 font-mono text-base font-semibold text-emerald-600 dark:text-emerald-400">
                                        {importReport.records_inserted}
                                    </div>
                                </div>
                                <div className="rounded-lg border bg-background/80 p-3">
                                    <div className="text-[11px] text-muted-foreground">
                                        Documents mis à jour
                                    </div>
                                    <div className="mt-1 font-mono text-base font-semibold text-blue-600 dark:text-blue-400">
                                        {importReport.records_updated}
                                    </div>
                                </div>
                                <div className="rounded-lg border bg-background/80 p-3">
                                    <div className="text-[11px] text-muted-foreground">
                                        Doublons évités
                                    </div>
                                    <div className="mt-1 font-mono text-base font-semibold text-amber-600 dark:text-amber-400">
                                        {
                                            importReport.records_skipped_duplicates
                                        }
                                    </div>
                                </div>
                                <div className="rounded-lg border bg-background/80 p-3">
                                    <div className="text-[11px] text-muted-foreground">
                                        Règles RLS appliquées
                                    </div>
                                    <div className="mt-1 font-mono text-base font-semibold text-violet-600 dark:text-violet-400">
                                        {importReport.rules_updated ?? 0}
                                    </div>
                                </div>
                            </div>

                            {importReport.details.length > 0 && (
                                <div className="flex flex-wrap gap-2">
                                    {importReport.details.map((item) => (
                                        <Badge
                                            key={item.name}
                                            variant="secondary"
                                            className="font-mono text-xs"
                                        >
                                            {item.name}: +{item.inserted}
                                            {item.updated > 0
                                                ? `, ~${item.updated}`
                                                : ''}
                                            {item.skipped_duplicates > 0
                                                ? `, ${item.skipped_duplicates} doublon(s)`
                                                : ''}
                                            {item.rules_action &&
                                            item.rules_action !== 'unchanged' &&
                                            item.rules_action !== 'skipped'
                                                ? `, RLS:${item.rules_action}`
                                                : ''}
                                        </Badge>
                                    ))}
                                </div>
                            )}
                        </CardContent>
                    </Card>
                )}

                <div className="grid gap-6 lg:grid-cols-12">
                    {/* LEFT: Selective Export */}
                    <Card className="lg:col-span-5">
                        <CardHeader>
                            <CardTitle className="flex items-center gap-2 text-base">
                                <Download className="size-4 text-emerald-600 dark:text-emerald-400" />
                                Exportation sélective (JSON)
                            </CardTitle>
                            <CardDescription>
                                Sélectionnez exactement les collections à
                                inclure dans l&apos;archive JSON téléchargeable.
                            </CardDescription>
                        </CardHeader>
                        <CardContent className="space-y-4">
                            {collections.length === 0 ? (
                                <div className="rounded-xl border border-dashed p-6 text-center text-sm text-muted-foreground">
                                    Aucune collection disponible dans cette
                                    application pour le moment.
                                </div>
                            ) : (
                                <>
                                    <div className="flex items-center justify-between gap-2 text-xs">
                                        <span className="text-muted-foreground">
                                            {exportStats.selectedCount} /{' '}
                                            {exportStats.totalCount}{' '}
                                            collection(s) ·{' '}
                                            <strong className="font-mono text-foreground">
                                                {exportStats.recordsCount}
                                            </strong>{' '}
                                            document(s)
                                        </span>
                                        <div className="flex items-center gap-2">
                                            <button
                                                type="button"
                                                onClick={handleSelectAllExport}
                                                className="font-medium text-emerald-600 hover:underline dark:text-emerald-400"
                                            >
                                                Tout cocher
                                            </button>
                                            <span className="text-muted-foreground">
                                                ·
                                            </span>
                                            <button
                                                type="button"
                                                onClick={handleClearAllExport}
                                                className="text-muted-foreground hover:text-foreground hover:underline"
                                            >
                                                Tout décocher
                                            </button>
                                        </div>
                                    </div>

                                    <div className="max-h-80 space-y-2 overflow-y-auto pr-1">
                                        {collections.map((collection) => {
                                            const checked =
                                                selectedExportCollections.includes(
                                                    collection.name,
                                                );

                                            return (
                                                <label
                                                    key={collection.name}
                                                    htmlFor={`export-col-${collection.name}`}
                                                    className={`flex cursor-pointer items-center justify-between gap-3 rounded-xl border px-3.5 py-2.5 transition ${
                                                        checked
                                                            ? 'border-emerald-500/40 bg-emerald-500/5'
                                                            : 'border-border/60 bg-muted/20 hover:bg-muted/40'
                                                    }`}
                                                >
                                                    <div className="flex min-w-0 items-center gap-3">
                                                        <Checkbox
                                                            id={`export-col-${collection.name}`}
                                                            checked={checked}
                                                            onCheckedChange={(
                                                                val,
                                                            ) =>
                                                                toggleExportCollection(
                                                                    collection.name,
                                                                    val ===
                                                                        true,
                                                                )
                                                            }
                                                        />
                                                        <div className="min-w-0">
                                                            <div className="truncate font-mono text-xs font-semibold">
                                                                {
                                                                    collection.name
                                                                }
                                                            </div>
                                                            <div className="mt-0.5 flex flex-wrap items-center gap-x-2 gap-y-0.5 text-[11px] text-muted-foreground">
                                                                {collection.schema ? (
                                                                    <span className="inline-flex items-center gap-1 text-emerald-600 dark:text-emerald-400">
                                                                        <ShieldCheck className="size-3" />
                                                                        Schéma (
                                                                        {
                                                                            collection
                                                                                .schema
                                                                                .fields
                                                                                .length
                                                                        }{' '}
                                                                        champs)
                                                                    </span>
                                                                ) : (
                                                                    <span>
                                                                        Schema-less
                                                                    </span>
                                                                )}
                                                                {collection.rules && (
                                                                    <span className="inline-flex items-center gap-1 text-violet-600 dark:text-violet-400">
                                                                        <Lock className="size-3" />
                                                                        {formatRulePreset(
                                                                            collection
                                                                                .rules
                                                                                .preset,
                                                                        )}
                                                                    </span>
                                                                )}
                                                            </div>
                                                        </div>
                                                    </div>
                                                    <Badge
                                                        variant="secondary"
                                                        className="shrink-0 font-mono text-[11px]"
                                                    >
                                                        {collection.count} docs
                                                    </Badge>
                                                </label>
                                            );
                                        })}
                                    </div>

                                    <div className="space-y-2">
                                        <label
                                            htmlFor="export-include-schemas"
                                            className="flex cursor-pointer items-center gap-2.5 rounded-lg bg-muted/40 px-3 py-2.5 text-xs"
                                        >
                                            <Checkbox
                                                id="export-include-schemas"
                                                checked={includeSchemas}
                                                onCheckedChange={(val) =>
                                                    setIncludeSchemas(
                                                        val === true,
                                                    )
                                                }
                                            />
                                            <span>
                                                Inclure les définitions de
                                                schémas des collections dans le
                                                fichier JSON
                                            </span>
                                        </label>

                                        <label
                                            htmlFor="export-include-rules"
                                            className="flex cursor-pointer items-start gap-2.5 rounded-lg bg-muted/40 px-3 py-2.5 text-xs"
                                        >
                                            <Checkbox
                                                id="export-include-rules"
                                                checked={includeRules}
                                                onCheckedChange={(val) =>
                                                    setIncludeRules(
                                                        val === true,
                                                    )
                                                }
                                                className="mt-0.5"
                                            />
                                            <span className="leading-relaxed">
                                                Inclure les règles de sécurité
                                                (RLS) des collections (
                                                <strong className="font-mono">
                                                    {exportStats.rulesCount}
                                                </strong>{' '}
                                                configurée
                                                {exportStats.rulesCount > 1
                                                    ? 's'
                                                    : ''}
                                                ) et la politique par défaut (
                                                <span className="font-mono">
                                                    {databaseSettings?.default_rules_policy ===
                                                    'deny'
                                                        ? 'deny'
                                                        : 'open'}
                                                </span>
                                                )
                                            </span>
                                        </label>
                                    </div>

                                    <Button
                                        type="button"
                                        className="w-full"
                                        disabled={
                                            selectedExportCollections.length ===
                                            0
                                        }
                                        onClick={handleExportDownload}
                                    >
                                        <FileJson className="mr-2 size-4" />
                                        Exporter ({
                                            exportStats.selectedCount
                                        }{' '}
                                        collection
                                        {exportStats.selectedCount > 1
                                            ? 's'
                                            : ''}
                                        ) en JSON
                                    </Button>
                                </>
                            )}
                        </CardContent>
                    </Card>

                    {/* RIGHT: Import with Verification & Deduplication */}
                    <Card className="lg:col-span-7">
                        <CardHeader>
                            <CardTitle className="flex items-center gap-2 text-base">
                                <Upload className="size-4 text-emerald-600 dark:text-emerald-400" />
                                Importation &amp; Vérification anti-doublons
                            </CardTitle>
                            <CardDescription>
                                Chargez un fichier JSON exporté depuis Zenbase
                                (ou un JSON de collections compatible). Zenbase
                                vérifie automatiquement les collections
                                existantes, les champs de schéma et les
                                documents en doublon avant l&apos;import.
                            </CardDescription>
                        </CardHeader>
                        <CardContent>
                            <form
                                onSubmit={handleExecuteImport}
                                className="space-y-5"
                            >
                                {/* File picker */}
                                <div className="space-y-2">
                                    <Label htmlFor="db-import-file">
                                        Fichier JSON de base de données (max 20
                                        Mo)
                                    </Label>
                                    <div className="flex flex-wrap items-center gap-3 rounded-xl border border-dashed bg-muted/20 p-4">
                                        <input
                                            ref={fileInputRef}
                                            id="db-import-file"
                                            type="file"
                                            accept=".json,application/json"
                                            onChange={handleFileChange}
                                            className="block flex-1 text-xs text-muted-foreground file:mr-3 file:rounded-lg file:border-0 file:bg-emerald-600 file:px-3 file:py-1.5 file:text-xs file:font-medium file:text-white hover:file:bg-emerald-700"
                                        />
                                        {importFile && (
                                            <Button
                                                type="button"
                                                variant="outline"
                                                size="sm"
                                                disabled={analyzing}
                                                onClick={() =>
                                                    void runPreviewAnalysis(
                                                        importFile,
                                                        dedupeFields,
                                                        dedupeByContent,
                                                        false,
                                                    )
                                                }
                                            >
                                                <RefreshCw
                                                    className={`mr-1.5 size-3.5 ${analyzing ? 'animate-spin' : ''}`}
                                                />
                                                Ré-analyser
                                            </Button>
                                        )}
                                    </div>
                                    {(analysisError ||
                                        page.props.errors?.file) && (
                                        <div className="flex items-start gap-2 rounded-lg bg-red-500/10 p-3 text-xs text-red-700 dark:text-red-300">
                                            <AlertTriangle className="mt-0.5 size-4 shrink-0" />
                                            <span>
                                                {analysisError ??
                                                    page.props.errors?.file}
                                            </span>
                                        </div>
                                    )}
                                </div>

                                {analyzing && (
                                    <div className="flex items-center gap-2 rounded-xl border bg-muted/30 p-4 text-xs text-muted-foreground">
                                        <RefreshCw className="size-4 animate-spin text-emerald-500" />
                                        Analyse des collections, des schémas et
                                        détection des doublons en cours...
                                    </div>
                                )}

                                {/* Analysis Results */}
                                {analysis && !analyzing && (
                                    <div className="space-y-5">
                                        {analysis.warnings.length > 0 && (
                                            <div className="space-y-1 rounded-xl bg-amber-500/10 p-3.5 text-xs text-amber-800 dark:text-amber-200">
                                                {analysis.warnings.map(
                                                    (warning, idx) => (
                                                        <div
                                                            key={idx}
                                                            className="flex items-start gap-2"
                                                        >
                                                            <AlertTriangle className="mt-0.5 size-3.5 shrink-0" />
                                                            <span>
                                                                {warning}
                                                            </span>
                                                        </div>
                                                    ),
                                                )}
                                            </div>
                                        )}

                                        {/* Summary Metrics */}
                                        <div className="grid gap-2.5 sm:grid-cols-4">
                                            <div className="rounded-xl border bg-muted/20 p-3">
                                                <div className="text-[11px] text-muted-foreground">
                                                    Collections
                                                </div>
                                                <div className="mt-1 font-mono text-sm font-semibold">
                                                    {
                                                        analysis.summary
                                                            .collections_count
                                                    }{' '}
                                                    <span className="text-[11px] font-normal text-muted-foreground">
                                                        (
                                                        {
                                                            analysis.summary
                                                                .existing_collections_count
                                                        }{' '}
                                                        existantes)
                                                    </span>
                                                </div>
                                            </div>
                                            <div className="rounded-xl border bg-muted/20 p-3">
                                                <div className="text-[11px] text-muted-foreground">
                                                    Documents analysés
                                                </div>
                                                <div className="mt-1 font-mono text-sm font-semibold">
                                                    {
                                                        analysis.summary
                                                            .incoming_records_count
                                                    }
                                                </div>
                                            </div>
                                            <div className="rounded-xl border bg-emerald-500/5 p-3">
                                                <div className="text-[11px] text-muted-foreground">
                                                    Nouveaux documents
                                                </div>
                                                <div className="mt-1 font-mono text-sm font-semibold text-emerald-600 dark:text-emerald-400">
                                                    {
                                                        analysis.summary
                                                            .new_records_count
                                                    }
                                                </div>
                                            </div>
                                            <div className="rounded-xl border bg-amber-500/5 p-3">
                                                <div className="text-[11px] text-muted-foreground">
                                                    Doublons détectés
                                                </div>
                                                <div className="mt-1 font-mono text-sm font-semibold text-amber-600 dark:text-amber-400">
                                                    {
                                                        analysis.summary
                                                            .duplicate_records_count
                                                    }
                                                </div>
                                            </div>
                                        </div>

                                        {/* Per-collection Verification & Unique Field Deduplication */}
                                        <div className="space-y-3">
                                            <div className="flex items-center justify-between">
                                                <Label className="text-xs font-semibold tracking-wider text-muted-foreground uppercase">
                                                    Collections détectées &amp;
                                                    vérification des champs
                                                </Label>
                                                <span className="text-xs text-muted-foreground">
                                                    {
                                                        selectedImportCollections.length
                                                    }{' '}
                                                    /
                                                    {
                                                        analysis.collections
                                                            .length
                                                    }{' '}
                                                    sélectionnée(s)
                                                </span>
                                            </div>

                                            <div className="max-h-96 space-y-3 overflow-y-auto pr-1">
                                                {analysis.collections.map(
                                                    (col) => {
                                                        const checked =
                                                            selectedImportCollections.includes(
                                                                col.name,
                                                            );
                                                        const activeFields =
                                                            dedupeFields[
                                                                col.name
                                                            ] ?? [];

                                                        return (
                                                            <div
                                                                key={col.name}
                                                                className={`space-y-3 rounded-xl border p-3.5 transition ${
                                                                    checked
                                                                        ? 'border-emerald-500/30 bg-background'
                                                                        : 'border-border/50 bg-muted/20 opacity-70'
                                                                }`}
                                                            >
                                                                <div className="flex flex-wrap items-start justify-between gap-2">
                                                                    <label
                                                                        htmlFor={`import-col-${col.name}`}
                                                                        className="flex cursor-pointer items-center gap-2.5"
                                                                    >
                                                                        <Checkbox
                                                                            id={`import-col-${col.name}`}
                                                                            checked={
                                                                                checked
                                                                            }
                                                                            onCheckedChange={(
                                                                                val,
                                                                            ) =>
                                                                                toggleImportCollection(
                                                                                    col.name,
                                                                                    val ===
                                                                                        true,
                                                                                )
                                                                            }
                                                                        />
                                                                        <Layers className="size-4 text-muted-foreground" />
                                                                        <span className="font-mono text-xs font-semibold">
                                                                            {
                                                                                col.name
                                                                            }
                                                                        </span>
                                                                    </label>

                                                                    <div className="flex flex-wrap items-center gap-1.5">
                                                                        {col.exists ? (
                                                                            <Badge
                                                                                variant="outline"
                                                                                className="border-amber-500/40 bg-amber-500/10 text-[10px] text-amber-700 dark:text-amber-300"
                                                                            >
                                                                                Existante
                                                                                (
                                                                                {
                                                                                    col.existing_count
                                                                                }{' '}
                                                                                docs)
                                                                            </Badge>
                                                                        ) : (
                                                                            <Badge className="bg-emerald-500/15 text-[10px] text-emerald-700 hover:bg-emerald-500/15 dark:text-emerald-300">
                                                                                Nouvelle
                                                                                collection
                                                                            </Badge>
                                                                        )}
                                                                        <Badge
                                                                            variant="secondary"
                                                                            className="font-mono text-[10px]"
                                                                        >
                                                                            +
                                                                            {
                                                                                col.new_records_count
                                                                            }{' '}
                                                                            nouveau(x)
                                                                        </Badge>
                                                                        {col.duplicate_total_count >
                                                                            0 && (
                                                                            <Badge
                                                                                variant="outline"
                                                                                className="border-amber-500/40 font-mono text-[10px] text-amber-700 dark:text-amber-300"
                                                                            >
                                                                                {
                                                                                    col.duplicate_total_count
                                                                                }{' '}
                                                                                doublon(s)
                                                                            </Badge>
                                                                        )}
                                                                    </div>
                                                                </div>

                                                                {/* Duplicate breakdown */}
                                                                {col.duplicate_total_count >
                                                                    0 && (
                                                                    <div className="flex flex-wrap gap-2 text-[11px] text-muted-foreground">
                                                                        {col.duplicate_id_count >
                                                                            0 && (
                                                                            <span>
                                                                                •{' '}
                                                                                {
                                                                                    col.duplicate_id_count
                                                                                }{' '}
                                                                                par
                                                                                ID
                                                                            </span>
                                                                        )}
                                                                        {col.duplicate_field_count >
                                                                            0 && (
                                                                            <span>
                                                                                •{' '}
                                                                                {
                                                                                    col.duplicate_field_count
                                                                                }{' '}
                                                                                par
                                                                                champ(s)
                                                                                unique(s)
                                                                            </span>
                                                                        )}
                                                                        {col.duplicate_content_count >
                                                                            0 && (
                                                                            <span>
                                                                                •{' '}
                                                                                {
                                                                                    col.duplicate_content_count
                                                                                }{' '}
                                                                                par
                                                                                contenu
                                                                                identique
                                                                            </span>
                                                                        )}
                                                                    </div>
                                                                )}

                                                                {/* Schema field checks */}
                                                                {col.has_incoming_schema && (
                                                                    <div className="rounded-lg bg-muted/40 px-3 py-2 text-[11px]">
                                                                        <div className="flex flex-wrap items-center gap-2">
                                                                            <ShieldCheck className="size-3.5 text-emerald-600 dark:text-emerald-400" />
                                                                            <span className="font-medium">
                                                                                Schéma
                                                                                détecté
                                                                                :
                                                                            </span>
                                                                            <span>
                                                                                {
                                                                                    col
                                                                                        .schema_analysis
                                                                                        .new_fields
                                                                                        .length
                                                                                }{' '}
                                                                                nouveau(x)
                                                                                champ(s)
                                                                            </span>
                                                                            {col
                                                                                .schema_analysis
                                                                                .duplicate_fields
                                                                                .length >
                                                                                0 && (
                                                                                <span className="text-muted-foreground">
                                                                                    ·{' '}
                                                                                    {
                                                                                        col
                                                                                            .schema_analysis
                                                                                            .duplicate_fields
                                                                                            .length
                                                                                    }{' '}
                                                                                    champ(s)
                                                                                    déjà
                                                                                    existant(s)
                                                                                </span>
                                                                            )}
                                                                            {col
                                                                                .schema_analysis
                                                                                .conflicting_fields
                                                                                .length >
                                                                                0 && (
                                                                                <span className="font-medium text-amber-600 dark:text-amber-400">
                                                                                    ·{' '}
                                                                                    {
                                                                                        col
                                                                                            .schema_analysis
                                                                                            .conflicting_fields
                                                                                            .length
                                                                                    }{' '}
                                                                                    conflit(s)
                                                                                    de
                                                                                    type
                                                                                </span>
                                                                            )}
                                                                        </div>
                                                                    </div>
                                                                )}

                                                                {/* Security rules checks */}
                                                                {col.has_incoming_rules && (
                                                                    <div className="rounded-lg bg-violet-500/5 px-3 py-2 text-[11px]">
                                                                        <div className="flex flex-wrap items-center gap-2">
                                                                            <Lock className="size-3.5 text-violet-600 dark:text-violet-400" />
                                                                            <span className="font-medium">
                                                                                Règles
                                                                                RLS
                                                                                détectées
                                                                                :
                                                                            </span>
                                                                            <span className="font-mono text-violet-700 dark:text-violet-300">
                                                                                {formatRulePreset(
                                                                                    col.incoming_rules_preset,
                                                                                )}
                                                                            </span>
                                                                            {col.has_existing_rules &&
                                                                                col.rules_differs && (
                                                                                    <span className="font-medium text-amber-600 dark:text-amber-400">
                                                                                        ·
                                                                                        Différentes
                                                                                        des
                                                                                        règles
                                                                                        actuelles
                                                                                        (
                                                                                        {formatRulePreset(
                                                                                            col.existing_rules_preset,
                                                                                        )}
                                                                                        )
                                                                                    </span>
                                                                                )}
                                                                            {col.has_existing_rules &&
                                                                                !col.rules_differs && (
                                                                                    <span className="text-muted-foreground">
                                                                                        ·
                                                                                        Identiques
                                                                                        aux
                                                                                        règles
                                                                                        actuelles
                                                                                    </span>
                                                                                )}
                                                                        </div>
                                                                    </div>
                                                                )}

                                                                {/* Field-level deduplication selector */}
                                                                {col
                                                                    .detected_fields
                                                                    .length >
                                                                    0 && (
                                                                    <div className="space-y-1.5">
                                                                        <div className="text-[11px] text-muted-foreground">
                                                                            Champs
                                                                            de
                                                                            dédoublonnage
                                                                            (cliquez
                                                                            pour
                                                                            vérifier
                                                                            l&apos;unicité
                                                                            sur
                                                                            un
                                                                            ou
                                                                            plusieurs
                                                                            champs)
                                                                            :
                                                                        </div>
                                                                        <div className="flex flex-wrap gap-1.5">
                                                                            {col.detected_fields.map(
                                                                                (
                                                                                    field,
                                                                                ) => {
                                                                                    const isSelected =
                                                                                        activeFields.includes(
                                                                                            field,
                                                                                        );

                                                                                    return (
                                                                                        <button
                                                                                            key={
                                                                                                field
                                                                                            }
                                                                                            type="button"
                                                                                            onClick={() =>
                                                                                                toggleDedupeField(
                                                                                                    col.name,
                                                                                                    field,
                                                                                                )
                                                                                            }
                                                                                            className={`rounded-md border px-2 py-0.5 font-mono text-[11px] transition ${
                                                                                                isSelected
                                                                                                    ? 'border-emerald-500 bg-emerald-500/15 font-semibold text-emerald-700 dark:text-emerald-300'
                                                                                                    : 'border-border bg-muted/30 text-muted-foreground hover:text-foreground'
                                                                                            }`}
                                                                                        >
                                                                                            {
                                                                                                field
                                                                                            }
                                                                                        </button>
                                                                                    );
                                                                                },
                                                                            )}
                                                                        </div>
                                                                    </div>
                                                                )}
                                                            </div>
                                                        );
                                                    },
                                                )}
                                            </div>
                                        </div>

                                        {/* Conflict & Deduplication Options */}
                                        <div className="grid gap-4 rounded-xl border bg-muted/20 p-4 sm:grid-cols-2">
                                            <div className="space-y-1.5">
                                                <Label className="text-xs">
                                                    Collections existantes
                                                </Label>
                                                <Select
                                                    value={
                                                        collectionConflictMode
                                                    }
                                                    onValueChange={(v) =>
                                                        setCollectionConflictMode(
                                                            v as
                                                                | 'merge'
                                                                | 'skip'
                                                                | 'replace',
                                                        )
                                                    }
                                                >
                                                    <SelectTrigger className="h-9 text-xs">
                                                        <SelectValue />
                                                    </SelectTrigger>
                                                    <SelectContent>
                                                        <SelectItem value="merge">
                                                            Fusionner
                                                            (recommandé)
                                                        </SelectItem>
                                                        <SelectItem value="skip">
                                                            Ignorer les
                                                            existantes
                                                        </SelectItem>
                                                        <SelectItem value="replace">
                                                            Remplacer
                                                            entièrement
                                                        </SelectItem>
                                                    </SelectContent>
                                                </Select>
                                            </div>

                                            <div className="space-y-1.5">
                                                <Label className="text-xs">
                                                    Champs de schéma
                                                </Label>
                                                <Select
                                                    value={schemaConflictMode}
                                                    onValueChange={(v) =>
                                                        setSchemaConflictMode(
                                                            v as
                                                                | 'keep_existing'
                                                                | 'merge_fields'
                                                                | 'overwrite',
                                                        )
                                                    }
                                                >
                                                    <SelectTrigger className="h-9 text-xs">
                                                        <SelectValue />
                                                    </SelectTrigger>
                                                    <SelectContent>
                                                        <SelectItem value="merge_fields">
                                                            Fusionner sans
                                                            doublons
                                                        </SelectItem>
                                                        <SelectItem value="keep_existing">
                                                            Conserver
                                                            l&apos;existant
                                                        </SelectItem>
                                                        <SelectItem value="overwrite">
                                                            Écraser le schéma
                                                        </SelectItem>
                                                    </SelectContent>
                                                </Select>
                                            </div>

                                            <div className="space-y-1.5">
                                                <Label className="text-xs">
                                                    Règles de sécurité (RLS)
                                                </Label>
                                                <Select
                                                    value={rulesConflictMode}
                                                    onValueChange={(v) =>
                                                        setRulesConflictMode(
                                                            v as
                                                                | 'keep_existing'
                                                                | 'overwrite'
                                                                | 'skip',
                                                        )
                                                    }
                                                >
                                                    <SelectTrigger className="h-9 text-xs">
                                                        <SelectValue />
                                                    </SelectTrigger>
                                                    <SelectContent>
                                                        <SelectItem value="keep_existing">
                                                            Conserver les règles
                                                            existantes
                                                        </SelectItem>
                                                        <SelectItem value="overwrite">
                                                            Appliquer / Écraser
                                                            les règles
                                                        </SelectItem>
                                                        <SelectItem value="skip">
                                                            Ne pas importer les
                                                            règles
                                                        </SelectItem>
                                                    </SelectContent>
                                                </Select>
                                            </div>

                                            <div className="space-y-1.5">
                                                <Label className="text-xs">
                                                    Documents en doublon
                                                </Label>
                                                <Select
                                                    value={recordDuplicateMode}
                                                    onValueChange={(v) =>
                                                        setRecordDuplicateMode(
                                                            v as
                                                                | 'skip'
                                                                | 'overwrite',
                                                        )
                                                    }
                                                >
                                                    <SelectTrigger className="h-9 text-xs">
                                                        <SelectValue />
                                                    </SelectTrigger>
                                                    <SelectContent>
                                                        <SelectItem value="skip">
                                                            Ignorer les doublons
                                                        </SelectItem>
                                                        <SelectItem value="overwrite">
                                                            Mettre à jour
                                                            l&apos;existant
                                                        </SelectItem>
                                                    </SelectContent>
                                                </Select>
                                            </div>
                                        </div>

                                        {analysis.incoming_database_settings &&
                                            rulesConflictMode !== 'skip' && (
                                                <label
                                                    htmlFor="import-rules-policy"
                                                    className="flex cursor-pointer items-start gap-2.5 rounded-lg border border-violet-500/20 bg-violet-500/5 px-3 py-2.5 text-xs"
                                                >
                                                    <Checkbox
                                                        id="import-rules-policy"
                                                        checked={
                                                            importRulesPolicy
                                                        }
                                                        onCheckedChange={(
                                                            val,
                                                        ) =>
                                                            setImportRulesPolicy(
                                                                val === true,
                                                            )
                                                        }
                                                        className="mt-0.5"
                                                    />
                                                    <span className="leading-relaxed">
                                                        Importer la politique
                                                        par défaut des règles DB
                                                        du fichier :{' '}
                                                        <strong className="font-mono text-violet-700 dark:text-violet-300">
                                                            {analysis
                                                                .incoming_database_settings
                                                                .default_rules_policy ===
                                                            'deny'
                                                                ? 'Fermé par défaut (deny)'
                                                                : 'Ouvert par défaut (open)'}
                                                        </strong>
                                                        {analysis.existing_database_settings &&
                                                            analysis
                                                                .existing_database_settings
                                                                .default_rules_policy !==
                                                                analysis
                                                                    .incoming_database_settings
                                                                    .default_rules_policy && (
                                                                <span className="text-muted-foreground">
                                                                    {' '}
                                                                    (actuellement
                                                                    :{' '}
                                                                    <code className="font-mono">
                                                                        {
                                                                            analysis
                                                                                .existing_database_settings
                                                                                .default_rules_policy
                                                                        }
                                                                    </code>
                                                                    )
                                                                </span>
                                                            )}
                                                    </span>
                                                </label>
                                            )}

                                        <label
                                            htmlFor="import-dedupe-content"
                                            className="flex cursor-pointer items-center gap-2.5 rounded-lg bg-muted/40 px-3 py-2.5 text-xs"
                                        >
                                            <Checkbox
                                                id="import-dedupe-content"
                                                checked={dedupeByContent}
                                                onCheckedChange={(val) =>
                                                    handleToggleDedupeByContent(
                                                        val === true,
                                                    )
                                                }
                                            />
                                            <span>
                                                Vérifier aussi les doublons par
                                                contenu JSON identique (même si
                                                les identifiants diffèrent)
                                            </span>
                                        </label>

                                        {collectionConflictMode ===
                                            'replace' && (
                                            <div className="flex items-start gap-2 rounded-xl bg-amber-500/10 p-3 text-xs text-amber-800 dark:text-amber-200">
                                                <AlertTriangle className="mt-0.5 size-4 shrink-0" />
                                                <span>
                                                    <strong>Attention :</strong>{' '}
                                                    le mode « Remplacer
                                                    entièrement » supprime tous
                                                    les documents actuels des
                                                    collections sélectionnées
                                                    qui existent déjà avant de
                                                    réimporter le fichier.
                                                </span>
                                            </div>
                                        )}

                                        <div className="flex items-center justify-end gap-3 pt-1">
                                            <Button
                                                type="submit"
                                                disabled={
                                                    importing ||
                                                    selectedImportCollections.length ===
                                                        0
                                                }
                                            >
                                                <FileUp className="mr-2 size-4" />
                                                {importing
                                                    ? 'Importation en cours...'
                                                    : `Importer ${selectedImportCollections.length} collection(s)`}
                                            </Button>
                                        </div>
                                    </div>
                                )}

                                {!analysis && !analyzing && (
                                    <div className="flex items-start gap-2.5 rounded-xl bg-muted/30 p-3.5 text-xs text-muted-foreground">
                                        <Sparkles className="mt-0.5 size-4 shrink-0 text-emerald-500" />
                                        <div>
                                            Formats supportés : export officiel
                                            Zenbase (
                                            <code className="font-mono">
                                                zenbase-database-export
                                            </code>
                                            ) avec schémas, règles de sécurité
                                            RLS et métadonnées, ou fichier JSON
                                            simple au format{' '}
                                            <code className="font-mono">
                                                {'{"collection": [{...}]}'}
                                            </code>
                                            .
                                        </div>
                                    </div>
                                )}
                            </form>
                        </CardContent>
                    </Card>
                </div>
            </div>
        </>
    );
}
