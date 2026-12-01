import {
    Activity,
    AlertTriangle,
    Bot,
    Cpu,
    FolderOpen,
    Gauge,
    Info,
    KeyRound,
    ScrollText,
    ShieldAlert,
    Zap,
} from 'lucide-react';
import { Badge } from '@/components/ui/badge';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';

export type GranularLoggingSettings = {
    log_api_requests: boolean;
    log_auth_events: boolean;
    log_storage_events: boolean;
    log_function_executions: boolean;
    log_mcp_requests: boolean;
    log_level_info: boolean;
    log_level_warning: boolean;
    log_level_error: boolean;
    log_system_enabled: boolean;
    log_system_level: 'debug' | 'info' | 'warning' | 'error';
};

const LOGGING_PRESETS: Array<{
    key: string;
    label: string;
    badge: string;
    description: string;
    values: GranularLoggingSettings;
}> = [
    {
        key: 'full',
        label: 'Complet (Debug)',
        badge: 'Tous actifs',
        description:
            'Enregistre tous les modules et niveaux (idéal en développement ou diagnostic).',
        values: {
            log_api_requests: true,
            log_auth_events: true,
            log_storage_events: true,
            log_function_executions: true,
            log_mcp_requests: true,
            log_level_info: true,
            log_level_warning: true,
            log_level_error: true,
            log_system_enabled: true,
            log_system_level: 'debug',
        },
    },
    {
        key: 'production',
        label: 'Production (Optimisé)',
        badge: 'Recommandé VPS',
        description:
            'Désactive les logs Info (2xx) et passe les logs système en Warning (-85 % d’écritures SQL/disque).',
        values: {
            log_api_requests: true,
            log_auth_events: true,
            log_storage_events: true,
            log_function_executions: true,
            log_mcp_requests: true,
            log_level_info: false,
            log_level_warning: true,
            log_level_error: true,
            log_system_enabled: true,
            log_system_level: 'warning',
        },
    },
    {
        key: 'minimal',
        label: 'Minimal (Haute perf.)',
        badge: 'Erreurs seules',
        description:
            'Enregistre uniquement les erreurs critiques (5xx / exceptions) et coupe les requêtes API ordinaires.',
        values: {
            log_api_requests: false,
            log_auth_events: true,
            log_storage_events: false,
            log_function_executions: true,
            log_mcp_requests: false,
            log_level_info: false,
            log_level_warning: false,
            log_level_error: true,
            log_system_enabled: true,
            log_system_level: 'error',
        },
    },
];

const SYSTEM_LEVEL_OPTIONS: Array<{
    value: GranularLoggingSettings['log_system_level'];
    label: string;
    hint: string;
}> = [
    { value: 'debug', label: 'Debug', hint: 'Tout' },
    { value: 'info', label: 'Info', hint: 'Standard' },
    { value: 'warning', label: 'Warning', hint: 'Optimisé' },
    { value: 'error', label: 'Error', hint: 'Minimal' },
];

export function countActiveLogCategories(
    values: GranularLoggingSettings,
): number {
    return [
        values.log_api_requests,
        values.log_auth_events,
        values.log_storage_events,
        values.log_function_executions,
        values.log_mcp_requests,
        values.log_system_enabled,
    ].filter(Boolean).length;
}

export function AdminLoggingControls({
    values,
    onChange,
    onApplyPreset,
    idPrefix = 'cfg-log',
}: {
    values: GranularLoggingSettings;
    onChange: <K extends keyof GranularLoggingSettings>(
        key: K,
        value: GranularLoggingSettings[K],
    ) => void;
    onApplyPreset: (preset: GranularLoggingSettings) => void;
    idPrefix?: string;
}) {
    const activeModulesCount = countActiveLogCategories(values);

    return (
        <div className="space-y-5">
            {/* Quick Performance Presets */}
            <div className="space-y-2">
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <span className="flex items-center gap-1.5 text-xs font-semibold text-foreground">
                        <Gauge className="size-3.5 text-emerald-600 dark:text-emerald-400" />
                        Préréglages de performance
                    </span>
                    <Badge variant="outline" className="font-mono text-[11px]">
                        {activeModulesCount} / 6 sources actives · Système :{' '}
                        {values.log_system_enabled
                            ? values.log_system_level.toUpperCase()
                            : 'OFF'}
                    </Badge>
                </div>

                <div className="grid gap-2.5 sm:grid-cols-3">
                    {LOGGING_PRESETS.map((preset) => {
                        const isMatch =
                            values.log_api_requests ===
                                preset.values.log_api_requests &&
                            values.log_auth_events ===
                                preset.values.log_auth_events &&
                            values.log_storage_events ===
                                preset.values.log_storage_events &&
                            values.log_function_executions ===
                                preset.values.log_function_executions &&
                            values.log_mcp_requests ===
                                preset.values.log_mcp_requests &&
                            values.log_level_info ===
                                preset.values.log_level_info &&
                            values.log_level_warning ===
                                preset.values.log_level_warning &&
                            values.log_level_error ===
                                preset.values.log_level_error &&
                            values.log_system_enabled ===
                                preset.values.log_system_enabled &&
                            values.log_system_level ===
                                preset.values.log_system_level;

                        return (
                            <button
                                key={preset.key}
                                type="button"
                                onClick={() => onApplyPreset(preset.values)}
                                className={`flex flex-col items-start rounded-xl border p-3 text-left transition ${
                                    isMatch
                                        ? 'border-emerald-500/60 bg-emerald-500/5 shadow-xs'
                                        : 'border-border/60 bg-muted/30 hover:bg-muted/50'
                                }`}
                            >
                                <div className="flex w-full items-center justify-between gap-2">
                                    <span className="text-xs font-semibold">
                                        {preset.label}
                                    </span>
                                    <span className="rounded-full bg-background px-2 py-0.5 text-[10px] font-medium text-muted-foreground">
                                        {preset.badge}
                                    </span>
                                </div>
                                <p className="mt-1 text-[11px] leading-relaxed text-muted-foreground">
                                    {preset.description}
                                </p>
                            </button>
                        );
                    })}
                </div>
            </div>

            {/* Group 1: Per-module Activity Logs (app_logs + app_functions.logs) */}
            <div className="space-y-2.5">
                <div>
                    <h3 className="text-xs font-semibold text-foreground">
                        Logs d&apos;activité par module (Base{' '}
                        <code className="font-mono text-[11px]">app_logs</code>)
                    </h3>
                    <p className="text-[11px] text-muted-foreground">
                        Désactiver une source évite immédiatement les écritures
                        SQL et le décodage JSON en fin de requête.
                    </p>
                </div>

                <div className="grid gap-2.5 sm:grid-cols-2 lg:grid-cols-3">
                    <label
                        htmlFor={`${idPrefix}-api`}
                        className="flex cursor-pointer items-start gap-3 rounded-xl bg-muted/40 p-3.5"
                    >
                        <Checkbox
                            id={`${idPrefix}-api`}
                            checked={values.log_api_requests}
                            onCheckedChange={(checked) =>
                                onChange('log_api_requests', checked === true)
                            }
                            className="mt-0.5"
                        />
                        <span className="space-y-0.5">
                            <span className="flex items-center gap-1.5 text-xs font-semibold">
                                <Activity className="size-3.5 text-emerald-600" />
                                Requêtes API
                            </span>
                            <span className="block text-[11px] text-muted-foreground">
                                Appels REST NoSQL, Realtime et Push (
                                <code>/api/v1/*</code>).
                            </span>
                        </span>
                    </label>

                    <label
                        htmlFor={`${idPrefix}-auth`}
                        className="flex cursor-pointer items-start gap-3 rounded-xl bg-muted/40 p-3.5"
                    >
                        <Checkbox
                            id={`${idPrefix}-auth`}
                            checked={values.log_auth_events}
                            onCheckedChange={(checked) =>
                                onChange('log_auth_events', checked === true)
                            }
                            className="mt-0.5"
                        />
                        <span className="space-y-0.5">
                            <span className="flex items-center gap-1.5 text-xs font-semibold">
                                <KeyRound className="size-3.5 text-sky-600" />
                                Authentification
                            </span>
                            <span className="block text-[11px] text-muted-foreground">
                                Inscriptions, connexions, OTP et sessions
                                tenants.
                            </span>
                        </span>
                    </label>

                    <label
                        htmlFor={`${idPrefix}-storage`}
                        className="flex cursor-pointer items-start gap-3 rounded-xl bg-muted/40 p-3.5"
                    >
                        <Checkbox
                            id={`${idPrefix}-storage`}
                            checked={values.log_storage_events}
                            onCheckedChange={(checked) =>
                                onChange('log_storage_events', checked === true)
                            }
                            className="mt-0.5"
                        />
                        <span className="space-y-0.5">
                            <span className="flex items-center gap-1.5 text-xs font-semibold">
                                <FolderOpen className="size-3.5 text-amber-600" />
                                Stockage fichiers
                            </span>
                            <span className="block text-[11px] text-muted-foreground">
                                Uploads, accès et suppressions de fichiers.
                            </span>
                        </span>
                    </label>

                    <label
                        htmlFor={`${idPrefix}-functions`}
                        className="flex cursor-pointer items-start gap-3 rounded-xl bg-muted/40 p-3.5"
                    >
                        <Checkbox
                            id={`${idPrefix}-functions`}
                            checked={values.log_function_executions}
                            onCheckedChange={(checked) =>
                                onChange(
                                    'log_function_executions',
                                    checked === true,
                                )
                            }
                            className="mt-0.5"
                        />
                        <span className="space-y-0.5">
                            <span className="flex items-center gap-1.5 text-xs font-semibold">
                                <Cpu className="size-3.5 text-violet-600" />
                                Web Functions (JS &amp; PHP)
                            </span>
                            <span className="block text-[11px] text-muted-foreground">
                                Invocations et historique JSON des fonctions.
                            </span>
                        </span>
                    </label>

                    <label
                        htmlFor={`${idPrefix}-mcp`}
                        className="flex cursor-pointer items-start gap-3 rounded-xl bg-muted/40 p-3.5"
                    >
                        <Checkbox
                            id={`${idPrefix}-mcp`}
                            checked={values.log_mcp_requests}
                            onCheckedChange={(checked) =>
                                onChange('log_mcp_requests', checked === true)
                            }
                            className="mt-0.5"
                        />
                        <span className="space-y-0.5">
                            <span className="flex items-center gap-1.5 text-xs font-semibold">
                                <Bot className="size-3.5 text-rose-600" />
                                Serveur MCP (IA)
                            </span>
                            <span className="block text-[11px] text-muted-foreground">
                                Appels JSON-RPC d&apos;outils MCP (
                                <code>POST /mcp</code>).
                            </span>
                        </span>
                    </label>
                </div>
            </div>

            {/* Group 2: Severity Levels Filter */}
            <div className="space-y-2.5">
                <div>
                    <h3 className="text-xs font-semibold text-foreground">
                        Filtrage par niveau de gravité (Activité)
                    </h3>
                    <p className="text-[11px] text-muted-foreground">
                        Couper le niveau <strong>Info (2xx)</strong> réduit
                        drastiquement la charge d&apos;écriture tout en
                        conservant le diagnostic des incidents.
                    </p>
                </div>

                <div className="grid gap-2.5 sm:grid-cols-3">
                    <label
                        htmlFor={`${idPrefix}-level-info`}
                        className="flex cursor-pointer items-start gap-3 rounded-xl bg-muted/40 p-3.5"
                    >
                        <Checkbox
                            id={`${idPrefix}-level-info`}
                            checked={values.log_level_info}
                            onCheckedChange={(checked) =>
                                onChange('log_level_info', checked === true)
                            }
                            className="mt-0.5"
                        />
                        <span className="space-y-0.5">
                            <span className="flex items-center gap-1.5 text-xs font-semibold">
                                <Info className="size-3.5 text-sky-600" />
                                Infos / Succès (2xx)
                            </span>
                            <span className="block text-[11px] text-muted-foreground">
                                Volume le plus élevé en production.
                            </span>
                        </span>
                    </label>

                    <label
                        htmlFor={`${idPrefix}-level-warning`}
                        className="flex cursor-pointer items-start gap-3 rounded-xl bg-muted/40 p-3.5"
                    >
                        <Checkbox
                            id={`${idPrefix}-level-warning`}
                            checked={values.log_level_warning}
                            onCheckedChange={(checked) =>
                                onChange('log_level_warning', checked === true)
                            }
                            className="mt-0.5"
                        />
                        <span className="space-y-0.5">
                            <span className="flex items-center gap-1.5 text-xs font-semibold">
                                <AlertTriangle className="size-3.5 text-amber-600" />
                                Avertissements (4xx)
                            </span>
                            <span className="block text-[11px] text-muted-foreground">
                                Accès refusés, règles RLS, CORS et 429.
                            </span>
                        </span>
                    </label>

                    <label
                        htmlFor={`${idPrefix}-level-error`}
                        className="flex cursor-pointer items-start gap-3 rounded-xl bg-muted/40 p-3.5"
                    >
                        <Checkbox
                            id={`${idPrefix}-level-error`}
                            checked={values.log_level_error}
                            onCheckedChange={(checked) =>
                                onChange('log_level_error', checked === true)
                            }
                            className="mt-0.5"
                        />
                        <span className="space-y-0.5">
                            <span className="flex items-center gap-1.5 text-xs font-semibold">
                                <ShieldAlert className="size-3.5 text-red-600" />
                                Erreurs (5xx)
                            </span>
                            <span className="block text-[11px] text-muted-foreground">
                                Erreurs serveur et exceptions applicatives.
                            </span>
                        </span>
                    </label>
                </div>
            </div>

            {/* Group 3: System File Logs (storage/logs/laravel.log) */}
            <div className="rounded-xl border border-border/60 bg-muted/25 p-4">
                <div className="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
                    <label
                        htmlFor={`${idPrefix}-system-enabled`}
                        className="flex cursor-pointer items-start gap-3"
                    >
                        <Checkbox
                            id={`${idPrefix}-system-enabled`}
                            checked={values.log_system_enabled}
                            onCheckedChange={(checked) =>
                                onChange('log_system_enabled', checked === true)
                            }
                            className="mt-0.5"
                        />
                        <span className="space-y-0.5">
                            <span className="flex items-center gap-1.5 text-xs font-semibold">
                                <ScrollText className="size-3.5 text-emerald-600" />
                                Logs système Laravel (
                                <code className="font-mono text-[11px]">
                                    storage/logs/laravel.log
                                </code>
                                )
                            </span>
                            <span className="block text-[11px] text-muted-foreground">
                                Contrôle l&apos;écriture sur disque des logs
                                internes Laravel, Push et Realtime.
                            </span>
                        </span>
                    </label>

                    <div className="flex flex-col gap-1.5 sm:items-end">
                        <Label className="text-[11px] text-muted-foreground">
                            Niveau minimum enregistré
                        </Label>
                        <div className="inline-flex rounded-lg border bg-background p-0.5">
                            {SYSTEM_LEVEL_OPTIONS.map((option) => (
                                <button
                                    key={option.value}
                                    type="button"
                                    disabled={!values.log_system_enabled}
                                    onClick={() =>
                                        onChange(
                                            'log_system_level',
                                            option.value,
                                        )
                                    }
                                    className={`rounded-md px-2.5 py-1 text-xs font-medium transition disabled:cursor-not-allowed disabled:opacity-40 ${
                                        values.log_system_level === option.value
                                            ? 'bg-emerald-600 text-white shadow-xs'
                                            : 'text-muted-foreground hover:text-foreground'
                                    }`}
                                    title={option.hint}
                                >
                                    {option.label}
                                </button>
                            ))}
                        </div>
                    </div>
                </div>

                {!values.log_system_enabled && (
                    <div className="mt-3 flex items-center gap-2 rounded-lg bg-amber-500/10 px-3 py-2 text-[11px] text-amber-800 dark:text-amber-300">
                        <Zap className="size-3.5 shrink-0" />
                        <span>
                            Les écritures disque dans{' '}
                            <code className="font-mono">laravel.log</code> sont
                            désactivées (canal <code>null</code>) pour des
                            performances maximales.
                        </span>
                    </div>
                )}
            </div>
        </div>
    );
}
