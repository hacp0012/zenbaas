import { Head, Link, router, useForm } from '@inertiajs/react';
import {
    AlertTriangle,
    ArrowRight,
    Bot,
    CheckCircle2,
    ExternalLink,
    KeyRound,
    Lock,
    ShieldAlert,
    ShieldCheck,
    XCircle,
} from 'lucide-react';
import { useEffect, useRef } from 'react';
import { decideAuthorize } from '@/actions/App/Http/Controllers/Mcp/McpOAuthController';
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
import { dashboard } from '@/routes';

type ConsentClient = {
    id: string;
    name: string;
    client_uri: string | null;
    logo_uri: string | null;
    redirect_uri: string;
};

type ConsentOAuthParams = {
    client_id: string;
    redirect_uri: string;
    response_type: string;
    code_challenge: string;
    code_challenge_method: string;
    scope: string;
    state: string | null;
    resource: string | null;
};

type ConsentAppOption = {
    id: string;
    name: string;
    description: string | null;
    mcp_enabled: boolean;
    mcp_read_only: boolean;
    allow_functions: boolean;
    allow_auth_management: boolean;
    allow_storage_write: boolean;
    allow_realtime_push: boolean;
};

type ConsentHandoff = {
    status: 'approved' | 'denied';
    callback_url: string;
    client_name: string;
    app_name: string | null;
    dashboard_url: string;
};

type McpOAuthAuthorizeProps = {
    errorTitle: string | null;
    errorMessage: string | null;
    handoff?: ConsentHandoff | null;
    client: ConsentClient | null;
    oauthParams: ConsentOAuthParams | null;
    apps: ConsentAppOption[];
    lockedAppId: string | null;
    userEmail: string | null;
    userName: string | null;
};

export default function McpOAuthAuthorize({
    errorTitle,
    errorMessage,
    handoff = null,
    client,
    oauthParams,
    apps,
    lockedAppId,
    userEmail,
    userName,
}: McpOAuthAuthorizeProps) {
    const initialAppId =
        lockedAppId ??
        apps.find((item) => item.mcp_enabled)?.id ??
        apps[0]?.id ??
        '';

    const triggeredCallbackRef = useRef<string | null>(null);
    const redirectedDashboardRef = useRef(false);

    useEffect(() => {
        if (!handoff) {
            return;
        }

        if (triggeredCallbackRef.current !== handoff.callback_url) {
            triggeredCallbackRef.current = handoff.callback_url;
            window.location.assign(handoff.callback_url);
        }

        let redirectTimer: ReturnType<typeof setTimeout> | null = null;

        const scheduleDashboardRedirect = () => {
            if (redirectedDashboardRef.current || redirectTimer !== null) {
                return;
            }

            redirectTimer = setTimeout(() => {
                redirectedDashboardRef.current = true;
                router.visit(handoff.dashboard_url, { replace: true });
            }, 600);
        };

        const handleVisibilityChange = () => {
            if (document.visibilityState === 'hidden') {
                scheduleDashboardRedirect();
            }
        };

        window.addEventListener('blur', scheduleDashboardRedirect);
        document.addEventListener('visibilitychange', handleVisibilityChange);

        return () => {
            window.removeEventListener('blur', scheduleDashboardRedirect);
            document.removeEventListener(
                'visibilitychange',
                handleVisibilityChange,
            );
            if (redirectTimer !== null) {
                clearTimeout(redirectTimer);
            }
        };
    }, [handoff]);

    const form = useForm({
        decision: 'approve' as 'approve' | 'deny',
        client_id: oauthParams?.client_id ?? '',
        redirect_uri: oauthParams?.redirect_uri ?? '',
        code_challenge: oauthParams?.code_challenge ?? '',
        code_challenge_method: oauthParams?.code_challenge_method ?? 'S256',
        scope: oauthParams?.scope ?? 'mcp:use',
        state: oauthParams?.state ?? '',
        resource: oauthParams?.resource ?? '',
        app_id: initialAppId,
        enable_mcp: true,
    });

    const selectedApp =
        apps.find((item) => item.id === form.data.app_id) ?? null;

    function handleDecision(decision: 'approve' | 'deny') {
        form.transform((data) => ({
            ...data,
            decision,
        }));
        form.submit(decideAuthorize());
    }

    const canApprove =
        selectedApp !== null &&
        (selectedApp.mcp_enabled || form.data.enable_mcp) &&
        !form.processing;

    return (
        <>
            <Head title="Autorisation MCP OAuth 2.1 — Zenbase BaaS" />

            {handoff ? (
                <Card className="w-full max-w-lg rounded-3xl bg-background shadow-none md:rounded-[1.75rem]">
                    <CardHeader className="space-y-3 text-center">
                        <div
                            className={`mx-auto flex size-14 items-center justify-center rounded-2xl ${
                                handoff.status === 'approved'
                                    ? 'bg-emerald-500/15 text-emerald-600 dark:text-emerald-400'
                                    : 'bg-muted text-muted-foreground'
                            }`}
                        >
                            {handoff.status === 'approved' ? (
                                <CheckCircle2 className="size-7" />
                            ) : (
                                <XCircle className="size-7" />
                            )}
                        </div>
                        <div className="flex justify-center">
                            <Badge
                                variant={
                                    handoff.status === 'approved'
                                        ? 'default'
                                        : 'secondary'
                                }
                                className={
                                    handoff.status === 'approved'
                                        ? 'bg-emerald-500/15 text-emerald-700 hover:bg-emerald-500/15 dark:text-emerald-300'
                                        : ''
                                }
                            >
                                {handoff.status === 'approved'
                                    ? 'Autorisation accordée'
                                    : 'Autorisation refusée'}
                            </Badge>
                        </div>
                        <CardTitle className="text-xl font-bold">
                            {handoff.status === 'approved'
                                ? `Connexion de ${handoff.client_name} confirmée`
                                : `Accès refusé pour ${handoff.client_name}`}
                        </CardTitle>
                        <CardDescription className="text-sm leading-relaxed">
                            {handoff.status === 'approved' ? (
                                <>
                                    L&apos;accès MCP à{' '}
                                    <span className="font-semibold text-foreground">
                                        {handoff.app_name}
                                    </span>{' '}
                                    a été autorisé. Votre éditeur est en cours
                                    d&apos;ouverture et cet onglet vous
                                    redirigera automatiquement vers le Dashboard
                                    MCP.
                                </>
                            ) : (
                                <>
                                    Aucun accès n&apos;a été accordé. Retour
                                    vers {handoff.client_name} en cours.
                                </>
                            )}
                        </CardDescription>
                    </CardHeader>
                    <CardContent className="flex flex-col gap-2.5 sm:flex-row sm:justify-center">
                        <Button asChild>
                            <a href={handoff.callback_url}>
                                <ExternalLink className="mr-1.5 size-4" />
                                Ouvrir {handoff.client_name}
                            </a>
                        </Button>
                        <Button asChild variant="outline">
                            <Link href={handoff.dashboard_url}>
                                {handoff.app_name
                                    ? 'Ouvrir le Dashboard MCP'
                                    : 'Retour au Dashboard'}
                                <ArrowRight className="ml-1.5 size-4" />
                            </Link>
                        </Button>
                    </CardContent>
                </Card>
            ) : errorTitle || !client || !oauthParams ? (
                <Card className="w-full max-w-lg rounded-3xl border-red-500/35 bg-background shadow-none md:rounded-[1.75rem]">
                    <CardHeader className="space-y-3 text-center">
                        <div className="mx-auto flex size-14 items-center justify-center rounded-2xl bg-red-500/15 text-red-600 dark:text-red-400">
                            <ShieldAlert className="size-7" />
                        </div>
                        <CardTitle className="text-xl font-bold">
                            {errorTitle ?? 'Demande OAuth invalide'}
                        </CardTitle>
                        <CardDescription className="text-sm leading-relaxed">
                            {errorMessage ??
                                'Les paramètres OAuth 2.1 fournis par le client MCP sont incomplets ou invalides.'}
                        </CardDescription>
                    </CardHeader>
                    <CardContent className="flex justify-center">
                        <Button asChild variant="outline">
                            <Link href={dashboard()}>
                                Retour au Dashboard Zenbase
                            </Link>
                        </Button>
                    </CardContent>
                </Card>
            ) : (
                <Card className="w-full max-w-xl rounded-3xl bg-background shadow-none md:rounded-[1.75rem]">
                    <CardHeader className="space-y-3 text-center">
                        <div className="mx-auto flex size-14 items-center justify-center rounded-2xl bg-emerald-500/15 text-emerald-600 dark:text-emerald-400">
                            <Bot className="size-7" />
                        </div>
                        <div className="flex justify-center">
                            <Badge
                                variant="secondary"
                                className="gap-1.5 bg-emerald-500/15 text-emerald-700 hover:bg-emerald-500/15 dark:text-emerald-300"
                            >
                                <KeyRound className="size-3" />
                                OAuth 2.1 · PKCE S256
                            </Badge>
                        </div>
                        <CardTitle className="text-xl font-bold">
                            Autoriser {client.name} à accéder à Zenbase MCP
                        </CardTitle>
                        <CardDescription className="text-sm leading-relaxed">
                            Connecté en tant que{' '}
                            <span className="font-semibold text-foreground">
                                {userName}
                            </span>{' '}
                            (
                            <span className="font-mono text-xs">
                                {userEmail}
                            </span>
                            ). Votre clé secrète{' '}
                            <code className="font-mono text-xs">
                                zb_sec_...
                            </code>{' '}
                            n&apos;est jamais partagée avec le client.
                        </CardDescription>
                    </CardHeader>

                    <CardContent className="space-y-5">
                        {/* Détails du client OAuth */}
                        <div className="space-y-2 rounded-xl border bg-muted/35 p-3.5 text-xs">
                            <div className="flex items-center justify-between gap-2">
                                <span className="text-muted-foreground">
                                    Client MCP
                                </span>
                                <span className="flex items-center gap-1.5 font-semibold text-foreground">
                                    {client.name}
                                    {client.client_uri && (
                                        <a
                                            href={client.client_uri}
                                            target="_blank"
                                            rel="noreferrer"
                                            className="text-emerald-600 hover:underline dark:text-emerald-400"
                                        >
                                            <ExternalLink className="size-3" />
                                        </a>
                                    )}
                                </span>
                            </div>
                            <div className="flex items-center justify-between gap-2">
                                <span className="text-muted-foreground">
                                    Redirection
                                </span>
                                <code className="max-w-[260px] truncate font-mono text-[11px] text-foreground">
                                    {client.redirect_uri}
                                </code>
                            </div>
                            <div className="flex items-center justify-between gap-2">
                                <span className="text-muted-foreground">
                                    Scope demandé
                                </span>
                                <Badge
                                    variant="outline"
                                    className="font-mono text-[10px]"
                                >
                                    {oauthParams.scope}
                                </Badge>
                            </div>
                        </div>

                        {/* Sélection / Confirmation de l'application Zenbase */}
                        <div className="space-y-2.5">
                            <div className="flex items-center justify-between">
                                <Label className="text-xs font-semibold tracking-wide text-muted-foreground uppercase">
                                    {lockedAppId
                                        ? 'Application cible (verrouillée par l’URL MCP)'
                                        : 'Choisissez l’application Zenbase à connecter'}
                                </Label>
                                {apps.length > 0 && !lockedAppId && (
                                    <span className="text-[11px] text-muted-foreground">
                                        {apps.length} application(s)
                                    </span>
                                )}
                            </div>

                            {apps.length === 0 ? (
                                <div className="space-y-3 rounded-xl border border-dashed p-4 text-center text-xs text-muted-foreground">
                                    <p>
                                        Vous n&apos;avez pas encore
                                        d&apos;application Zenbase dans votre
                                        compte.
                                    </p>
                                    <Button
                                        asChild
                                        size="sm"
                                        variant="secondary"
                                    >
                                        <Link href={dashboard()}>
                                            Créer une application dans le
                                            Dashboard
                                        </Link>
                                    </Button>
                                </div>
                            ) : (
                                <div className="max-h-60 space-y-2 overflow-y-auto pr-0.5">
                                    {(lockedAppId
                                        ? apps.filter(
                                              (item) => item.id === lockedAppId,
                                          )
                                        : apps
                                    ).map((appItem) => {
                                        const isSelected =
                                            form.data.app_id === appItem.id;

                                        return (
                                            <button
                                                key={appItem.id}
                                                type="button"
                                                disabled={lockedAppId !== null}
                                                onClick={() =>
                                                    form.setData(
                                                        'app_id',
                                                        appItem.id,
                                                    )
                                                }
                                                className={`flex w-full items-start justify-between gap-3 rounded-xl border p-3 text-left transition ${
                                                    isSelected
                                                        ? 'border-emerald-500 bg-emerald-500/8 ring-1 ring-emerald-500/30'
                                                        : 'hover:border-foreground/25 hover:bg-muted/40'
                                                } ${lockedAppId !== null ? 'cursor-default' : 'cursor-pointer'}`}
                                            >
                                                <div className="min-w-0 space-y-1">
                                                    <div className="flex flex-wrap items-center gap-2">
                                                        <span className="text-sm font-semibold text-foreground">
                                                            {appItem.name}
                                                        </span>
                                                        <Badge
                                                            variant={
                                                                appItem.mcp_enabled
                                                                    ? 'default'
                                                                    : 'secondary'
                                                            }
                                                            className={
                                                                appItem.mcp_enabled
                                                                    ? 'bg-emerald-600/15 text-[10px] text-emerald-700 hover:bg-emerald-600/15 dark:text-emerald-300'
                                                                    : 'text-[10px]'
                                                            }
                                                        >
                                                            {appItem.mcp_enabled
                                                                ? appItem.mcp_read_only
                                                                    ? 'MCP · Lecture seule'
                                                                    : 'MCP · Lecture & Écriture'
                                                                : 'MCP désactivé'}
                                                        </Badge>
                                                    </div>
                                                    {appItem.description && (
                                                        <p className="line-clamp-1 text-xs text-muted-foreground">
                                                            {
                                                                appItem.description
                                                            }
                                                        </p>
                                                    )}
                                                    <p className="font-mono text-[10px] text-muted-foreground">
                                                        {appItem.id}
                                                    </p>
                                                </div>

                                                <div className="mt-0.5 shrink-0">
                                                    {isSelected ? (
                                                        <CheckCircle2 className="size-4 text-emerald-600 dark:text-emerald-400" />
                                                    ) : (
                                                        <span className="block size-4 rounded-full border border-muted-foreground/40" />
                                                    )}
                                                </div>
                                            </button>
                                        );
                                    })}
                                </div>
                            )}

                            {form.errors.app_id && (
                                <p className="text-xs font-medium text-destructive">
                                    {form.errors.app_id}
                                </p>
                            )}
                        </div>

                        {/* Activation rapide si MCP est actuellement désactivé sur l'app sélectionnée */}
                        {selectedApp && !selectedApp.mcp_enabled && (
                            <div className="space-y-3 rounded-xl border border-amber-500/35 bg-amber-500/10 p-3.5 text-xs">
                                <div className="flex items-start gap-2 text-amber-800 dark:text-amber-200">
                                    <AlertTriangle className="mt-0.5 size-4 shrink-0" />
                                    <p className="leading-relaxed">
                                        Le serveur MCP est actuellement
                                        désactivé pour{' '}
                                        <strong>{selectedApp.name}</strong>.
                                        Vous pouvez l&apos;activer
                                        automatiquement en mode{' '}
                                        <strong>lecture seule</strong> lors de
                                        cette autorisation.
                                    </p>
                                </div>
                                <div className="flex items-start gap-2.5 pl-6">
                                    <Checkbox
                                        id="enable-mcp-on-approve"
                                        checked={form.data.enable_mcp}
                                        onCheckedChange={(checked) =>
                                            form.setData(
                                                'enable_mcp',
                                                checked === true,
                                            )
                                        }
                                        className="mt-0.5"
                                    />
                                    <Label
                                        htmlFor="enable-mcp-on-approve"
                                        className="cursor-pointer text-xs font-medium text-foreground"
                                    >
                                        Activer le serveur MCP pour{' '}
                                        {selectedApp.name} (lecture seule)
                                    </Label>
                                </div>
                            </div>
                        )}

                        {/* Rappel sécurité */}
                        {selectedApp && (
                            <div className="flex items-start gap-2.5 rounded-xl border border-dashed p-3 text-xs text-muted-foreground">
                                {selectedApp.mcp_read_only ||
                                !selectedApp.mcp_enabled ? (
                                    <Lock className="mt-0.5 size-4 shrink-0 text-emerald-600 dark:text-emerald-400" />
                                ) : (
                                    <ShieldCheck className="mt-0.5 size-4 shrink-0 text-amber-600 dark:text-amber-400" />
                                )}
                                <p className="leading-relaxed">
                                    Ce client héritera exactement des
                                    permissions MCP configurées dans le
                                    Dashboard de{' '}
                                    <span className="font-semibold text-foreground">
                                        {selectedApp.name}
                                    </span>
                                    . Vous pourrez révoquer cette session à tout
                                    moment en un clic sans régénérer votre clé
                                    secrète.
                                </p>
                            </div>
                        )}

                        {/* Boutons de décision */}
                        <div className="flex flex-col-reverse gap-2.5 pt-1 sm:flex-row sm:justify-end">
                            <Button
                                type="button"
                                variant="outline"
                                disabled={form.processing}
                                onClick={() => handleDecision('deny')}
                            >
                                <XCircle className="mr-1.5 size-4" />
                                Refuser
                            </Button>
                            <Button
                                type="button"
                                disabled={!canApprove}
                                onClick={() => handleDecision('approve')}
                            >
                                <ShieldCheck className="mr-1.5 size-4" />
                                Autoriser l&apos;accès MCP
                            </Button>
                        </div>
                    </CardContent>
                </Card>
            )}
        </>
    );
}

McpOAuthAuthorize.layout = {
    centered: true,
    showBrand: true,
    showThemeToggle: true,
};
