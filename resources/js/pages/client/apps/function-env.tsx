import { Head, Link, router } from '@inertiajs/react';
import {
    ArrowLeft,
    Code2,
    Copy,
    Download,
    Eye,
    EyeOff,
    FileUp,
    KeyRound,
    Plus,
    Save,
    SlidersHorizontal,
    TerminalSquare,
    Trash2,
    Upload,
} from 'lucide-react';
import { useMemo, useRef, useState } from 'react';
import type { ChangeEvent, FormEvent } from 'react';
import { ConfirmActionDialog } from '@/components/confirm-action-dialog';
import { FloatingSidePanel } from '@/components/floating-side-panel';
import { MonacoCodeEditor } from '@/components/monaco-code-editor';
import { PrismCodeBlock } from '@/components/prism-code-block';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { dashboard } from '@/routes';
import type { ZenbaseApp, ZenbaseFunctionRuntime } from '@/types';

type EnvEntry = {
    key: string;
    value: string;
};

function getRuntimeMeta(runtime?: ZenbaseFunctionRuntime | null) {
    if (runtime === 'js') {
        return {
            runtime: 'js' as const,
            ext: 'js',
            shortLabel: 'JS',
            fullLabel: 'JavaScript · Node.js',
            envExpr: 'context.env',
            badgeClass: 'bg-amber-500/15 text-amber-700 dark:text-amber-300',
        };
    }

    return {
        runtime: 'php' as const,
        ext: 'php',
        shortLabel: 'PHP',
        fullLabel: 'PHP 8.5',
        envExpr: '$context->env',
        badgeClass: 'bg-indigo-500/15 text-indigo-700 dark:text-indigo-300',
    };
}

function recordToEntries(
    rec: Record<string, string> | null | undefined,
): EnvEntry[] {
    if (!rec) {
        return [];
    }

    return Object.entries(rec).map(([key, value]) => ({
        key,
        value: String(value ?? ''),
    }));
}

function entriesToRecord(entries: EnvEntry[]): Record<string, string> {
    const out: Record<string, string> = {};
    for (const item of entries) {
        const k = item.key.trim();
        if (k) {
            out[k] = item.value;
        }
    }

    return out;
}

function parseDotEnvText(rawText: string): Record<string, string> {
    const parsed: Record<string, string> = {};
    const lines = rawText.split(/\r?\n/);

    for (const line of lines) {
        let trimmed = line.trim();
        if (!trimmed || trimmed.startsWith('#')) {
            continue;
        }

        if (/^export\s+/.test(trimmed)) {
            trimmed = trimmed.replace(/^export\s+/, '').trim();
        }

        const eqIdx = trimmed.indexOf('=');
        if (eqIdx === -1) {
            continue;
        }

        const key = trimmed
            .slice(0, eqIdx)
            .trim()
            .replace(/[^a-zA-Z0-9_]/g, '_');
        let value = trimmed.slice(eqIdx + 1).trim();

        if (
            (value.startsWith('"') &&
                value.endsWith('"') &&
                value.length >= 2) ||
            (value.startsWith("'") && value.endsWith("'") && value.length >= 2)
        ) {
            const quote = value[0];
            value = value.slice(1, -1);
            if (quote === '"') {
                value = value.replace(/\\"/g, '"').replace(/\\n/g, '\n');
            }
        } else {
            const inlineCommentIdx = value.search(/\s+#/);
            if (inlineCommentIdx !== -1) {
                value = value.slice(0, inlineCommentIdx).trim();
            }
        }

        if (key) {
            parsed[key] = value;
        }
    }

    return parsed;
}

export default function ClientAppFunctionEnv({
    app,
    globalEnv = {},
}: {
    app: ZenbaseApp;
    globalEnv?: Record<string, string>;
}) {
    const functions = app.functions ?? [];

    const initialTargetFn = (() => {
        if (typeof window === 'undefined') {
            return null;
        }
        const fnParam = new URLSearchParams(window.location.search).get(
            'function',
        );
        if (!fnParam) {
            return null;
        }

        return functions.find((f) => f.id === fnParam) ?? null;
    })();

    const [selectedScope, setSelectedScope] = useState<string>(
        () => initialTargetFn?.id ?? 'global',
    );
    const [entries, setEntries] = useState<EnvEntry[]>(() =>
        recordToEntries(
            initialTargetFn ? initialTargetFn.env_variables : globalEnv,
        ),
    );
    const [newKey, setNewKey] = useState('');
    const [newValue, setNewValue] = useState('');
    const [revealedKeys, setRevealedKeys] = useState<Record<string, boolean>>(
        {},
    );
    const [copiedKey, setCopiedKey] = useState<string | null>(null);
    const [importModalOpen, setImportModalOpen] = useState(false);
    const [examplePanelOpen, setExamplePanelOpen] = useState(false);
    const [exampleRuntime, setExampleRuntime] =
        useState<ZenbaseFunctionRuntime>(() => {
            if (initialTargetFn) {
                return initialTargetFn.runtime === 'js' ? 'js' : 'php';
            }

            return functions.length > 0 &&
                functions.every((f) => f.runtime !== 'js')
                ? 'php'
                : 'js';
        });
    const [rawDotEnvText, setRawDotEnvText] = useState('');
    const [loadedDotEnvFileName, setLoadedDotEnvFileName] = useState<
        string | null
    >(null);
    const dotEnvFileInputRef = useRef<HTMLInputElement | null>(null);
    const [confirmClearAllOpen, setConfirmClearAllOpen] = useState(false);

    const parsedDotEnvPreviewCount = useMemo(
        () => Object.keys(parseDotEnvText(rawDotEnvText)).length,
        [rawDotEnvText],
    );

    function handleSelectScope(nextScope: string) {
        setSelectedScope(nextScope);
        setRevealedKeys({});
        if (nextScope === 'global') {
            setEntries(recordToEntries(globalEnv));
        } else {
            const targetFn = functions.find((f) => f.id === nextScope);
            setEntries(recordToEntries(targetFn?.env_variables ?? {}));
            if (targetFn) {
                setExampleRuntime(targetFn.runtime === 'js' ? 'js' : 'php');
            }
        }
    }

    function handleAddEntry(e: FormEvent) {
        e.preventDefault();
        const cleanKey = newKey
            .trim()
            .toUpperCase()
            .replace(/[^A-Z0-9_]/g, '_');
        if (!cleanKey) {
            return;
        }
        const updated = [
            ...entries.filter((item) => item.key !== cleanKey),
            { key: cleanKey, value: newValue },
        ];
        setEntries(updated);
        setNewKey('');
        setNewValue('');
        saveEntriesToBackend(updated);
    }

    function saveEntriesToBackend(targetEntries: EnvEntry[]) {
        router.put(
            `/dashboard/apps/${app.id}/functions-env`,
            {
                scope: selectedScope === 'global' ? 'global' : 'function',
                function_id: selectedScope === 'global' ? null : selectedScope,
                env_variables: entriesToRecord(targetEntries),
            },
            { preserveScroll: true },
        );
    }

    function handleRemoveEntry(keyToRemove: string) {
        const updated = entries.filter((item) => item.key !== keyToRemove);
        setEntries(updated);
        saveEntriesToBackend(updated);
    }

    function handleUpdateEntryValue(index: number, nextVal: string) {
        setEntries((prev) =>
            prev.map((item, i) =>
                i === index ? { ...item, value: nextVal } : item,
            ),
        );
    }

    async function handleDotEnvFileSelect(e: ChangeEvent<HTMLInputElement>) {
        const file = e.target.files?.[0];
        if (!file) {
            return;
        }

        try {
            const content = await file.text();
            setRawDotEnvText(content);
            setLoadedDotEnvFileName(file.name);
        } finally {
            e.target.value = '';
        }
    }

    function handleImportDotEnv(e: FormEvent) {
        e.preventDefault();
        const parsed = parseDotEnvText(rawDotEnvText);
        if (Object.keys(parsed).length === 0) {
            return;
        }

        const merged = {
            ...entriesToRecord(entries),
            ...parsed,
        };

        const nextEntries = recordToEntries(merged);
        setEntries(nextEntries);
        setRawDotEnvText('');
        setLoadedDotEnvFileName(null);
        setImportModalOpen(false);
        saveEntriesToBackend(nextEntries);
    }

    function handleExportDotEnv() {
        const content = entries
            .map((e) => `${e.key}="${e.value.replace(/"/g, '\\"')}"`)
            .join('\n');
        const blob = new Blob([content + '\n'], {
            type: 'text/plain;charset=utf-8',
        });
        const url = URL.createObjectURL(blob);
        const a = document.createElement('a');
        a.href = url;
        const activeFnForExport =
            selectedScope !== 'global'
                ? (functions.find((f) => f.id === selectedScope) ?? null)
                : null;
        a.download =
            selectedScope === 'global'
                ? `${app.name.toLowerCase().replace(/\s+/g, '-')}.env`
                : `${activeFnForExport?.name ?? `function-${selectedScope.slice(0, 6)}`}.env`;
        a.click();
        URL.revokeObjectURL(url);
    }

    function toggleReveal(key: string) {
        setRevealedKeys((prev) => ({ ...prev, [key]: !prev[key] }));
    }

    function copyValue(key: string, val: string) {
        void navigator.clipboard.writeText(val);
        setCopiedKey(key);
        setTimeout(() => setCopiedKey(null), 2000);
    }

    const activeFunctionObj =
        selectedScope !== 'global'
            ? (functions.find((f) => f.id === selectedScope) ?? null)
            : null;
    const activeRuntimeMeta = activeFunctionObj
        ? getRuntimeMeta(activeFunctionObj.runtime)
        : null;
    const ideTargetHref = activeFunctionObj
        ? `/dashboard/apps/${app.id}/functions/editor/${activeFunctionObj.id}`
        : `/dashboard/apps/${app.id}/functions/editor`;

    const jsUsageExample =
        entries.length > 0
            ? `export default async function (event, context) {\n    // Lecture de vos variables d'environnement :\n${entries
                  .slice(0, 4)
                  .map(
                      (e) =>
                          `    const ${e.key.toLowerCase()} = context.env.${e.key} ?? null;`,
                  )
                  .join('\n')}\n}`
            : `export default async function (event, context) {\n    const apiKey = context.env.STRIPE_SECRET_KEY ?? null;\n}`;

    const phpUsageExample =
        entries.length > 0
            ? `<?php\nreturn function($event, $context) {\n    // Lecture de vos variables d'environnement :\n${entries
                  .slice(0, 4)
                  .map(
                      (e) =>
                          `    $${e.key.toLowerCase()} = $context->env['${e.key}'] ?? null;`,
                  )
                  .join('\n')}\n};`
            : `<?php\nreturn function($event, $context) {\n    $apiKey = $context->env['STRIPE_SECRET_KEY'] ?? null;\n};`;

    return (
        <>
            <Head title={`${app.name} — Variables d'Environnement`} />
            <div className="space-y-6">
                {/* Header */}
                <div className="flex flex-wrap items-center justify-between gap-3 rounded-xl border bg-card px-4 py-3 shadow-xs">
                    <div className="flex items-center gap-3">
                        <Button asChild size="sm" variant="outline">
                            <Link href={`/dashboard/apps/${app.id}/functions`}>
                                <ArrowLeft className="mr-1.5 size-3.5" />
                                Web Functions
                            </Link>
                        </Button>
                        <div>
                            <div className="flex flex-wrap items-center gap-2">
                                <SlidersHorizontal className="size-4 text-amber-500" />
                                <h2 className="text-base font-bold">
                                    Gestionnaire des Variables
                                    d&apos;Environnement (
                                    <code className="font-mono text-xs">
                                        {activeRuntimeMeta
                                            ? activeRuntimeMeta.envExpr
                                            : 'context.env / $context->env'}
                                    </code>
                                    )
                                </h2>
                            </div>
                            <p className="text-xs text-muted-foreground">
                                Configurez des secrets globaux partagés entre
                                toutes vos Web Functions ou des variables
                                propres à chaque fonction (JavaScript ou PHP).
                            </p>
                        </div>
                    </div>

                    <div className="flex flex-wrap items-center gap-2">
                        <Button
                            type="button"
                            size="sm"
                            variant="outline"
                            onClick={() => setExamplePanelOpen(true)}
                        >
                            <Code2 className="mr-1.5 size-3.5 text-emerald-600 dark:text-emerald-400" />
                            {activeRuntimeMeta
                                ? `Exemple ${activeRuntimeMeta.shortLabel}`
                                : 'Exemples JS / PHP'}
                        </Button>
                        <Button
                            type="button"
                            size="sm"
                            variant="outline"
                            onClick={() => setImportModalOpen(true)}
                        >
                            <FileUp className="mr-1.5 size-3.5 text-emerald-600" />
                            Importer .env
                        </Button>
                        <Button
                            type="button"
                            size="sm"
                            variant="outline"
                            disabled={entries.length === 0}
                            onClick={handleExportDotEnv}
                        >
                            <Download className="mr-1.5 size-3.5" />
                            Exporter .env
                        </Button>
                        <Button asChild size="sm">
                            <Link href={ideTargetHref}>
                                <TerminalSquare className="mr-1.5 size-3.5" />
                                {activeFunctionObj && activeRuntimeMeta
                                    ? `Ouvrir ${activeFunctionObj.name}.${activeRuntimeMeta.ext}`
                                    : "Ouvrir l'IDE"}
                            </Link>
                        </Button>
                    </div>
                </div>

                <div className="grid gap-6 lg:grid-cols-12">
                    {/* Left Scope Selector */}
                    <Card className="lg:col-span-4">
                        <CardHeader className="pb-3">
                            <CardTitle className="text-sm">
                                Portée des Variables (Scope)
                            </CardTitle>
                            <CardDescription className="text-xs">
                                Les variables d&apos;une fonction surchargent
                                les variables globales portant le même nom.
                            </CardDescription>
                        </CardHeader>
                        <CardContent className="space-y-2">
                            <button
                                type="button"
                                onClick={() => handleSelectScope('global')}
                                className={`flex w-full items-center justify-between rounded-lg px-3 py-2.5 text-left text-xs font-medium transition ${
                                    selectedScope === 'global'
                                        ? 'bg-primary text-primary-foreground shadow-xs'
                                        : 'bg-muted/40 hover:bg-muted'
                                }`}
                            >
                                <div>
                                    <div className="font-semibold">
                                        Variables Globales de l&apos;Application
                                    </div>
                                    <div
                                        className={`text-[11px] ${
                                            selectedScope === 'global'
                                                ? 'opacity-80'
                                                : 'text-muted-foreground'
                                        }`}
                                    >
                                        Disponibles dans toutes les Web
                                        Functions
                                    </div>
                                </div>
                                <Badge
                                    variant="secondary"
                                    className="font-mono"
                                >
                                    {Object.keys(globalEnv).length}
                                </Badge>
                            </button>

                            <div className="pt-2 text-[11px] font-semibold tracking-wider text-muted-foreground uppercase">
                                Par Fonction ({functions.length})
                            </div>

                            {functions.map((fn) => {
                                const isSelected = selectedScope === fn.id;
                                const fnMeta = getRuntimeMeta(fn.runtime);
                                const count = Object.keys(
                                    fn.env_variables ?? {},
                                ).length;

                                return (
                                    <button
                                        key={fn.id}
                                        type="button"
                                        onClick={() => handleSelectScope(fn.id)}
                                        className={`flex w-full items-center justify-between gap-2 rounded-lg px-3 py-2 text-left font-mono text-xs transition ${
                                            isSelected
                                                ? 'bg-primary text-primary-foreground shadow-xs'
                                                : 'hover:bg-muted'
                                        }`}
                                    >
                                        <span className="min-w-0 truncate">
                                            {fn.name}.{fnMeta.ext}
                                        </span>
                                        <span className="flex shrink-0 items-center gap-1.5">
                                            <Badge
                                                variant="secondary"
                                                className={`h-4 px-1.5 font-mono text-[9px] font-semibold uppercase ${
                                                    isSelected
                                                        ? 'bg-primary-foreground/20 text-primary-foreground'
                                                        : fnMeta.badgeClass
                                                }`}
                                            >
                                                {fnMeta.shortLabel}
                                            </Badge>
                                            <Badge
                                                variant="secondary"
                                                className="font-mono text-[10px]"
                                            >
                                                {count}
                                            </Badge>
                                        </span>
                                    </button>
                                );
                            })}
                        </CardContent>
                    </Card>

                    {/* Right Variables Editor */}
                    <Card className="lg:col-span-8">
                        <CardHeader className="pb-3">
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <div>
                                    <CardTitle className="flex flex-wrap items-center gap-2 text-base">
                                        <KeyRound className="size-4 text-emerald-600" />
                                        {selectedScope === 'global' ||
                                        !activeFunctionObj ||
                                        !activeRuntimeMeta ? (
                                            "Variables Globales de l'Application"
                                        ) : (
                                            <>
                                                <span>
                                                    Variables de la fonction «{' '}
                                                    {activeFunctionObj.name}.
                                                    {activeRuntimeMeta.ext} »
                                                </span>
                                                <Badge
                                                    variant="secondary"
                                                    className={`h-5 px-2 font-mono text-[10px] font-semibold ${activeRuntimeMeta.badgeClass}`}
                                                >
                                                    {
                                                        activeRuntimeMeta.fullLabel
                                                    }
                                                </Badge>
                                            </>
                                        )}
                                    </CardTitle>
                                    <CardDescription className="text-xs">
                                        {activeRuntimeMeta ? (
                                            <>
                                                Accessibles dans cette fonction
                                                via{' '}
                                                <code className="font-mono">
                                                    {activeRuntimeMeta.envExpr}
                                                </code>{' '}
                                                (surcharge les secrets globaux).
                                            </>
                                        ) : (
                                            'Ajoutez, modifiez, masquez ou copiez vos clés secrètes et paramètres partagés (JS et PHP).'
                                        )}
                                    </CardDescription>
                                </div>

                                <div className="flex gap-2">
                                    {entries.length > 0 && (
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant="destructive"
                                            onClick={() =>
                                                setConfirmClearAllOpen(true)
                                            }
                                        >
                                            <Trash2 className="mr-1.5 size-3.5" />
                                            Tout vider
                                        </Button>
                                    )}
                                    <Button
                                        type="button"
                                        size="sm"
                                        onClick={() =>
                                            saveEntriesToBackend(entries)
                                        }
                                    >
                                        <Save className="mr-1.5 size-3.5" />
                                        Enregistrer tout
                                    </Button>
                                </div>
                            </div>
                        </CardHeader>

                        <CardContent className="space-y-4">
                            {/* Add Variable Form */}
                            <form
                                onSubmit={handleAddEntry}
                                className="grid gap-2 rounded-xl border bg-muted/30 p-3 sm:grid-cols-12"
                            >
                                <div className="sm:col-span-4">
                                    <Input
                                        value={newKey}
                                        onChange={(e) =>
                                            setNewKey(e.target.value)
                                        }
                                        placeholder="NOM_DE_LA_VARIABLE"
                                        className="h-8 font-mono text-xs uppercase"
                                        required
                                    />
                                </div>
                                <div className="sm:col-span-6">
                                    <Input
                                        value={newValue}
                                        onChange={(e) =>
                                            setNewValue(e.target.value)
                                        }
                                        placeholder="Valeur secrète (ex: sk_live_...)"
                                        className="h-8 font-mono text-xs"
                                    />
                                </div>
                                <div className="sm:col-span-2">
                                    <Button
                                        type="submit"
                                        size="sm"
                                        className="h-8 w-full text-xs"
                                    >
                                        <Plus className="mr-1 size-3.5" />
                                        Ajouter
                                    </Button>
                                </div>
                            </form>

                            {/* Variables List */}
                            {entries.length === 0 ? (
                                <div className="rounded-xl border border-dashed py-12 text-center text-xs text-muted-foreground">
                                    Aucune variable d&apos;environnement définie
                                    dans cette portée.
                                </div>
                            ) : (
                                <div className="divide-y rounded-xl border">
                                    {entries.map((entry, idx) => {
                                        const isRevealed = Boolean(
                                            revealedKeys[entry.key],
                                        );

                                        return (
                                            <div
                                                key={entry.key}
                                                className="flex flex-wrap items-center gap-2 p-2.5 sm:flex-nowrap"
                                            >
                                                <div className="w-full font-mono text-xs font-semibold sm:w-52">
                                                    {entry.key}
                                                </div>

                                                <div className="flex-1">
                                                    <Input
                                                        type={
                                                            isRevealed
                                                                ? 'text'
                                                                : 'password'
                                                        }
                                                        value={entry.value}
                                                        onChange={(e) =>
                                                            handleUpdateEntryValue(
                                                                idx,
                                                                e.target.value,
                                                            )
                                                        }
                                                        className="h-8 font-mono text-xs"
                                                    />
                                                </div>

                                                <div className="flex items-center gap-1">
                                                    <Button
                                                        type="button"
                                                        size="icon"
                                                        variant="ghost"
                                                        className="size-7"
                                                        onClick={() =>
                                                            toggleReveal(
                                                                entry.key,
                                                            )
                                                        }
                                                        title={
                                                            isRevealed
                                                                ? 'Masquer la valeur'
                                                                : 'Révéler la valeur'
                                                        }
                                                    >
                                                        {isRevealed ? (
                                                            <EyeOff className="size-3.5" />
                                                        ) : (
                                                            <Eye className="size-3.5" />
                                                        )}
                                                    </Button>
                                                    <Button
                                                        type="button"
                                                        size="icon"
                                                        variant="ghost"
                                                        className="size-7"
                                                        onClick={() =>
                                                            copyValue(
                                                                entry.key,
                                                                entry.value,
                                                            )
                                                        }
                                                        title="Copier la valeur"
                                                    >
                                                        <Copy className="size-3.5" />
                                                    </Button>
                                                    {copiedKey ===
                                                        entry.key && (
                                                        <span className="text-[10px] text-emerald-600">
                                                            Copié
                                                        </span>
                                                    )}
                                                    <Button
                                                        type="button"
                                                        size="icon"
                                                        variant="ghost"
                                                        className="size-7 text-red-500 hover:bg-red-500/10"
                                                        onClick={() =>
                                                            handleRemoveEntry(
                                                                entry.key,
                                                            )
                                                        }
                                                        title="Supprimer cette variable"
                                                    >
                                                        <Trash2 className="size-3.5" />
                                                    </Button>
                                                </div>
                                            </div>
                                        );
                                    })}
                                </div>
                            )}
                        </CardContent>
                    </Card>
                </div>
            </div>

            {/* Panneau latéral flottant : Exemple d'accès JS & PHP */}
            <FloatingSidePanel
                open={examplePanelOpen}
                onOpenChange={setExamplePanelOpen}
                storageKey="function-env-example"
                defaultWidth={560}
                icon={<Code2 className="size-4" />}
                title="Accès aux variables dans vos Web Functions"
                description="Lisez vos secrets globaux ou locaux via context.env (JS) ou $context->env (PHP)."
            >
                <div className="space-y-4">
                    <div className="inline-flex rounded-lg border bg-muted/40 p-0.5 text-xs">
                        <button
                            type="button"
                            onClick={() => setExampleRuntime('js')}
                            className={`rounded-md px-2.5 py-1 font-medium transition ${
                                exampleRuntime === 'js'
                                    ? 'bg-background text-foreground shadow-xs'
                                    : 'text-muted-foreground hover:text-foreground'
                            }`}
                        >
                            JavaScript (Node.js)
                        </button>
                        <button
                            type="button"
                            onClick={() => setExampleRuntime('php')}
                            className={`rounded-md px-2.5 py-1 font-medium transition ${
                                exampleRuntime === 'php'
                                    ? 'bg-background text-foreground shadow-xs'
                                    : 'text-muted-foreground hover:text-foreground'
                            }`}
                        >
                            PHP 8.5
                        </button>
                    </div>
                    <PrismCodeBlock
                        code={
                            exampleRuntime === 'js'
                                ? jsUsageExample
                                : phpUsageExample
                        }
                        language={
                            exampleRuntime === 'js' ? 'javascript' : 'php'
                        }
                        title={
                            exampleRuntime === 'js'
                                ? activeFunctionObj &&
                                  activeRuntimeMeta?.runtime === 'js'
                                    ? `${activeFunctionObj.name}.js — Lecture via context.env`
                                    : "Exemple d'accès dans votre fonction JavaScript"
                                : activeFunctionObj &&
                                    activeRuntimeMeta?.runtime === 'php'
                                  ? `${activeFunctionObj.name}.php — Lecture via $context->env`
                                  : "Exemple d'accès dans votre fonction PHP"
                        }
                    />
                    <div className="rounded-xl border border-dashed bg-muted/30 p-3.5 text-xs text-muted-foreground">
                        <p className="font-semibold text-foreground">
                            Ordre de priorité
                        </p>
                        <p className="mt-1">
                            Les variables définies sur une fonction surchargent
                            automatiquement les variables globales portant le
                            même nom. Les valeurs ne sont jamais exposées dans
                            les réponses MCP.
                        </p>
                    </div>
                </div>
            </FloatingSidePanel>

            {/* Modal : Importer un bloc .env */}
            <Dialog
                open={importModalOpen}
                onOpenChange={(open) => {
                    setImportModalOpen(open);
                    if (!open) {
                        setLoadedDotEnvFileName(null);
                    }
                }}
            >
                <DialogContent className="sm:max-w-3xl">
                    <DialogHeader>
                        <DialogTitle>
                            Importer des variables au format .env
                        </DialogTitle>
                        <DialogDescription>
                            Chargez un fichier{' '}
                            <code className="font-mono">.env</code> local ou
                            collez vos paires{' '}
                            <code className="font-mono">CLE=VALEUR</code>{' '}
                            ci-dessous. Vous pouvez prévisualiser et modifier le
                            contenu avant de fusionner avec les variables
                            existantes.
                        </DialogDescription>
                    </DialogHeader>
                    <form onSubmit={handleImportDotEnv} className="space-y-4">
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <div className="flex flex-wrap items-center gap-2">
                                <input
                                    ref={dotEnvFileInputRef}
                                    type="file"
                                    accept=".env,.env.local,.env.development,.env.production,.env.staging,.env.example,.txt,text/plain"
                                    onChange={(e) =>
                                        void handleDotEnvFileSelect(e)
                                    }
                                    className="hidden"
                                />
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="outline"
                                    onClick={() =>
                                        dotEnvFileInputRef.current?.click()
                                    }
                                >
                                    <Upload className="mr-1.5 size-3.5" />
                                    Charger un fichier .env
                                </Button>
                                {loadedDotEnvFileName && (
                                    <Badge
                                        variant="secondary"
                                        className="font-mono text-xs"
                                    >
                                        {loadedDotEnvFileName}
                                    </Badge>
                                )}
                            </div>
                            <Badge
                                variant={
                                    parsedDotEnvPreviewCount > 0
                                        ? 'secondary'
                                        : 'outline'
                                }
                                className="font-mono text-xs"
                            >
                                {parsedDotEnvPreviewCount}{' '}
                                {parsedDotEnvPreviewCount > 1
                                    ? 'variables détectées'
                                    : 'variable détectée'}
                            </Badge>
                        </div>

                        <MonacoCodeEditor
                            value={rawDotEnvText}
                            onChange={setRawDotEnvText}
                            language="dotenv"
                            height={340}
                            className="border border-border"
                        />

                        <p className="text-xs text-muted-foreground">
                            Format attendu :{' '}
                            <code className="font-mono">
                                STRIPE_SECRET_KEY=&quot;sk_live_...&quot;
                            </code>{' '}
                            · Les lignes de commentaires (
                            <code className="font-mono">#</code>) et les lignes
                            vides sont ignorées.
                        </p>

                        <DialogFooter>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => setImportModalOpen(false)}
                            >
                                Annuler
                            </Button>
                            <Button
                                type="submit"
                                disabled={parsedDotEnvPreviewCount === 0}
                            >
                                Importer et enregistrer
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            <ConfirmActionDialog
                open={confirmClearAllOpen}
                onOpenChange={setConfirmClearAllOpen}
                variant="destructive"
                title="Supprimer toutes les variables de cette portée ?"
                description="Toutes les variables d'environnement affichées dans cette portée seront supprimées."
                confirmLabel="Tout supprimer"
                onConfirm={() => {
                    setEntries([]);
                    saveEntriesToBackend([]);
                }}
            />
        </>
    );
}

ClientAppFunctionEnv.layout = {
    breadcrumbs: [
        {
            title: 'Mes Applications',
            href: dashboard(),
        },
        {
            title: 'Edge / Web Functions',
            href: '#',
        },
        {
            title: "Variables d'Env (.env)",
            href: '#',
        },
    ],
};
