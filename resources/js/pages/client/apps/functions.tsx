import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import {
    Activity,
    AlertTriangle,
    Calendar,
    Check,
    Clock,
    Code2,
    Copy,
    Cpu,
    Download,
    FileUp,
    Plus,
    Search,
    SlidersHorizontal,
    TerminalSquare,
    Trash2,
    Zap,
} from 'lucide-react';
import { useMemo, useState } from 'react';
import type { FormEvent } from 'react';
import { ConfirmActionDialog } from '@/components/confirm-action-dialog';
import { FloatingSidePanel } from '@/components/floating-side-panel';
import { PrismCodeBlock } from '@/components/prism-code-block';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { getApiBaseUrl, getAppUrl } from '@/lib/app-url';
import { dashboard } from '@/routes';
import type {
    Auth,
    ZenbaseApp,
    ZenbaseFunction,
    ZenbaseFunctionRuntime,
} from '@/types';

function formatDateTime(iso: string | null | undefined): string {
    if (!iso) {
        return '—';
    }
    const d = new Date(iso);
    if (Number.isNaN(d.getTime())) {
        return '—';
    }

    return d.toLocaleString('fr-FR', {
        dateStyle: 'short',
        timeStyle: 'short',
    });
}

function formatDateOnly(iso: string | null | undefined): string {
    if (!iso) {
        return '—';
    }
    const d = new Date(iso);
    if (Number.isNaN(d.getTime())) {
        return '—';
    }

    return d.toLocaleDateString('fr-FR', {
        day: '2-digit',
        month: 'long',
        year: 'numeric',
    });
}

export default function ClientAppFunctions({
    app,
    apiBaseUrl,
    stubsContent,
    jsStubsContent = '',
    maxFunctionsPerApp,
    globalEnv = {},
}: {
    app: ZenbaseApp;
    apiBaseUrl?: string;
    stubsContent: string;
    jsStubsContent?: string;
    jsRunnerConfigured?: boolean;
    maxFunctionsPerApp?: number | null;
    globalEnv?: Record<string, string>;
}) {
    const { auth, appUrl } = usePage<{ auth: Auth; appUrl?: string }>().props;
    const functions = app.functions ?? [];
    const resolvedMaxFunctions =
        maxFunctionsPerApp !== undefined
            ? maxFunctionsPerApp
            : (auth?.user?.max_functions_per_app ?? null);
    const hasReachedFunctionsQuota =
        resolvedMaxFunctions !== null &&
        functions.length >= resolvedMaxFunctions;

    const [searchQuery, setSearchQuery] = useState('');
    const [statusFilter, setStatusFilter] = useState<
        'all' | 'active' | 'inactive'
    >('all');
    const [runtimeFilter, setRuntimeFilter] = useState<'all' | 'js' | 'php'>(
        'all',
    );
    const [copiedUrl, setCopiedUrl] = useState<string | null>(null);
    const [snippetTab, setSnippetTab] = useState<'sdk' | 'curl'>('sdk');
    const [stubsTab, setStubsTab] = useState<'js' | 'php'>('js');
    const [sidePanel, setSidePanel] = useState<'invoke' | 'stubs' | null>(null);
    const [uploadModalOpen, setUploadModalOpen] = useState(false);
    const [uploadAutoSwitchedNote, setUploadAutoSwitchedNote] = useState<
        string | null
    >(null);
    const [functionToDelete, setFunctionToDelete] =
        useState<ZenbaseFunction | null>(null);

    const uploadForm = useForm<{
        file: File | null;
        runtime: ZenbaseFunctionRuntime;
        name: string;
        description: string;
    }>({
        file: null,
        runtime: 'js',
        name: '',
        description: '',
    });

    const filteredFunctions = useMemo(() => {
        const needle = searchQuery.trim().toLowerCase();

        return functions.filter((fn) => {
            if (statusFilter === 'active' && !fn.is_active) {
                return false;
            }
            if (statusFilter === 'inactive' && fn.is_active) {
                return false;
            }
            if (
                runtimeFilter !== 'all' &&
                (fn.runtime ?? 'php') !== runtimeFilter
            ) {
                return false;
            }
            if (!needle) {
                return true;
            }

            return (
                fn.name.toLowerCase().includes(needle) ||
                (fn.description ?? '').toLowerCase().includes(needle)
            );
        });
    }, [functions, searchQuery, statusFilter, runtimeFilter]);

    const metrics = useMemo(() => {
        const activeCount = functions.filter((f) => f.is_active).length;
        const allLogs = functions.flatMap((f) => f.logs ?? []);
        const totalExecutions = allLogs.length;
        const avgDuration =
            totalExecutions > 0
                ? Math.round(
                      allLogs.reduce(
                          (acc, log) => acc + (Number(log.duration_ms) || 0),
                          0,
                      ) / totalExecutions,
                  )
                : 0;
        const successCount = allLogs.filter((l) => !l.error).length;
        const successRate =
            totalExecutions > 0
                ? Math.round((successCount / totalExecutions) * 100)
                : 100;

        return {
            activeCount,
            totalExecutions,
            avgDuration,
            successRate,
        };
    }, [functions]);

    const normalizedApiBase = getApiBaseUrl(apiBaseUrl, appUrl);
    const normalizedEndpoint =
        normalizedApiBase.replace(/\/api\/v1$/, '') || getAppUrl(appUrl);
    const sampleFnName = functions[0]?.name ?? 'hello-world';
    const sampleInvokeUrl = `${normalizedApiBase}/functions/${sampleFnName}/invoke`;

    const sdkInvokeSnippet = `import { Zenbase } from '@hacp0012/zenbase-sdk';

const zb = new Zenbase({
  endpoint: '${normalizedEndpoint}',
  apiKey: '${app.public_key}',
});

const { data, error, meta } = await zb.functions.invoke('${sampleFnName}', {
  name: 'Zenbase',
});`;

    const curlInvokeSnippet = `curl -X POST '${sampleInvokeUrl}' \\
  -H 'Content-Type: application/json' \\
  -H 'X-Zenbase-Api-Key: ${app.public_key}' \\
  -d '{"name": "Zenbase"}'`;

    function copyEndpoint(url: string) {
        void navigator.clipboard.writeText(url);
        setCopiedUrl(url);
        setTimeout(() => setCopiedUrl(null), 2000);
    }

    function handleUploadFunctionFile(e: FormEvent) {
        e.preventDefault();
        if (!uploadForm.data.file) {
            return;
        }
        uploadForm.post(`/dashboard/apps/${app.id}/functions/upload`, {
            forceFormData: true,
            onSuccess: () => {
                uploadForm.reset();
                setUploadAutoSwitchedNote(null);
                setUploadModalOpen(false);
            },
        });
    }

    function handleUploadRuntimeSwitch(nextRuntime: ZenbaseFunctionRuntime) {
        if (nextRuntime === uploadForm.data.runtime) {
            return;
        }
        setUploadAutoSwitchedNote(null);
        uploadForm.setData((prev) => ({
            ...prev,
            runtime: nextRuntime,
            file: null,
        }));
    }

    return (
        <>
            <Head title={`${app.name} — Edge / Web Functions`} />
            <div className="space-y-6">
                {/* Supabase-style Header */}
                <div className="flex flex-wrap items-start justify-between gap-4 border-b pb-5">
                    <div className="space-y-1.5">
                        <div className="flex flex-wrap items-center gap-2">
                            <div className="flex size-8 items-center justify-center rounded-lg border bg-emerald-500/10 text-emerald-600 dark:text-emerald-400">
                                <Zap className="size-4" />
                            </div>
                            <h2 className="text-xl font-semibold tracking-tight">
                                Edge Functions (JavaScript &amp; PHP)
                            </h2>
                            <Badge
                                variant="secondary"
                                className="font-mono text-[11px]"
                            >
                                {resolvedMaxFunctions !== null
                                    ? `${functions.length} / ${resolvedMaxFunctions} déployée(s)`
                                    : `${functions.length} déployée(s) · Illimité`}
                            </Badge>
                        </div>
                        <p className="max-w-2xl text-xs text-muted-foreground">
                            Chaque Edge Function déploie{' '}
                            <strong className="font-medium text-foreground">
                                un seul fichier
                            </strong>{' '}
                            JavaScript (<code className="font-mono">.js</code>)
                            ou PHP (<code className="font-mono">.php</code>)
                            exécuté en bac à sable isolé avec accès à votre base
                            NoSQL, au stockage, à Realtime, Push et à vos
                            secrets.
                        </p>
                        {auth?.user?.created_at && (
                            <div className="inline-flex items-center gap-1.5 pt-0.5 text-[11px] text-muted-foreground">
                                <Calendar className="size-3.5 text-emerald-600 dark:text-emerald-400" />
                                <span>
                                    Compte utilisateur créé le{' '}
                                    <strong className="font-medium text-foreground">
                                        {formatDateOnly(auth.user.created_at)}
                                    </strong>
                                </span>
                            </div>
                        )}
                    </div>

                    <div className="flex flex-wrap items-center gap-2">
                        <Button asChild size="sm" variant="outline">
                            <Link
                                href={`/dashboard/apps/${app.id}/functions/env`}
                            >
                                <SlidersHorizontal className="mr-1.5 size-3.5 text-amber-500" />
                                Secrets ({Object.keys(globalEnv).length})
                            </Link>
                        </Button>
                        <Button
                            type="button"
                            size="sm"
                            variant="outline"
                            onClick={() => setUploadModalOpen(true)}
                        >
                            <FileUp className="mr-1.5 size-3.5" />
                            Importer un fichier
                        </Button>
                        <Button
                            type="button"
                            size="sm"
                            variant="outline"
                            onClick={() => setSidePanel('invoke')}
                        >
                            <TerminalSquare className="mr-1.5 size-3.5 text-emerald-600 dark:text-emerald-400" />
                            Intégration
                        </Button>
                        <Button
                            type="button"
                            size="sm"
                            variant="outline"
                            onClick={() => setSidePanel('stubs')}
                        >
                            <Code2 className="mr-1.5 size-3.5" />
                            Stubs IDE
                        </Button>
                        {hasReachedFunctionsQuota ? (
                            <Button
                                type="button"
                                size="sm"
                                disabled
                                title={`Quota atteint (${functions.length}/${resolvedMaxFunctions} fonctions par application)`}
                            >
                                <Plus className="mr-1.5 size-4" />
                                Déployer une fonction
                            </Button>
                        ) : (
                            <Button asChild size="sm">
                                <Link
                                    href={`/dashboard/apps/${app.id}/functions/editor`}
                                >
                                    <Plus className="mr-1.5 size-4" />
                                    Déployer une fonction
                                </Link>
                            </Button>
                        )}
                    </div>
                </div>

                {hasReachedFunctionsQuota && (
                    <div className="flex items-start gap-2.5 rounded-xl border border-amber-500/30 bg-amber-500/10 px-4 py-3 text-xs text-amber-800 dark:text-amber-200">
                        <AlertTriangle className="mt-0.5 size-4 shrink-0 text-amber-600 dark:text-amber-400" />
                        <span>
                            Quota atteint : cette application possède déjà{' '}
                            <strong className="font-mono">
                                {functions.length} / {resolvedMaxFunctions}
                            </strong>{' '}
                            Web Function(s) autorisée(s). Vos fonctions
                            existantes restent modifiables et exécutables ;
                            supprimez-en une ou contactez un administrateur pour
                            en créer de nouvelles.
                        </span>
                    </div>
                )}

                {/* Compact KPI Strip */}
                <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                    <div className="rounded-xl bg-card px-4 py-3 shadow-xs">
                        <div className="flex items-center justify-between text-xs text-muted-foreground">
                            <span>Fonctions actives</span>
                            <Cpu className="size-3.5 text-emerald-500" />
                        </div>
                        <div className="mt-1.5 flex items-baseline gap-2">
                            <span className="font-mono text-xl font-semibold">
                                {metrics.activeCount}
                            </span>
                            <span className="text-xs text-muted-foreground">
                                / {functions.length} au total
                            </span>
                        </div>
                    </div>

                    <div className="rounded-xl bg-card px-4 py-3 shadow-xs">
                        <div className="flex items-center justify-between text-xs text-muted-foreground">
                            <span>Invocations enregistrées</span>
                            <Activity className="size-3.5 text-blue-500" />
                        </div>
                        <div className="mt-1.5 flex items-baseline gap-2">
                            <span className="font-mono text-xl font-semibold">
                                {metrics.totalExecutions}
                            </span>
                            <span className="text-xs text-emerald-600 dark:text-emerald-400">
                                {metrics.successRate}% succès
                            </span>
                        </div>
                    </div>

                    <div className="rounded-xl bg-card px-4 py-3 shadow-xs">
                        <div className="flex items-center justify-between text-xs text-muted-foreground">
                            <span>Latence moyenne</span>
                            <Clock className="size-3.5 text-purple-500" />
                        </div>
                        <div className="mt-1.5 flex items-baseline gap-1.5">
                            <span className="font-mono text-xl font-semibold">
                                {metrics.avgDuration}
                            </span>
                            <span className="font-mono text-xs text-muted-foreground">
                                ms
                            </span>
                        </div>
                    </div>

                    <div className="rounded-xl bg-card px-4 py-3 shadow-xs">
                        <div className="flex items-center justify-between text-xs text-muted-foreground">
                            <span>Secrets globaux (.env)</span>
                            <SlidersHorizontal className="size-3.5 text-amber-500" />
                        </div>
                        <div className="mt-1.5 flex items-center justify-between">
                            <span className="font-mono text-xl font-semibold">
                                {Object.keys(globalEnv).length}
                            </span>
                            <Link
                                href={`/dashboard/apps/${app.id}/functions/env`}
                                className="text-xs font-medium text-foreground hover:underline"
                            >
                                Configurer →
                            </Link>
                        </div>
                    </div>
                </div>

                {/* Main Functions Table Container */}
                <div className="overflow-hidden rounded-xl bg-card shadow-xs">
                    {/* Search & Filter Toolbar */}
                    <div className="flex flex-wrap items-center justify-between gap-3 bg-muted/20 px-4 py-3">
                        <div className="relative min-w-[220px] flex-1 sm:max-w-xs">
                            <Search className="pointer-events-none absolute top-2 left-2.5 size-3.5 text-muted-foreground" />
                            <Input
                                value={searchQuery}
                                onChange={(e) => setSearchQuery(e.target.value)}
                                placeholder="Rechercher une fonction..."
                                className="h-8 pl-8 text-xs"
                            />
                        </div>

                        <div className="flex flex-wrap items-center gap-2">
                            <div className="inline-flex rounded-lg bg-muted p-0.5 text-xs">
                                {(
                                    [
                                        ['all', 'Tous runtimes'],
                                        ['js', 'JS'],
                                        ['php', 'PHP'],
                                    ] as const
                                ).map(([value, label]) => (
                                    <button
                                        key={value}
                                        type="button"
                                        onClick={() => setRuntimeFilter(value)}
                                        className={`rounded-md px-2.5 py-1 text-xs font-medium transition ${
                                            runtimeFilter === value
                                                ? 'bg-background text-foreground shadow-2xs'
                                                : 'text-muted-foreground hover:text-foreground'
                                        }`}
                                    >
                                        {label}
                                    </button>
                                ))}
                            </div>

                            <div className="inline-flex rounded-lg bg-muted p-0.5 text-xs">
                                {(
                                    [
                                        ['all', `Toutes (${functions.length})`],
                                        [
                                            'active',
                                            `Actives (${metrics.activeCount})`,
                                        ],
                                        [
                                            'inactive',
                                            `Désactivées (${functions.length - metrics.activeCount})`,
                                        ],
                                    ] as const
                                ).map(([value, label]) => (
                                    <button
                                        key={value}
                                        type="button"
                                        onClick={() => setStatusFilter(value)}
                                        className={`rounded-md px-2.5 py-1 text-xs font-medium transition ${
                                            statusFilter === value
                                                ? 'bg-primary text-primary-foreground shadow-2xs'
                                                : 'text-muted-foreground hover:text-foreground'
                                        }`}
                                    >
                                        {label}
                                    </button>
                                ))}
                            </div>
                        </div>
                    </div>

                    {functions.length === 0 ? (
                        <div className="flex flex-col items-center justify-center px-6 py-16 text-center">
                            <div className="flex size-12 items-center justify-center rounded-full bg-muted/60">
                                <TerminalSquare className="size-6 text-muted-foreground" />
                            </div>
                            <h3 className="mt-4 text-base font-semibold">
                                Aucune Edge Function déployée
                            </h3>
                            <p className="mt-1 max-w-md text-xs text-muted-foreground">
                                Créez votre première Web Function JavaScript
                                (Node.js) ou PHP dans l&apos;éditeur intégré
                                avec autocomplétion IntelliSense ou importez un
                                fichier <code className="font-mono">.js</code>{' '}
                                ou <code className="font-mono">.php</code>.
                            </p>
                            <div className="mt-5 flex flex-wrap justify-center gap-2">
                                <Button asChild size="sm">
                                    <Link
                                        href={`/dashboard/apps/${app.id}/functions/editor`}
                                    >
                                        <Plus className="mr-1.5 size-4" />
                                        Déployer ma première fonction
                                    </Link>
                                </Button>
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="outline"
                                    onClick={() => setUploadModalOpen(true)}
                                >
                                    <FileUp className="mr-1.5 size-4" />
                                    Importer un fichier
                                </Button>
                            </div>
                        </div>
                    ) : filteredFunctions.length === 0 ? (
                        <div className="px-6 py-12 text-center text-xs text-muted-foreground">
                            Aucune fonction ne correspond à votre filtre actuel.
                        </div>
                    ) : (
                        <div className="overflow-x-auto">
                            <table className="w-full text-left text-xs">
                                <thead>
                                    <tr className="border-b bg-muted/30 text-[11px] font-medium tracking-wider text-muted-foreground uppercase">
                                        <th className="px-4 py-2.5">
                                            Fonction
                                        </th>
                                        <th className="px-4 py-2.5">
                                            URL d&apos;invocation
                                        </th>
                                        <th className="px-4 py-2.5">
                                            Créée le
                                        </th>
                                        <th className="px-4 py-2.5">
                                            Mise à jour
                                        </th>
                                        <th className="px-4 py-2.5">
                                            Exécutions
                                        </th>
                                        <th className="px-4 py-2.5">Statut</th>
                                        <th className="px-4 py-2.5 text-right">
                                            Actions
                                        </th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y">
                                    {filteredFunctions.map((fn) => {
                                        const invokeUrl = `${normalizedApiBase}/functions/${fn.name}/invoke`;
                                        const envCount = Object.keys(
                                            fn.env_variables ?? {},
                                        ).length;
                                        const logsCount = fn.logs?.length ?? 0;
                                        const lastLog = fn.logs?.[0] ?? null;

                                        return (
                                            <tr
                                                key={fn.id}
                                                className="group transition hover:bg-muted/30"
                                            >
                                                <td className="px-4 py-3">
                                                    <div className="flex items-start gap-2.5">
                                                        <div className="mt-0.5 flex size-7 shrink-0 items-center justify-center rounded-md border bg-muted/40 text-emerald-600 dark:text-emerald-400">
                                                            <TerminalSquare className="size-3.5" />
                                                        </div>
                                                        <div className="min-w-0">
                                                            <div className="flex items-center gap-1.5">
                                                                <Link
                                                                    href={`/dashboard/apps/${app.id}/functions/editor/${fn.id}`}
                                                                    className="font-mono text-xs font-semibold text-foreground hover:text-emerald-600 hover:underline dark:hover:text-emerald-400"
                                                                >
                                                                    {fn.name}
                                                                </Link>
                                                                <Badge
                                                                    variant="secondary"
                                                                    className={`h-4 px-1.5 font-mono text-[9px] font-semibold uppercase ${
                                                                        fn.runtime ===
                                                                        'js'
                                                                            ? 'bg-amber-500/15 text-amber-700 dark:text-amber-300'
                                                                            : 'bg-indigo-500/15 text-indigo-700 dark:text-indigo-300'
                                                                    }`}
                                                                >
                                                                    {fn.runtime ===
                                                                    'js'
                                                                        ? 'JS · .js'
                                                                        : 'PHP · .php'}
                                                                </Badge>
                                                            </div>
                                                            <p className="max-w-[240px] truncate text-[11px] text-muted-foreground">
                                                                {fn.description ||
                                                                    (fn.runtime ===
                                                                    'js'
                                                                        ? 'Fonction serverless JavaScript'
                                                                        : 'Fonction serverless PHP')}
                                                            </p>
                                                            {envCount > 0 && (
                                                                <span className="mt-0.5 inline-block font-mono text-[10px] text-amber-600 dark:text-amber-400">
                                                                    {envCount}{' '}
                                                                    secret(s)
                                                                    local(aux)
                                                                </span>
                                                            )}
                                                        </div>
                                                    </div>
                                                </td>

                                                <td className="px-4 py-3">
                                                    <div className="flex items-center gap-1.5">
                                                        <code className="max-w-[260px] truncate rounded border bg-muted/40 px-2 py-1 font-mono text-[11px] text-muted-foreground">
                                                            /functions/{fn.name}
                                                            /invoke
                                                        </code>
                                                        <button
                                                            type="button"
                                                            onClick={() =>
                                                                copyEndpoint(
                                                                    invokeUrl,
                                                                )
                                                            }
                                                            className="inline-flex size-6 items-center justify-center rounded border bg-background text-muted-foreground hover:border-emerald-500/50 hover:text-foreground"
                                                            title="Copier l'URL complète"
                                                        >
                                                            {copiedUrl ===
                                                            invokeUrl ? (
                                                                <Check className="size-3 text-emerald-600" />
                                                            ) : (
                                                                <Copy className="size-3" />
                                                            )}
                                                        </button>
                                                    </div>
                                                </td>

                                                <td className="px-4 py-3 font-mono text-[11px] whitespace-nowrap text-muted-foreground">
                                                    {formatDateTime(
                                                        fn.created_at,
                                                    )}
                                                </td>

                                                <td className="px-4 py-3 font-mono text-[11px] whitespace-nowrap text-muted-foreground">
                                                    {formatDateTime(
                                                        fn.updated_at ??
                                                            fn.created_at,
                                                    )}
                                                </td>

                                                <td className="px-4 py-3 whitespace-nowrap">
                                                    <div className="flex items-center gap-1.5">
                                                        <span className="font-mono font-medium">
                                                            {logsCount}
                                                        </span>
                                                        {lastLog && (
                                                            <Badge
                                                                variant={
                                                                    lastLog.error
                                                                        ? 'destructive'
                                                                        : 'secondary'
                                                                }
                                                                className="h-5 px-1.5 font-mono text-[10px]"
                                                            >
                                                                {lastLog.status}{' '}
                                                                ·{' '}
                                                                {
                                                                    lastLog.duration_ms
                                                                }
                                                                ms
                                                            </Badge>
                                                        )}
                                                    </div>
                                                </td>

                                                <td className="px-4 py-3 whitespace-nowrap">
                                                    <span
                                                        className={`inline-flex items-center gap-1.5 rounded-full border px-2 py-0.5 text-[11px] font-medium ${
                                                            fn.is_active
                                                                ? 'border-emerald-500/30 bg-emerald-500/10 text-emerald-700 dark:text-emerald-300'
                                                                : 'border-red-500/30 bg-red-500/10 text-red-700 dark:text-red-300'
                                                        }`}
                                                    >
                                                        <span
                                                            className={`size-1.5 rounded-full ${
                                                                fn.is_active
                                                                    ? 'bg-emerald-500'
                                                                    : 'bg-red-500'
                                                            }`}
                                                        />
                                                        {fn.is_active
                                                            ? 'Active'
                                                            : 'Désactivée'}
                                                    </span>
                                                </td>

                                                <td className="px-4 py-3 text-right whitespace-nowrap">
                                                    <div className="inline-flex items-center gap-1">
                                                        <Button
                                                            asChild
                                                            size="sm"
                                                            variant="outline"
                                                            className="h-7 px-2.5 text-xs"
                                                        >
                                                            <Link
                                                                href={`/dashboard/apps/${app.id}/functions/editor/${fn.id}`}
                                                            >
                                                                Ouvrir IDE
                                                            </Link>
                                                        </Button>
                                                        <Button
                                                            asChild
                                                            size="icon"
                                                            variant="ghost"
                                                            className="size-7"
                                                            title={`Télécharger .${fn.runtime === 'js' ? 'js' : 'php'}`}
                                                        >
                                                            <a
                                                                href={`/dashboard/apps/${app.id}/functions/${fn.id}/download`}
                                                                download
                                                            >
                                                                <Download className="size-3.5" />
                                                            </a>
                                                        </Button>
                                                        <Button
                                                            type="button"
                                                            size="icon"
                                                            variant="ghost"
                                                            className="size-7 text-red-500 hover:bg-red-500/10 hover:text-red-600"
                                                            onClick={() =>
                                                                setFunctionToDelete(
                                                                    fn,
                                                                )
                                                            }
                                                            title="Supprimer la fonction"
                                                        >
                                                            <Trash2 className="size-3.5" />
                                                        </Button>
                                                    </div>
                                                </td>
                                            </tr>
                                        );
                                    })}
                                </tbody>
                            </table>
                        </div>
                    )}
                </div>
            </div>

            {/* Panneau latéral flottant : Intégration & Stubs IDE */}
            <FloatingSidePanel
                open={sidePanel !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setSidePanel(null);
                    }
                }}
                storageKey="edge-functions"
                defaultWidth={620}
                icon={
                    sidePanel === 'stubs' ? (
                        <Code2 className="size-4" />
                    ) : (
                        <TerminalSquare className="size-4" />
                    )
                }
                title={
                    sidePanel === 'stubs'
                        ? stubsTab === 'js'
                            ? 'Autocomplétion IDE : zenbase-functions.d.ts'
                            : 'Autocomplétion IDE : zenbase-stubs.php'
                        : 'Invoquer vos Edge Functions'
                }
                description={
                    sidePanel === 'stubs' ? (
                        stubsTab === 'js' ? (
                            <>
                                Ajoutez ce fichier{' '}
                                <code className="font-mono">.d.ts</code> à votre
                                projet local pour bénéficier de
                                l&apos;autocomplétion JavaScript/TypeScript sur{' '}
                                <code className="font-mono">context</code> et{' '}
                                <code className="font-mono">event</code>.
                            </>
                        ) : (
                            <>
                                Ajoutez ce fichier à votre projet local pour
                                bénéficier de l&apos;autocomplétion de{' '}
                                <code className="font-mono">$context</code> et{' '}
                                <code className="font-mono">$event</code> dans
                                VS Code ou PhpStorm.
                            </>
                        )
                    ) : (
                        <>
                            Appelez{' '}
                            <code className="font-mono">{sampleFnName}</code>{' '}
                            directement via le SDK JavaScript/TypeScript ou HTTP
                            cURL.
                        </>
                    )
                }
                headerExtra={
                    <div className="inline-flex rounded-lg border bg-muted/40 p-0.5 text-xs">
                        <button
                            type="button"
                            onClick={() => setSidePanel('invoke')}
                            className={`rounded-md px-3 py-1 font-medium transition ${
                                sidePanel === 'invoke'
                                    ? 'bg-background text-foreground shadow-xs'
                                    : 'text-muted-foreground hover:text-foreground'
                            }`}
                        >
                            Intégration (SDK / cURL)
                        </button>
                        <button
                            type="button"
                            onClick={() => setSidePanel('stubs')}
                            className={`rounded-md px-3 py-1 font-medium transition ${
                                sidePanel === 'stubs'
                                    ? 'bg-background text-foreground shadow-xs'
                                    : 'text-muted-foreground hover:text-foreground'
                            }`}
                        >
                            Stubs IDE (.d.ts / .php)
                        </button>
                    </div>
                }
                footer={
                    sidePanel === 'stubs' ? (
                        <>
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                onClick={() => setSidePanel(null)}
                            >
                                Fermer
                            </Button>
                            <Button asChild size="sm">
                                <a
                                    href={
                                        stubsTab === 'js'
                                            ? '/dashboard/stubs/zenbase-functions.d.ts'
                                            : '/dashboard/stubs/zenbase-stubs.php'
                                    }
                                    download
                                >
                                    <Download className="mr-1.5 size-3.5" />
                                    {stubsTab === 'js'
                                        ? 'Télécharger zenbase-functions.d.ts'
                                        : 'Télécharger zenbase-stubs.php'}
                                </a>
                            </Button>
                        </>
                    ) : undefined
                }
            >
                {sidePanel === 'invoke' && (
                    <div className="space-y-4">
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <span className="text-xs font-medium text-muted-foreground">
                                Méthode d&apos;appel
                            </span>
                            <div className="inline-flex rounded-lg border bg-muted/40 p-0.5 text-xs">
                                <button
                                    type="button"
                                    onClick={() => setSnippetTab('sdk')}
                                    className={`rounded-md px-2.5 py-1 font-medium transition ${
                                        snippetTab === 'sdk'
                                            ? 'bg-background text-foreground shadow-xs'
                                            : 'text-muted-foreground hover:text-foreground'
                                    }`}
                                >
                                    @hacp0012/zenbase-sdk
                                </button>
                                <button
                                    type="button"
                                    onClick={() => setSnippetTab('curl')}
                                    className={`rounded-md px-2.5 py-1 font-medium transition ${
                                        snippetTab === 'curl'
                                            ? 'bg-background text-foreground shadow-xs'
                                            : 'text-muted-foreground hover:text-foreground'
                                    }`}
                                >
                                    cURL
                                </button>
                            </div>
                        </div>

                        <div className="flex items-center justify-between gap-2 rounded-xl border bg-muted/30 px-3.5 py-2.5">
                            <div className="min-w-0">
                                <p className="text-[11px] font-semibold text-muted-foreground uppercase">
                                    Endpoint POST exemple
                                </p>
                                <p className="truncate font-mono text-xs">
                                    {sampleInvokeUrl}
                                </p>
                            </div>
                            <Button
                                type="button"
                                size="sm"
                                variant="ghost"
                                onClick={() => copyEndpoint(sampleInvokeUrl)}
                            >
                                {copiedUrl === sampleInvokeUrl ? (
                                    <>
                                        <Check className="mr-1.5 size-3.5 text-emerald-600" />
                                        Copié
                                    </>
                                ) : (
                                    <>
                                        <Copy className="mr-1.5 size-3.5" />
                                        Copier
                                    </>
                                )}
                            </Button>
                        </div>

                        <PrismCodeBlock
                            code={
                                snippetTab === 'sdk'
                                    ? sdkInvokeSnippet
                                    : curlInvokeSnippet
                            }
                            language={
                                snippetTab === 'sdk' ? 'typescript' : 'bash'
                            }
                            title={
                                snippetTab === 'sdk'
                                    ? 'invoke-function.ts'
                                    : 'invoke-function.sh'
                            }
                        />
                    </div>
                )}

                {sidePanel === 'stubs' && (
                    <div className="space-y-3">
                        <div className="inline-flex rounded-lg border bg-muted/40 p-0.5 text-xs">
                            <button
                                type="button"
                                onClick={() => setStubsTab('js')}
                                className={`rounded-md px-2.5 py-1 font-medium transition ${
                                    stubsTab === 'js'
                                        ? 'bg-background text-foreground shadow-xs'
                                        : 'text-muted-foreground hover:text-foreground'
                                }`}
                            >
                                JavaScript / TypeScript (.d.ts)
                            </button>
                            <button
                                type="button"
                                onClick={() => setStubsTab('php')}
                                className={`rounded-md px-2.5 py-1 font-medium transition ${
                                    stubsTab === 'php'
                                        ? 'bg-background text-foreground shadow-xs'
                                        : 'text-muted-foreground hover:text-foreground'
                                }`}
                            >
                                PHP (.php)
                            </button>
                        </div>
                        <PrismCodeBlock
                            code={
                                stubsTab === 'js'
                                    ? jsStubsContent
                                    : stubsContent
                            }
                            language={stubsTab === 'js' ? 'typescript' : 'php'}
                            title={
                                stubsTab === 'js'
                                    ? 'zenbase-functions.d.ts'
                                    : 'zenbase-stubs.php'
                            }
                        />
                    </div>
                )}
            </FloatingSidePanel>

            {/* Modal : Importer et déployer un fichier unique (.js OU .php) */}
            <Dialog
                open={uploadModalOpen}
                onOpenChange={(open) => {
                    setUploadModalOpen(open);
                    if (!open) {
                        setUploadAutoSwitchedNote(null);
                    }
                }}
            >
                <DialogContent className="sm:max-w-lg">
                    <DialogHeader>
                        <DialogTitle>
                            Déployer une fonction depuis un fichier
                        </DialogTitle>
                        <DialogDescription>
                            Un déploiement cible{' '}
                            <strong className="font-medium text-foreground">
                                un seul fichier
                            </strong>{' '}
                            à la fois. Choisissez d&apos;abord le langage de
                            votre fonction, puis sélectionnez le fichier
                            correspondant.
                        </DialogDescription>
                    </DialogHeader>
                    <form
                        onSubmit={handleUploadFunctionFile}
                        className="space-y-4"
                    >
                        {/* Sélecteur exclusif de langage (1 seul runtime par déploiement) */}
                        <div className="space-y-1.5">
                            <Label>
                                1. Langage de la fonction (choix exclusif)
                            </Label>
                            <div
                                role="radiogroup"
                                aria-label="Choisir le runtime de la fonction"
                                className="grid grid-cols-2 gap-2"
                            >
                                <button
                                    type="button"
                                    role="radio"
                                    aria-checked={
                                        uploadForm.data.runtime === 'js'
                                    }
                                    onClick={() =>
                                        handleUploadRuntimeSwitch('js')
                                    }
                                    className={`flex flex-col items-start gap-1 rounded-lg border p-3 text-left transition ${
                                        uploadForm.data.runtime === 'js'
                                            ? 'border-amber-500 bg-amber-500/10 ring-1 ring-amber-500/40'
                                            : 'border-border bg-muted/20 hover:bg-muted/40'
                                    }`}
                                >
                                    <div className="flex w-full items-center justify-between gap-2">
                                        <span className="font-mono text-xs font-semibold text-amber-700 dark:text-amber-300">
                                            JavaScript (Node.js)
                                        </span>
                                        <Badge
                                            variant="secondary"
                                            className="h-4 px-1.5 font-mono text-[9px]"
                                        >
                                            1 fichier .js
                                        </Badge>
                                    </div>
                                    <span className="text-[11px] text-muted-foreground">
                                        Recommandé · async/await
                                    </span>
                                </button>

                                <button
                                    type="button"
                                    role="radio"
                                    aria-checked={
                                        uploadForm.data.runtime === 'php'
                                    }
                                    onClick={() =>
                                        handleUploadRuntimeSwitch('php')
                                    }
                                    className={`flex flex-col items-start gap-1 rounded-lg border p-3 text-left transition ${
                                        uploadForm.data.runtime === 'php'
                                            ? 'border-indigo-500 bg-indigo-500/10 ring-1 ring-indigo-500/40'
                                            : 'border-border bg-muted/20 hover:bg-muted/40'
                                    }`}
                                >
                                    <div className="flex w-full items-center justify-between gap-2">
                                        <span className="font-mono text-xs font-semibold text-indigo-700 dark:text-indigo-300">
                                            PHP 8.5
                                        </span>
                                        <Badge
                                            variant="secondary"
                                            className="h-4 px-1.5 font-mono text-[9px]"
                                        >
                                            1 fichier .php
                                        </Badge>
                                    </div>
                                    <span className="text-[11px] text-muted-foreground">
                                        Closure synchrone sandboxée
                                    </span>
                                </button>
                            </div>
                        </div>

                        {/* Sélection du fichier unique correspondant */}
                        <div className="space-y-1.5">
                            <Label htmlFor="function-upload-file">
                                2.{' '}
                                {uploadForm.data.runtime === 'js'
                                    ? 'Fichier JavaScript unique (.js ou .mjs)'
                                    : 'Fichier PHP unique (.php)'}
                            </Label>
                            <Input
                                key={uploadForm.data.runtime}
                                id="function-upload-file"
                                type="file"
                                accept={
                                    uploadForm.data.runtime === 'js'
                                        ? '.js,.mjs,text/javascript,application/javascript'
                                        : '.php,text/php,application/x-httpd-php'
                                }
                                onChange={(e) => {
                                    const file = e.target.files?.[0] ?? null;
                                    if (!file) {
                                        uploadForm.setData('file', null);
                                        setUploadAutoSwitchedNote(null);
                                        return;
                                    }

                                    const lowerName = file.name.toLowerCase();
                                    const detectedRuntime: ZenbaseFunctionRuntime | null =
                                        lowerName.endsWith('.js') ||
                                        lowerName.endsWith('.mjs')
                                            ? 'js'
                                            : lowerName.endsWith('.php')
                                              ? 'php'
                                              : null;

                                    let nextRuntime = uploadForm.data.runtime;
                                    if (
                                        detectedRuntime &&
                                        detectedRuntime !==
                                            uploadForm.data.runtime
                                    ) {
                                        nextRuntime = detectedRuntime;
                                        setUploadAutoSwitchedNote(
                                            `Runtime basculé automatiquement sur ${detectedRuntime === 'js' ? 'JavaScript (.js)' : 'PHP 8.5 (.php)'} selon l'extension du fichier sélectionné.`,
                                        );
                                    } else {
                                        setUploadAutoSwitchedNote(null);
                                    }

                                    const inferredName =
                                        uploadForm.data.name ||
                                        file.name
                                            .replace(/\.(php|m?js)$/i, '')
                                            .replace(/[^a-zA-Z0-9_-]/g, '-');

                                    uploadForm.setData((prev) => ({
                                        ...prev,
                                        file,
                                        runtime: nextRuntime,
                                        name: inferredName,
                                    }));
                                }}
                                required
                            />
                            <p className="text-[11px] text-muted-foreground">
                                {uploadForm.data.runtime === 'js' ? (
                                    <>
                                        Signature attendue :{' '}
                                        <code className="font-mono">
                                            export default async function
                                            (event, context)
                                        </code>
                                    </>
                                ) : (
                                    <>
                                        Signature attendue :{' '}
                                        <code className="font-mono">
                                            return function ($event, $context)
                                        </code>
                                    </>
                                )}
                            </p>
                            {uploadAutoSwitchedNote && (
                                <p className="text-[11px] text-amber-600 dark:text-amber-400">
                                    {uploadAutoSwitchedNote}
                                </p>
                            )}
                            {uploadForm.data.file && (
                                <div className="flex items-center justify-between gap-2 rounded-lg border border-emerald-500/30 bg-emerald-500/10 px-3 py-1.5 text-[11px] text-emerald-700 dark:text-emerald-300">
                                    <span className="truncate font-mono font-medium">
                                        1 fichier prêt :{' '}
                                        {uploadForm.data.file.name}
                                    </span>
                                    <Badge
                                        variant="secondary"
                                        className="h-4 shrink-0 px-1.5 font-mono text-[9px] uppercase"
                                    >
                                        {uploadForm.data.runtime === 'js'
                                            ? 'JS'
                                            : 'PHP'}
                                    </Badge>
                                </div>
                            )}
                            {(uploadForm.errors.file ||
                                uploadForm.errors.runtime) && (
                                <p className="text-xs text-red-500">
                                    {uploadForm.errors.file ||
                                        uploadForm.errors.runtime}
                                </p>
                            )}
                        </div>

                        <div className="space-y-1.5">
                            <Label htmlFor="upload-fn-name">
                                3. Nom de la fonction (slug)
                            </Label>
                            <Input
                                id="upload-fn-name"
                                value={uploadForm.data.name}
                                onChange={(e) =>
                                    uploadForm.setData('name', e.target.value)
                                }
                                placeholder="Ex: process-webhook"
                                className="font-mono text-xs"
                            />
                            <p className="text-[11px] text-muted-foreground">
                                Si une fonction porte déjà ce slug, son code et
                                son runtime seront mis à jour.
                            </p>
                        </div>

                        <div className="space-y-1.5">
                            <Label htmlFor="upload-fn-desc">
                                Description (optionnelle)
                            </Label>
                            <Input
                                id="upload-fn-desc"
                                value={uploadForm.data.description}
                                onChange={(e) =>
                                    uploadForm.setData(
                                        'description',
                                        e.target.value,
                                    )
                                }
                                placeholder="Traitement de webhook Stripe..."
                                className="text-xs"
                            />
                        </div>

                        <DialogFooter>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => setUploadModalOpen(false)}
                            >
                                Annuler
                            </Button>
                            <Button
                                type="submit"
                                disabled={
                                    uploadForm.processing ||
                                    !uploadForm.data.file
                                }
                            >
                                {uploadForm.data.runtime === 'js'
                                    ? 'Déployer le fichier .js'
                                    : 'Déployer le fichier .php'}
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            <ConfirmActionDialog
                open={functionToDelete !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setFunctionToDelete(null);
                    }
                }}
                variant="destructive"
                title={`Supprimer la fonction « ${functionToDelete?.name ?? ''} » ?`}
                description="Cette Web Function serverless sera définitivement supprimée de l'application."
                warningNote={`Tout appel SDK vers zb.functions.invoke('${functionToDelete?.name ?? ''}') retournera immédiatement une erreur 404.`}
                confirmLabel="Supprimer la fonction"
                onConfirm={() => {
                    if (!functionToDelete) {
                        return;
                    }
                    router.delete(
                        `/dashboard/apps/${app.id}/functions/${functionToDelete.id}`,
                        { preserveScroll: true },
                    );
                }}
            />
        </>
    );
}

ClientAppFunctions.layout = {
    breadcrumbs: [
        {
            title: 'Mes Applications',
            href: dashboard(),
        },
        {
            title: 'Edge / Web Functions',
            href: '#',
        },
    ],
};
