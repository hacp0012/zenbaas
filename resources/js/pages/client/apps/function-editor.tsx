import { Head, Link, router, usePage } from '@inertiajs/react';
import {
    AlertTriangle,
    ArrowLeft,
    ArrowLeftRight,
    Calendar,
    Check,
    Clock,
    Copy,
    Download,
    FileUp,
    PanelRightOpen,
    Play,
    Save,
    SlidersHorizontal,
    Sparkles,
    TerminalSquare,
    Trash2,
} from 'lucide-react';
import { useMemo, useState } from 'react';
import type { ChangeEvent, FormEvent } from 'react';
import { ConfirmActionDialog } from '@/components/confirm-action-dialog';
import { FloatingSidePanel } from '@/components/floating-side-panel';
import { MonacoCodeEditor } from '@/components/monaco-code-editor';
import { PrismCodeBlock } from '@/components/prism-code-block';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { getApiBaseUrl } from '@/lib/app-url';
import { dashboard } from '@/routes';
import type {
    Auth,
    ZenbaseApp,
    ZenbaseFunction,
    ZenbaseFunctionRuntime,
} from '@/types';

const DEFAULT_JS_FUNCTION_TEMPLATE = `/**
 * @param {ZenbaseEvent} event
 * @param {ZenbaseContext} context
 */
export default async function (event, context) {
    // 1. Lire le payload JSON transmis par le SDK
    const name = event.payload?.name ?? 'Développeur Zenbase';

    // 2. Interagir avec la base SQLite NoSQL de l'application
    const record = await context.database.collection('events').create({
        greeting: \`Bonjour, \${name} !\`,
        user_id: context.auth.id(),
        timestamp: Math.floor(Date.now() / 1000),
    });

    // 3. Lire une variable d'environnement (context.env)
    const appEnv = context.env.APP_ENV ?? 'production';

    return {
        status: 200,
        data: {
            success: true,
            environment: appEnv,
            record,
        },
    };
}`;

const DEFAULT_PHP_FUNCTION_TEMPLATE = `<?php

return function($event, $context) {
    // 1. Lire le payload JSON transmis par le SDK
    $name = $event['payload']['name'] ?? 'Développeur Zenbase';

    // 2. Interagir avec la base SQLite NoSQL de l'application
    $record = $context->database->collection('events')->create([
        'greeting' => "Bonjour, {$name} !",
        'user_id' => $context->auth->id(),
        'timestamp' => time(),
    ]);

    // 3. Lire une variable d'environnement ($context->env)
    $appEnv = $context->env['APP_ENV'] ?? 'production';

    return [
        'status' => 200,
        'data' => [
            'success' => true,
            'environment' => $appEnv,
            'record' => $record,
        ],
    ];
};`;

const QUICK_JS_SNIPPETS = [
    {
        label: 'NoSQL: Insérer',
        code: `\n    const doc = await context.database.collection('items').create({\n        title: 'Nouveau',\n        active: true,\n    });\n`,
    },
    {
        label: 'NoSQL: Requête',
        code: `\n    const items = await context.database.collection('items')\n        .where('active', '==', true)\n        .orderBy('created_at', 'desc')\n        .limit(20)\n        .get();\n`,
    },
    {
        label: 'Storage: Upload',
        code: `\n    const file = await context.storage.upload('exports/rapport.json', JSON.stringify({ ok: true }), 'application/json');\n`,
    },
    {
        label: 'Auth: Vérifier',
        code: `\n    if (!context.auth.check()) {\n        return { status: 401, data: { error: 'Authentification requise' } };\n    }\n`,
    },
    {
        label: 'Mail: Envoyer',
        code: `\n    const mailResult = await context.mail.send({\n        to: event.payload?.email ?? 'client@exemple.com',\n        subject: 'Notification Zenbase',\n        html: '<p>Bonjour depuis votre Web Function JS !</p>',\n    });\n`,
    },
    {
        label: 'HTTP: POST HTTPS',
        code: `\n    const httpResponse = await context.http\n        .withToken(context.env.API_TOKEN ?? '')\n        .post('https://api.exemple.com/v1/events', {\n            event: 'ping',\n        });\n`,
    },
    {
        label: 'Realtime: Broadcast',
        code: `\n    await context.realtime.broadcast('notifications', 'alert', { message: 'Hello!' });\n`,
    },
    {
        label: 'Push: Topic',
        code: `\n    await context.push.sendToTopic('news', 'Nouveau message', 'Contenu de la notification');\n`,
    },
];

const QUICK_PHP_SNIPPETS = [
    {
        label: 'NoSQL: Insérer',
        code: `\n    $doc = $context->database->collection('items')->create([\n        'title' => 'Nouveau',\n        'active' => true,\n    ]);\n`,
    },
    {
        label: 'NoSQL: Requête',
        code: `\n    $items = $context->database->collection('items')\n        ->where('active', '==', true)\n        ->orderBy('created_at', 'desc')\n        ->limit(20)\n        ->get();\n`,
    },
    {
        label: 'Storage: Upload',
        code: `\n    $file = $context->storage->upload('exports/rapport.json', json_encode(['ok' => true]), 'application/json');\n`,
    },
    {
        label: 'Auth: Vérifier',
        code: `\n    if (! $context->auth->check()) {\n        return ['status' => 401, 'data' => ['error' => 'Authentification requise']];\n    }\n`,
    },
    {
        label: 'Mail: Envoyer',
        code: `\n    $mailResult = $context->mail->send([\n        'to' => $event['payload']['email'] ?? 'client@exemple.com',\n        'subject' => 'Notification Zenbase',\n        'html' => '<p>Bonjour depuis votre Web Function !</p>',\n    ]);\n`,
    },
    {
        label: 'HTTP: POST HTTPS',
        code: `\n    $httpResponse = $context->http\n        ->withToken($context->env['API_TOKEN'] ?? '')\n        ->post('https://api.exemple.com/v1/events', [\n            'event' => 'ping',\n        ]);\n`,
    },
    {
        label: 'Realtime: Broadcast',
        code: `\n    $context->realtime->broadcast('notifications', 'alert', ['message' => 'Hello!']);\n`,
    },
    {
        label: 'Push: Topic',
        code: `\n    $context->push->sendToTopic('news', 'Nouveau message', 'Contenu de la notification');\n`,
    },
];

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

type FunctionEditorProps = {
    app: ZenbaseApp;
    apiBaseUrl?: string;
    activeFunction: ZenbaseFunction | null;
    stubsContent?: string;
    jsStubsContent?: string;
    jsRunnerConfigured?: boolean;
    maxFunctionsPerApp?: number | null;
    globalEnv?: Record<string, string>;
};

export default function ClientAppFunctionEditor(props: FunctionEditorProps) {
    return (
        <FunctionEditorWorkspace
            key={props.activeFunction?.id ?? 'new-function'}
            {...props}
        />
    );
}

function FunctionEditorWorkspace({
    app,
    apiBaseUrl,
    activeFunction,
    jsRunnerConfigured = true,
    maxFunctionsPerApp,
    globalEnv = {},
}: FunctionEditorProps) {
    const { auth, flash, errors } = usePage<{
        auth: Auth;
        flash?: {
            success?: string;
            error?: string;
            functionResult?: {
                function_id: string;
                function_name: string;
                status: number;
                data: unknown;
                error: string | null;
                duration_ms: number;
            };
        };
        errors?: Record<string, string>;
    }>().props;

    const isEditingExisting = Boolean(activeFunction);
    const resolvedMaxFunctions =
        maxFunctionsPerApp !== undefined
            ? maxFunctionsPerApp
            : (auth?.user?.max_functions_per_app ?? null);
    const currentFunctionsCount =
        app.functions?.length ?? app.functions_count ?? 0;
    const isCreationQuotaReached =
        !isEditingExisting &&
        resolvedMaxFunctions !== null &&
        currentFunctionsCount >= resolvedMaxFunctions;
    const initialRuntime: ZenbaseFunctionRuntime =
        activeFunction?.runtime ?? 'js';

    const [runtimeSelected, setRuntimeSelected] =
        useState<boolean>(isEditingExisting);
    const [fnName, setFnName] = useState(activeFunction?.name ?? '');
    const [fnRuntime, setFnRuntime] =
        useState<ZenbaseFunctionRuntime>(initialRuntime);
    const [fnDescription, setFnDescription] = useState(
        activeFunction?.description ?? '',
    );
    const [fnCode, setFnCode] = useState(
        activeFunction?.code ??
            (initialRuntime === 'js'
                ? DEFAULT_JS_FUNCTION_TEMPLATE
                : DEFAULT_PHP_FUNCTION_TEMPLATE),
    );
    const [fnActive, setFnActive] = useState<boolean>(
        activeFunction?.is_active ?? true,
    );
    const [testPayload, setTestPayload] = useState(
        '{\n  "name": "Alex",\n  "action": "ping"\n}',
    );
    const [rightTab, setRightTab] = useState<'test' | 'logs' | 'secrets'>(
        'test',
    );
    const [inspectorOpen, setInspectorOpen] = useState<boolean>(() =>
        Boolean(
            flash?.functionResult &&
            activeFunction &&
            flash.functionResult.function_id === activeFunction.id,
        ),
    );
    const [copiedEndpoint, setCopiedEndpoint] = useState(false);
    const [confirmDeleteOpen, setConfirmDeleteOpen] = useState(false);

    const isJs = fnRuntime === 'js';
    const fileExtension = isJs ? 'js' : 'php';
    const deployedExtension = activeFunction?.runtime === 'js' ? 'js' : 'php';
    const quickSnippets = isJs ? QUICK_JS_SNIPPETS : QUICK_PHP_SNIPPETS;
    const envPageHref = activeFunction
        ? `/dashboard/apps/${app.id}/functions/env?function=${activeFunction.id}`
        : `/dashboard/apps/${app.id}/functions/env`;

    const runtimeCodeMismatch = useMemo(() => {
        const trimmed = fnCode.trim();
        if (!trimmed) {
            return null;
        }
        if (isJs && /^<\?php\b/i.test(trimmed)) {
            return 'Votre code commence par <?php alors que le runtime est JavaScript (.js). Remplacez le code par un script JavaScript valide.';
        }
        if (!isJs && /\bexport\s+default\b/.test(trimmed)) {
            return 'Votre code utilise « export default » alors que le runtime est PHP 8.5 (.php). Adaptez le code en PHP valide.';
        }

        return null;
    }, [fnCode, isJs]);

    function handleSelectInitialRuntime(nextRuntime: ZenbaseFunctionRuntime) {
        setFnRuntime(nextRuntime);
        setFnCode(
            nextRuntime === 'js'
                ? DEFAULT_JS_FUNCTION_TEMPLATE
                : DEFAULT_PHP_FUNCTION_TEMPLATE,
        );
        setRuntimeSelected(true);
    }

    function handleRuntimeChange(nextRuntime: ZenbaseFunctionRuntime) {
        if (isEditingExisting || nextRuntime === fnRuntime) {
            return;
        }
        const trimmed = fnCode.trim();
        const isUnmodifiedDefault =
            trimmed === '' ||
            trimmed === DEFAULT_JS_FUNCTION_TEMPLATE.trim() ||
            trimmed === DEFAULT_PHP_FUNCTION_TEMPLATE.trim();

        setFnRuntime(nextRuntime);
        if (isUnmodifiedDefault) {
            setFnCode(
                nextRuntime === 'js'
                    ? DEFAULT_JS_FUNCTION_TEMPLATE
                    : DEFAULT_PHP_FUNCTION_TEMPLATE,
            );
        }
    }

    const allEnvKeys = useMemo(() => {
        const keys = new Set<string>([
            ...Object.keys(globalEnv),
            ...Object.keys(activeFunction?.env_variables ?? {}),
        ]);

        return Array.from(keys);
    }, [globalEnv, activeFunction]);

    const normalizedApiBase = getApiBaseUrl(apiBaseUrl);
    const invokeEndpoint = activeFunction
        ? `${normalizedApiBase}/functions/${activeFunction.name}/invoke`
        : `${normalizedApiBase}/functions/${fnName || 'ma-fonction'}/invoke`;

    function handleCopyEndpoint() {
        void navigator.clipboard.writeText(invokeEndpoint);
        setCopiedEndpoint(true);
        setTimeout(() => setCopiedEndpoint(false), 2000);
    }

    function handleLocalFunctionFileRead(e: ChangeEvent<HTMLInputElement>) {
        if (isEditingExisting) {
            return;
        }
        const file = e.target.files?.[0];
        if (!file) {
            return;
        }
        const lowerName = file.name.toLowerCase();
        const detectedRuntime: ZenbaseFunctionRuntime =
            lowerName.endsWith('.js') || lowerName.endsWith('.mjs')
                ? 'js'
                : 'php';

        const reader = new FileReader();
        reader.onload = () => {
            const content =
                typeof reader.result === 'string' ? reader.result : '';
            setFnRuntime(detectedRuntime);
            setFnCode(content);
            setRuntimeSelected(true);
            if (!fnName.trim()) {
                const slug = file.name
                    .replace(/\.(php|m?js)$/i, '')
                    .replace(/[^a-zA-Z0-9_-]/g, '-');
                setFnName(slug);
            }
        };
        reader.readAsText(file);
    }

    function handleSaveFunction(e: FormEvent) {
        e.preventDefault();
        if (isEditingExisting && activeFunction) {
            router.put(
                `/dashboard/apps/${app.id}/functions/${activeFunction.id}`,
                {
                    name: fnName,
                    runtime: fnRuntime,
                    description: fnDescription,
                    code: fnCode,
                    is_active: fnActive,
                    env_variables: activeFunction.env_variables ?? {},
                },
                { preserveScroll: true },
            );
        } else {
            router.post(
                `/dashboard/apps/${app.id}/functions`,
                {
                    name: fnName,
                    runtime: fnRuntime,
                    description: fnDescription,
                    code: fnCode,
                    env_variables: {},
                    redirect_to_editor: true,
                },
                { preserveScroll: true },
            );
        }
    }

    function handleInvokeCurrentFunction() {
        if (!activeFunction) {
            return;
        }
        router.post(
            `/dashboard/apps/${app.id}/functions/${activeFunction.id}/invoke`,
            { payload: testPayload },
            { preserveScroll: true },
        );
    }

    const logsCount = activeFunction?.logs?.length ?? 0;

    return (
        <>
            <Head
                title={`${app.name} — IDE Edge Function (${activeFunction?.name ?? 'Nouvelle Fonction'})`}
            />
            <div className="flex flex-1 flex-col gap-4">
                {/* Function Detail Header */}
                <div className="rounded-xl bg-card px-4 py-3.5 shadow-xs">
                    <div className="flex flex-wrap items-center justify-between gap-3">
                        <div className="flex flex-wrap items-center gap-3">
                            <Button asChild size="sm" variant="secondary">
                                <Link
                                    href={`/dashboard/apps/${app.id}/functions`}
                                >
                                    <ArrowLeft className="mr-1.5 size-3.5" />
                                    Fonctions
                                </Link>
                            </Button>
                            <div>
                                <div className="flex flex-wrap items-center gap-2">
                                    <TerminalSquare className="size-4 text-emerald-600" />
                                    <h2 className="font-mono text-base font-bold">
                                        {isEditingExisting
                                            ? `${activeFunction?.name}.${fileExtension}`
                                            : runtimeSelected
                                              ? `${fnName || 'nouvelle-fonction'}.${fileExtension}`
                                              : 'Nouvelle Edge Function'}
                                    </h2>
                                    {(isEditingExisting || runtimeSelected) && (
                                        <Badge
                                            variant="secondary"
                                            className={`h-5 px-2 font-mono text-[10px] font-semibold ${
                                                isJs
                                                    ? 'bg-amber-500/15 text-amber-700 dark:text-amber-300'
                                                    : 'bg-indigo-500/15 text-indigo-700 dark:text-indigo-300'
                                            }`}
                                        >
                                            {isJs ? 'JS · Node.js' : 'PHP 8.5'}
                                        </Badge>
                                    )}
                                    {(isEditingExisting || runtimeSelected) && (
                                        <span
                                            className={`inline-flex items-center gap-1.5 rounded-full px-2 py-0.5 text-[10px] font-medium ${
                                                fnActive
                                                    ? 'bg-emerald-500/15 text-emerald-700 dark:text-emerald-300'
                                                    : 'bg-red-500/15 text-red-700 dark:text-red-300'
                                            }`}
                                        >
                                            <span
                                                className={`size-1.5 rounded-full ${fnActive ? 'bg-emerald-500' : 'bg-red-500'}`}
                                            />
                                            {fnActive ? 'Active' : 'Désactivée'}
                                        </span>
                                    )}
                                </div>
                                <div className="mt-1 flex flex-wrap items-center gap-x-3 gap-y-1 text-[11px] text-muted-foreground">
                                    {activeFunction?.created_at && (
                                        <span className="inline-flex items-center gap-1 font-mono">
                                            <Clock className="size-3" />
                                            Créée le{' '}
                                            {formatDateTime(
                                                activeFunction.created_at,
                                            )}
                                        </span>
                                    )}
                                    {auth?.user?.created_at && (
                                        <span className="inline-flex items-center gap-1">
                                            <Calendar className="size-3 text-emerald-600 dark:text-emerald-400" />
                                            Compte créé le{' '}
                                            {new Date(
                                                auth.user.created_at,
                                            ).toLocaleDateString('fr-FR')}
                                        </span>
                                    )}
                                </div>
                            </div>
                        </div>

                        <div className="flex flex-wrap items-center gap-2">
                            {!isEditingExisting && runtimeSelected && (
                                <>
                                    <Button
                                        type="button"
                                        size="sm"
                                        variant="outline"
                                        onClick={() =>
                                            setRuntimeSelected(false)
                                        }
                                    >
                                        <ArrowLeftRight className="mr-1.5 size-3.5" />
                                        Changer de langage
                                    </Button>

                                    <label className="inline-flex h-8 cursor-pointer items-center gap-1.5 rounded-md bg-secondary px-2.5 text-xs font-medium text-secondary-foreground hover:bg-secondary/80">
                                        <FileUp className="size-3.5 text-emerald-600" />
                                        <span>
                                            Charger un fichier .{fileExtension}
                                        </span>
                                        <input
                                            type="file"
                                            accept={
                                                isJs
                                                    ? '.js,.mjs,.php,text/javascript,text/plain'
                                                    : '.php,.js,.mjs,text/php,text/plain'
                                            }
                                            className="hidden"
                                            onChange={
                                                handleLocalFunctionFileRead
                                            }
                                        />
                                    </label>
                                </>
                            )}

                            {activeFunction && (
                                <Button asChild size="sm" variant="secondary">
                                    <a
                                        href={`/dashboard/apps/${app.id}/functions/${activeFunction.id}/download`}
                                        download
                                    >
                                        <Download className="mr-1.5 size-3.5" />
                                        Télécharger .{deployedExtension}
                                    </a>
                                </Button>
                            )}

                            <Button asChild size="sm" variant="secondary">
                                <Link href={envPageHref}>
                                    <SlidersHorizontal className="mr-1.5 size-3.5 text-amber-500" />
                                    Secrets ({allEnvKeys.length})
                                </Link>
                            </Button>

                            {(isEditingExisting || runtimeSelected) && (
                                <Button
                                    type="button"
                                    size="sm"
                                    variant={
                                        inspectorOpen ? 'default' : 'outline'
                                    }
                                    onClick={() => setInspectorOpen((v) => !v)}
                                >
                                    <PanelRightOpen className="mr-1.5 size-3.5" />
                                    Tester &amp; Logs ({logsCount})
                                </Button>
                            )}
                        </div>
                    </div>

                    {/* Endpoint bar */}
                    {isCreationQuotaReached && (
                        <div className="mt-3 flex items-start gap-2 rounded-lg border border-amber-500/30 bg-amber-500/10 px-3 py-2 text-xs text-amber-800 dark:text-amber-200">
                            <AlertTriangle className="mt-0.5 size-4 shrink-0 text-amber-600 dark:text-amber-400" />
                            <span>
                                Quota atteint ({currentFunctionsCount} /{' '}
                                {resolvedMaxFunctions} Web Functions pour cette
                                application). La création d&apos;une nouvelle
                                fonction est bloquée, mais vos fonctions
                                existantes restent éditables.
                            </span>
                        </div>
                    )}
                    {(isEditingExisting || runtimeSelected) && (
                        <div className="mt-3 flex flex-wrap items-center justify-between gap-2 rounded-lg bg-muted/40 px-3 py-1.5 text-xs">
                            <div className="flex min-w-0 items-center gap-2">
                                <Badge
                                    variant="secondary"
                                    className="h-5 bg-emerald-500/15 font-mono text-[10px] text-emerald-700 dark:text-emerald-300"
                                >
                                    POST
                                </Badge>
                                <code className="truncate font-mono text-[11px] text-muted-foreground">
                                    {invokeEndpoint}
                                </code>
                            </div>
                            <button
                                type="button"
                                onClick={handleCopyEndpoint}
                                className="inline-flex items-center gap-1 text-[11px] font-medium text-emerald-600 hover:underline dark:text-emerald-400"
                            >
                                {copiedEndpoint ? (
                                    <>
                                        <Check className="size-3" />
                                        Copié
                                    </>
                                ) : (
                                    <>
                                        <Copy className="size-3" />
                                        Copier URL
                                    </>
                                )}
                            </button>
                        </div>
                    )}
                </div>

                {(errors?.code || errors?.name || errors?.runtime) && (
                    <div className="rounded-xl bg-red-500/10 px-4 py-3 text-xs font-medium text-red-700 dark:text-red-300">
                        {errors.code || errors.name || errors.runtime}
                    </div>
                )}

                {!isEditingExisting && !runtimeSelected ? (
                    /* Mode Création : Sélection explicite du langage avant l'initialisation de l'IDE */
                    <div className="flex flex-1 items-center justify-center rounded-xl bg-card p-6 shadow-xs sm:p-10">
                        <div className="w-full max-w-xl space-y-8">
                            <div className="space-y-1.5 text-center">
                                <Badge
                                    variant="secondary"
                                    className="font-mono text-[10px] uppercase"
                                >
                                    Étape 1 · Initialisation du fichier
                                </Badge>
                                <h3 className="text-lg font-semibold tracking-tight">
                                    Dans quel langage souhaitez-vous créer cette
                                    fonction ?
                                </h3>
                                <p className="mx-auto max-w-md text-xs text-muted-foreground">
                                    Une Edge Function correspond à{' '}
                                    <strong className="font-medium text-foreground">
                                        un seul fichier
                                    </strong>
                                    . Sélectionnez le langage souhaité pour
                                    initialiser l&apos;éditeur.
                                </p>
                            </div>

                            <div className="grid grid-cols-2 gap-6 sm:gap-10">
                                <button
                                    type="button"
                                    onClick={() =>
                                        handleSelectInitialRuntime('js')
                                    }
                                    className="group flex flex-col items-center gap-4 border-0 bg-transparent p-3 text-center focus-visible:outline-none"
                                >
                                    <div className="flex size-24 items-center justify-center rounded-full bg-amber-500/15 text-amber-600 transition-all duration-200 group-hover:scale-105 group-hover:bg-amber-500/25 group-focus-visible:ring-2 group-focus-visible:ring-amber-500 dark:text-amber-300">
                                        <svg
                                            viewBox="0 0 48 48"
                                            className="size-11"
                                            fill="none"
                                            aria-hidden="true"
                                        >
                                            <rect
                                                x="6"
                                                y="6"
                                                width="36"
                                                height="36"
                                                rx="9"
                                                fill="currentColor"
                                                fillOpacity="0.16"
                                            />
                                            <text
                                                x="24"
                                                y="30.5"
                                                textAnchor="middle"
                                                fill="currentColor"
                                                fontSize="18"
                                                fontWeight="800"
                                                fontFamily="ui-monospace, SFMono-Regular, Menlo, monospace"
                                            >
                                                JS
                                            </text>
                                        </svg>
                                    </div>
                                    <div className="space-y-1.5">
                                        <div className="flex flex-wrap items-center justify-center gap-1.5">
                                            <span className="font-mono text-sm font-bold text-foreground transition-colors group-hover:text-amber-700 dark:group-hover:text-amber-300">
                                                JavaScript
                                            </span>
                                            <Badge
                                                variant="secondary"
                                                className="h-4 bg-amber-500/15 px-1.5 font-mono text-[9px] text-amber-700 dark:text-amber-300"
                                            >
                                                .js · Recommandé
                                            </Badge>
                                        </div>
                                        <p className="mx-auto max-w-[210px] text-xs leading-relaxed text-muted-foreground">
                                            Node.js{' '}
                                            <code className="font-mono">
                                                async/await
                                            </code>{' '}
                                            avec autocomplétion{' '}
                                            <code className="font-mono">
                                                context
                                            </code>{' '}
                                            et{' '}
                                            <code className="font-mono">
                                                event
                                            </code>
                                            .
                                        </p>
                                    </div>
                                </button>

                                <button
                                    type="button"
                                    onClick={() =>
                                        handleSelectInitialRuntime('php')
                                    }
                                    className="group flex flex-col items-center gap-4 border-0 bg-transparent p-3 text-center focus-visible:outline-none"
                                >
                                    <div className="flex size-24 items-center justify-center rounded-full bg-indigo-500/15 text-indigo-600 transition-all duration-200 group-hover:scale-105 group-hover:bg-indigo-500/25 group-focus-visible:ring-2 group-focus-visible:ring-indigo-500 dark:text-indigo-300">
                                        <svg
                                            viewBox="0 0 48 48"
                                            className="size-11"
                                            fill="none"
                                            aria-hidden="true"
                                        >
                                            <ellipse
                                                cx="24"
                                                cy="24"
                                                rx="19"
                                                ry="13"
                                                fill="currentColor"
                                                fillOpacity="0.16"
                                            />
                                            <text
                                                x="24"
                                                y="28.5"
                                                textAnchor="middle"
                                                fill="currentColor"
                                                fontSize="13.5"
                                                fontWeight="800"
                                                fontFamily="ui-monospace, SFMono-Regular, Menlo, monospace"
                                            >
                                                PHP
                                            </text>
                                        </svg>
                                    </div>
                                    <div className="space-y-1.5">
                                        <div className="flex flex-wrap items-center justify-center gap-1.5">
                                            <span className="font-mono text-sm font-bold text-foreground transition-colors group-hover:text-indigo-700 dark:group-hover:text-indigo-300">
                                                PHP 8.5
                                            </span>
                                            <Badge
                                                variant="secondary"
                                                className="h-4 bg-indigo-500/15 px-1.5 font-mono text-[9px] text-indigo-700 dark:text-indigo-300"
                                            >
                                                .php
                                            </Badge>
                                        </div>
                                        <p className="mx-auto max-w-[210px] text-xs leading-relaxed text-muted-foreground">
                                            Closure synchrone sandboxée avec
                                            autocomplétion{' '}
                                            <code className="font-mono">
                                                $context
                                            </code>{' '}
                                            et{' '}
                                            <code className="font-mono">
                                                $event
                                            </code>
                                            .
                                        </p>
                                    </div>
                                </button>
                            </div>

                            <div className="flex flex-wrap items-center justify-center gap-2 pt-2 text-xs text-muted-foreground">
                                <span>
                                    Vous avez déjà un fichier prêt sur votre
                                    poste ?
                                </span>
                                <label className="inline-flex cursor-pointer items-center gap-1.5 rounded-md bg-secondary px-2.5 py-1 text-xs font-medium text-secondary-foreground hover:bg-secondary/80">
                                    <FileUp className="size-3.5 text-emerald-600" />
                                    <span>Charger un fichier local</span>
                                    <input
                                        type="file"
                                        accept=".js,.mjs,.php,text/javascript,text/php,text/plain"
                                        className="hidden"
                                        onChange={handleLocalFunctionFileRead}
                                    />
                                </label>
                            </div>
                        </div>
                    </div>
                ) : (
                    <>
                        {runtimeCodeMismatch && (
                            <div className="flex items-start gap-2.5 rounded-xl border border-amber-500/30 bg-amber-500/10 px-4 py-3 text-xs text-amber-800 dark:text-amber-200">
                                <AlertTriangle className="mt-0.5 size-4 shrink-0" />
                                <p>{runtimeCodeMismatch}</p>
                            </div>
                        )}

                        {isJs && !jsRunnerConfigured && (
                            <div className="flex items-start gap-2.5 rounded-xl border border-amber-500/30 bg-amber-500/10 px-4 py-3 text-xs text-amber-800 dark:text-amber-200">
                                <AlertTriangle className="mt-0.5 size-4 shrink-0" />
                                <div>
                                    <p className="font-semibold">
                                        Runner Node.js non configuré
                                    </p>
                                    <p className="mt-0.5 text-[11px] opacity-90">
                                        Renseignez{' '}
                                        <code className="font-mono">
                                            ZENBASE_REALTIME_INTERNAL_URL
                                        </code>{' '}
                                        et{' '}
                                        <code className="font-mono">
                                            ZENBASE_REALTIME_SECRET
                                        </code>{' '}
                                        dans votre{' '}
                                        <code className="font-mono">.env</code>{' '}
                                        pour exécuter vos Web Functions
                                        JavaScript sur le serveur Node.js.
                                    </p>
                                </div>
                            </div>
                        )}

                        {/* Full-Width Code Editor Workspace */}
                        <div className="flex flex-1 flex-col">
                            <form
                                onSubmit={handleSaveFunction}
                                className="flex h-full flex-1 flex-col overflow-hidden rounded-xl bg-card shadow-xs"
                            >
                                {/* Metadata Strip */}
                                <div className="grid gap-3 bg-muted/25 p-4 sm:grid-cols-12">
                                    <div
                                        className={`space-y-1 ${isEditingExisting ? 'sm:col-span-4' : 'sm:col-span-3'}`}
                                    >
                                        <Label
                                            htmlFor="ide-fn-name"
                                            className="text-[11px] text-muted-foreground uppercase"
                                        >
                                            Slug de la fonction
                                        </Label>
                                        <Input
                                            id="ide-fn-name"
                                            value={fnName}
                                            onChange={(e) =>
                                                setFnName(e.target.value)
                                            }
                                            placeholder="send-welcome-email"
                                            className="h-8 font-mono text-xs"
                                            required
                                        />
                                    </div>
                                    {!isEditingExisting && (
                                        <div className="space-y-1 sm:col-span-3">
                                            <Label className="text-[11px] text-muted-foreground uppercase">
                                                Langage (1 seul fichier)
                                            </Label>
                                            <div
                                                role="radiogroup"
                                                aria-label="Choisir le runtime unique de la fonction"
                                                className="grid h-8 grid-cols-2 rounded-md bg-muted p-0.5 text-xs"
                                            >
                                                <button
                                                    type="button"
                                                    role="radio"
                                                    aria-checked={isJs}
                                                    onClick={() =>
                                                        handleRuntimeChange(
                                                            'js',
                                                        )
                                                    }
                                                    className={`rounded-sm font-mono text-[11px] font-medium transition ${
                                                        isJs
                                                            ? 'bg-background text-amber-700 shadow-2xs ring-1 ring-amber-500/30 dark:text-amber-300'
                                                            : 'text-muted-foreground hover:text-foreground'
                                                    }`}
                                                >
                                                    JS (.js)
                                                </button>
                                                <button
                                                    type="button"
                                                    role="radio"
                                                    aria-checked={!isJs}
                                                    onClick={() =>
                                                        handleRuntimeChange(
                                                            'php',
                                                        )
                                                    }
                                                    className={`rounded-sm font-mono text-[11px] font-medium transition ${
                                                        !isJs
                                                            ? 'bg-background text-indigo-700 shadow-2xs ring-1 ring-indigo-500/30 dark:text-indigo-300'
                                                            : 'text-muted-foreground hover:text-foreground'
                                                    }`}
                                                >
                                                    PHP (.php)
                                                </button>
                                            </div>
                                        </div>
                                    )}
                                    <div
                                        className={`space-y-1 ${isEditingExisting ? 'sm:col-span-6' : 'sm:col-span-4'}`}
                                    >
                                        <Label
                                            htmlFor="ide-fn-desc"
                                            className="text-[11px] text-muted-foreground uppercase"
                                        >
                                            Description
                                        </Label>
                                        <Input
                                            id="ide-fn-desc"
                                            value={fnDescription}
                                            onChange={(e) =>
                                                setFnDescription(e.target.value)
                                            }
                                            placeholder="Décrivez le rôle de cette Edge Function..."
                                            className="h-8 text-xs"
                                        />
                                    </div>
                                    <div className="flex items-end sm:col-span-2">
                                        <label className="flex h-8 w-full cursor-pointer items-center justify-center gap-1.5 rounded-md bg-background px-2 text-xs shadow-2xs">
                                            <input
                                                type="checkbox"
                                                checked={fnActive}
                                                onChange={(e) =>
                                                    setFnActive(
                                                        e.target.checked,
                                                    )
                                                }
                                                className="size-3.5 rounded"
                                            />
                                            <span>Active</span>
                                        </label>
                                    </div>
                                </div>

                                {/* Snippets Bar */}
                                <div className="flex flex-wrap items-center justify-between gap-2 bg-muted/15 px-4 py-2">
                                    <div className="flex flex-wrap items-center gap-1.5">
                                        <span className="mr-1 flex items-center gap-1 text-[11px] font-semibold text-muted-foreground">
                                            <Sparkles className="size-3 text-emerald-600" />
                                            Snippets :
                                        </span>
                                        {quickSnippets.map((snip) => (
                                            <button
                                                key={snip.label}
                                                type="button"
                                                onClick={() =>
                                                    setFnCode((prev) => {
                                                        const anchor = isJs
                                                            ? 'return {'
                                                            : 'return [';

                                                        return prev.includes(
                                                            anchor,
                                                        )
                                                            ? prev.replace(
                                                                  anchor,
                                                                  `${snip.code}\n    ${anchor}`,
                                                              )
                                                            : `${prev}\n${snip.code}`;
                                                    })
                                                }
                                                className="rounded-md bg-muted/60 px-2 py-0.5 font-mono text-[10px] transition hover:bg-muted hover:text-foreground"
                                            >
                                                + {snip.label}
                                            </button>
                                        ))}
                                    </div>
                                    <span className="font-mono text-[10px] text-muted-foreground">
                                        {fnName || 'index'}.{fileExtension}
                                    </span>
                                </div>

                                {/* Edge-to-Edge Monaco Editor */}
                                <div className="min-h-[480px] flex-1">
                                    <MonacoCodeEditor
                                        value={fnCode}
                                        onChange={setFnCode}
                                        language={isJs ? 'javascript' : 'php'}
                                        height="100%"
                                        edgeToEdge
                                        envKeys={allEnvKeys}
                                    />
                                </div>

                                {/* Editor Footer Action Bar */}
                                <div className="flex flex-wrap items-center justify-between gap-2 bg-muted/25 px-4 py-3">
                                    <div className="flex flex-wrap items-center gap-x-3 gap-y-1 text-[11px] text-muted-foreground">
                                        <span>
                                            1 fichier ciblé :{' '}
                                            <code className="rounded bg-muted px-1 font-mono font-medium text-foreground">
                                                {fnName || 'index'}.
                                                {fileExtension}
                                            </code>{' '}
                                            (
                                            {isJs
                                                ? 'JavaScript · Node.js'
                                                : 'PHP 8.5'}
                                            )
                                        </span>
                                        <span className="hidden sm:inline">
                                            ·
                                        </span>
                                        <span>
                                            Autocomplétion{' '}
                                            <code className="rounded bg-muted px-1 font-mono">
                                                {isJs
                                                    ? 'context.'
                                                    : '$context->'}
                                            </code>{' '}
                                            &amp;{' '}
                                            <code className="rounded bg-muted px-1 font-mono">
                                                {isJs ? 'event.' : '$event'}
                                            </code>
                                        </span>
                                    </div>

                                    <div className="flex items-center gap-2">
                                        {activeFunction && (
                                            <Button
                                                type="button"
                                                size="sm"
                                                variant="destructive"
                                                onClick={() =>
                                                    setConfirmDeleteOpen(true)
                                                }
                                            >
                                                <Trash2 className="mr-1.5 size-3.5" />
                                                Supprimer
                                            </Button>
                                        )}
                                        <Button type="submit" size="sm">
                                            <Save className="mr-1.5 size-3.5" />
                                            {isEditingExisting
                                                ? `Déployer ${fnName || activeFunction?.name}.${fileExtension}`
                                                : `Créer et déployer .${fileExtension}`}
                                        </Button>
                                    </div>
                                </div>
                            </form>
                        </div>
                    </>
                )}
            </div>

            {/* Panneau latéral flottant : Inspecteur (Tester / Logs / Secrets) */}
            <FloatingSidePanel
                open={inspectorOpen}
                onOpenChange={setInspectorOpen}
                storageKey="function-editor-inspector"
                defaultWidth={540}
                showBackdrop={false}
                icon={<Play className="size-4" />}
                title="Inspecteur Edge Function"
                description={
                    activeFunction
                        ? `Exécutez et inspectez ${activeFunction.name}.${deployedExtension} en direct.`
                        : 'Déployez la fonction pour lancer des invocations de test.'
                }
                headerExtra={
                    <div className="grid grid-cols-3 rounded-lg bg-muted/50 p-1 text-xs">
                        <button
                            type="button"
                            onClick={() => setRightTab('test')}
                            className={`rounded-md py-1.5 font-medium transition ${
                                rightTab === 'test'
                                    ? 'bg-background text-foreground shadow-xs'
                                    : 'text-muted-foreground hover:text-foreground'
                            }`}
                        >
                            Tester
                        </button>
                        <button
                            type="button"
                            onClick={() => setRightTab('logs')}
                            className={`rounded-md py-1.5 font-medium transition ${
                                rightTab === 'logs'
                                    ? 'bg-background text-foreground shadow-xs'
                                    : 'text-muted-foreground hover:text-foreground'
                            }`}
                        >
                            Logs ({logsCount})
                        </button>
                        <button
                            type="button"
                            onClick={() => setRightTab('secrets')}
                            className={`rounded-md py-1.5 font-medium transition ${
                                rightTab === 'secrets'
                                    ? 'bg-background text-foreground shadow-xs'
                                    : 'text-muted-foreground hover:text-foreground'
                            }`}
                        >
                            Secrets ({allEnvKeys.length})
                        </button>
                    </div>
                }
            >
                {rightTab === 'test' && (
                    <div className="space-y-3">
                        <div>
                            <h3 className="text-xs font-semibold">
                                Payload JSON d&apos;invocation
                            </h3>
                            <p className="text-[11px] text-muted-foreground">
                                Envoyé dans{' '}
                                <code className="font-mono">
                                    {isJs
                                        ? 'event.payload'
                                        : "$event['payload']"}
                                </code>
                                .
                            </p>
                        </div>
                        <MonacoCodeEditor
                            value={testPayload}
                            onChange={setTestPayload}
                            language="json"
                            height={180}
                        />
                        <Button
                            type="button"
                            size="sm"
                            className="w-full"
                            disabled={!activeFunction}
                            onClick={handleInvokeCurrentFunction}
                        >
                            <Play className="mr-1.5 size-3.5" />
                            {activeFunction
                                ? `Invoquer ${activeFunction.name}`
                                : "Déployez d'abord la fonction"}
                        </Button>

                        {flash?.functionResult &&
                            activeFunction &&
                            flash.functionResult.function_id ===
                                activeFunction.id && (
                                <div className="space-y-2 pt-3">
                                    <div className="flex items-center justify-between text-xs">
                                        <Badge
                                            variant={
                                                flash.functionResult.error
                                                    ? 'destructive'
                                                    : 'secondary'
                                            }
                                        >
                                            HTTP {flash.functionResult.status}
                                        </Badge>
                                        <span className="font-mono text-xs text-muted-foreground">
                                            {flash.functionResult.duration_ms}{' '}
                                            ms
                                        </span>
                                    </div>
                                    <PrismCodeBlock
                                        code={JSON.stringify(
                                            flash.functionResult.error
                                                ? {
                                                      error: flash
                                                          .functionResult.error,
                                                  }
                                                : flash.functionResult.data,
                                            null,
                                            2,
                                        )}
                                        language="json"
                                        title="Réponse JSON"
                                        maxHeight="340px"
                                    />
                                </div>
                            )}
                    </div>
                )}

                {rightTab === 'logs' && (
                    <div className="space-y-2">
                        {!activeFunction ||
                        !activeFunction.logs ||
                        activeFunction.logs.length === 0 ? (
                            <div className="py-10 text-center text-xs text-muted-foreground">
                                Aucun journal d&apos;exécution enregistré.
                            </div>
                        ) : (
                            <div className="space-y-2 text-xs">
                                {activeFunction.logs.map((log, idx) => (
                                    <div
                                        key={idx}
                                        className="rounded-lg bg-muted/35 p-2.5"
                                    >
                                        <div className="flex items-center justify-between gap-2">
                                            <Badge
                                                variant={
                                                    log.error
                                                        ? 'destructive'
                                                        : 'secondary'
                                                }
                                                className="h-5 font-mono text-[10px]"
                                            >
                                                HTTP {log.status}
                                            </Badge>
                                            <span className="font-mono text-[10px] text-muted-foreground">
                                                {log.duration_ms} ms
                                            </span>
                                        </div>
                                        {log.timestamp && (
                                            <div className="mt-1 font-mono text-[10px] text-muted-foreground">
                                                {formatDateTime(log.timestamp)}
                                            </div>
                                        )}
                                        <div className="mt-1.5 rounded bg-muted/50 p-1.5 font-mono text-[11px] break-all text-muted-foreground">
                                            {log.error || log.output || 'OK'}
                                        </div>
                                    </div>
                                ))}
                            </div>
                        )}
                    </div>
                )}

                {rightTab === 'secrets' && (
                    <div className="space-y-3">
                        <div className="flex items-center justify-between">
                            <p className="text-xs text-muted-foreground">
                                Disponibles via{' '}
                                <code className="font-mono">
                                    {isJs ? 'context.env' : '$context->env'}
                                </code>
                            </p>
                            <Link
                                href={envPageHref}
                                className="text-xs font-medium text-emerald-600 hover:underline dark:text-emerald-400"
                            >
                                Gérer →
                            </Link>
                        </div>

                        {allEnvKeys.length === 0 ? (
                            <div className="rounded-lg bg-muted/35 py-10 text-center text-xs text-muted-foreground">
                                Aucune variable d&apos;environnement configurée.
                            </div>
                        ) : (
                            <div className="space-y-1.5">
                                {allEnvKeys.map((key) => (
                                    <div
                                        key={key}
                                        className="flex items-center justify-between rounded-md bg-muted/35 px-2.5 py-2 font-mono text-[11px]"
                                    >
                                        <span className="truncate font-medium">
                                            {key}
                                        </span>
                                        <span className="text-[10px] text-muted-foreground">
                                            ••••••••
                                        </span>
                                    </div>
                                ))}
                            </div>
                        )}
                    </div>
                )}
            </FloatingSidePanel>

            <ConfirmActionDialog
                open={confirmDeleteOpen}
                onOpenChange={setConfirmDeleteOpen}
                variant="destructive"
                title={`Supprimer la fonction « ${activeFunction?.name ?? ''} » ?`}
                description="Cette Web Function serverless sera définitivement supprimée."
                confirmLabel="Supprimer définitivement"
                onConfirm={() => {
                    if (!activeFunction) {
                        return;
                    }
                    router.delete(
                        `/dashboard/apps/${app.id}/functions/${activeFunction.id}`,
                    );
                }}
            />
        </>
    );
}

ClientAppFunctionEditor.layout = {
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
            title: 'Éditeur (IDE)',
            href: '#',
        },
    ],
};
