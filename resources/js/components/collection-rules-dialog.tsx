import { router } from '@inertiajs/react';
import {
    CheckCircle2,
    Lock,
    Play,
    ShieldAlert,
    ShieldCheck,
    Sparkles,
    XCircle,
} from 'lucide-react';
import { useEffect, useState } from 'react';
import type { FormEvent } from 'react';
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
import type {
    ZenbaseCollectionRules,
    ZenbaseDatabaseSettings,
    ZenbaseRulePreset,
} from '@/types';

type SampleTenantUser = {
    id: string;
    name: string | null;
    email: string;
    auth_method: string;
    is_blocked: boolean;
};

type SimulationResult = {
    allowed: boolean;
    mode: 'allow' | 'deny' | 'filter';
    operation: string;
    expression: string;
    reason: string;
    sql_preview: string | null;
    changed: string[];
};

type RuleOperation = 'list' | 'get' | 'create' | 'update' | 'delete';

const OPERATIONS: { key: RuleOperation; label: string; hint: string }[] = [
    {
        key: 'list',
        label: 'list (query / paginate / count)',
        hint: 'Variables : auth, doc — compilé en SQLite JSON1 WHERE',
    },
    {
        key: 'get',
        label: 'get (lire un document par ID)',
        hint: 'Variables : auth, doc',
    },
    {
        key: 'create',
        label: 'create (insérer un document)',
        hint: 'Variables : auth, input',
    },
    {
        key: 'update',
        label: 'update (modifier un document)',
        hint: 'Variables : auth, doc, input, changed',
    },
    {
        key: 'delete',
        label: 'delete (supprimer un document)',
        hint: 'Variables : auth, doc',
    },
];

function getCsrfToken(): string {
    if (typeof document === 'undefined') {
        return '';
    }
    const meta = document.querySelector<HTMLMetaElement>(
        'meta[name="csrf-token"]',
    );
    if (meta?.content) {
        return meta.content;
    }
    const match = document.cookie.match(/XSRF-TOKEN=([^;]+)/);
    return match ? decodeURIComponent(match[1]) : '';
}

export function CollectionRulesDialog({
    open,
    onOpenChange,
    appId,
    collectionName,
    activeRules,
    databaseSettings,
    rulePresets,
    sampleTenantUsers,
    serverError,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    appId: string;
    collectionName: string;
    activeRules: ZenbaseCollectionRules | null;
    databaseSettings: ZenbaseDatabaseSettings;
    rulePresets: ZenbaseRulePreset[];
    sampleTenantUsers: SampleTenantUser[];
    serverError?: string;
}) {
    const [tab, setTab] = useState<'editor' | 'simulator'>('editor');
    const [selectedPreset, setSelectedPreset] = useState<string>('custom');
    const [rulesDraft, setRulesDraft] = useState<Record<RuleOperation, string>>(
        {
            list: 'true',
            get: 'true',
            create: 'true',
            update: 'true',
            delete: 'true',
        },
    );
    const [saving, setSaving] = useState(false);

    // Simulator state
    const [simOperation, setSimOperation] = useState<RuleOperation>('list');
    const [simUserId, setSimUserId] = useState<string>('');
    const [simDocJson, setSimDocJson] = useState<string>(
        '{\n  "id": "doc-1",\n  "user_id": "",\n  "status": "draft",\n  "published": false\n}',
    );
    const [simInputJson, setSimInputJson] = useState<string>(
        '{\n  "user_id": "",\n  "status": "published"\n}',
    );
    const [simLoading, setSimLoading] = useState(false);
    const [simError, setSimError] = useState<string | null>(null);
    const [simResult, setSimResult] = useState<SimulationResult | null>(null);

    useEffect(() => {
        if (!open) {
            return;
        }
        setTab('editor');
        setSimResult(null);
        setSimError(null);

        if (activeRules) {
            setSelectedPreset(activeRules.preset || 'custom');
            setRulesDraft({
                list: activeRules.list,
                get: activeRules.get,
                create: activeRules.create,
                update: activeRules.update,
                delete: activeRules.delete,
            });
        } else {
            const fallback =
                databaseSettings.default_rules_policy === 'deny'
                    ? 'false'
                    : 'true';
            setSelectedPreset('custom');
            setRulesDraft({
                list: fallback,
                get: fallback,
                create: fallback,
                update: fallback,
                delete: fallback,
            });
        }

        const firstUser = sampleTenantUsers[0];
        if (firstUser) {
            setSimUserId(firstUser.id);
            setSimDocJson(
                JSON.stringify(
                    {
                        id: 'doc-sample-1',
                        user_id: firstUser.id,
                        status: 'draft',
                        published: false,
                    },
                    null,
                    2,
                ),
            );
            setSimInputJson(
                JSON.stringify(
                    {
                        user_id: firstUser.id,
                        status: 'published',
                    },
                    null,
                    2,
                ),
            );
        } else {
            setSimUserId('');
        }
    }, [open, activeRules, databaseSettings, sampleTenantUsers]);

    function applyPreset(preset: ZenbaseRulePreset) {
        setSelectedPreset(preset.key);
        setRulesDraft({ ...preset.rules });
    }

    function handleExpressionChange(op: RuleOperation, value: string) {
        setSelectedPreset('custom');
        setRulesDraft((prev) => ({ ...prev, [op]: value }));
    }

    function handleSaveRules(e: FormEvent) {
        e.preventDefault();
        setSaving(true);
        router.put(
            `/dashboard/apps/${appId}/collections/${encodeURIComponent(collectionName)}/rules`,
            {
                rules: JSON.stringify({
                    preset: selectedPreset,
                    ...rulesDraft,
                }),
            },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setSaving(false);
                    onOpenChange(false);
                },
                onError: () => setSaving(false),
                onFinish: () => setSaving(false),
            },
        );
    }

    function handleClearRules() {
        setSaving(true);
        router.put(
            `/dashboard/apps/${appId}/collections/${encodeURIComponent(collectionName)}/rules`,
            { rules: null },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setSaving(false);
                    onOpenChange(false);
                },
                onFinish: () => setSaving(false),
            },
        );
    }

    async function handleRunSimulation() {
        setSimLoading(true);
        setSimError(null);
        setSimResult(null);

        try {
            const response = await fetch(
                `/dashboard/apps/${appId}/collections/${encodeURIComponent(collectionName)}/rules/simulate`,
                {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        Accept: 'application/json',
                        'X-CSRF-TOKEN': getCsrfToken(),
                        'X-XSRF-TOKEN': getCsrfToken(),
                    },
                    body: JSON.stringify({
                        operation: simOperation,
                        expression: rulesDraft[simOperation],
                        tenant_user_id: simUserId || null,
                        doc: simOperation !== 'create' ? simDocJson : null,
                        input:
                            simOperation === 'create' ||
                            simOperation === 'update'
                                ? simInputJson
                                : null,
                    }),
                },
            );

            const json = (await response.json()) as {
                data?: SimulationResult | null;
                error?: string | null;
                message?: string;
            };

            if (!response.ok || json.error || !json.data) {
                setSimError(
                    json.error ??
                        json.message ??
                        'Erreur lors de la simulation.',
                );
            } else {
                setSimResult(json.data);
            }
        } catch {
            setSimError(
                'Impossible de contacter le serveur pour simuler la règle.',
            );
        } finally {
            setSimLoading(false);
        }
    }

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="flex max-h-[88vh] w-[95vw] flex-col gap-0 overflow-hidden p-0 sm:max-w-4xl">
                <div className="shrink-0 space-y-3 border-b bg-background px-6 py-4">
                    <DialogHeader>
                        <DialogTitle className="flex items-center gap-2 text-base">
                            <ShieldCheck className="size-4 text-emerald-600" />
                            Règles de sécurité —{' '}
                            <span className="font-mono text-emerald-600 dark:text-emerald-400">
                                {collectionName}
                            </span>
                        </DialogTitle>
                        <DialogDescription>
                            Contrôlez finement l&apos;accès par la clé publique
                            (
                            <code className="font-mono text-[11px]">
                                zb_pub_...
                            </code>
                            ). La clé secrète{' '}
                            <code className="font-mono text-[11px]">
                                zb_sec_...
                            </code>
                            , les Web Functions et le Dashboard contournent
                            toujours ces règles.
                        </DialogDescription>
                    </DialogHeader>

                    <div className="flex items-center gap-1 rounded-lg bg-muted/50 p-1">
                        <button
                            type="button"
                            onClick={() => setTab('editor')}
                            className={`flex-1 rounded-md px-3 py-1.5 text-xs font-semibold transition ${
                                tab === 'editor'
                                    ? 'bg-background text-foreground shadow-xs'
                                    : 'text-muted-foreground hover:text-foreground'
                            }`}
                        >
                            Éditeur &amp; Presets
                        </button>
                        <button
                            type="button"
                            onClick={() => setTab('simulator')}
                            className={`flex-1 rounded-md px-3 py-1.5 text-xs font-semibold transition ${
                                tab === 'simulator'
                                    ? 'bg-background text-foreground shadow-xs'
                                    : 'text-muted-foreground hover:text-foreground'
                            }`}
                        >
                            Simulateur (Playground)
                        </button>
                    </div>
                </div>

                {tab === 'editor' ? (
                    <form
                        onSubmit={handleSaveRules}
                        className="flex min-h-0 flex-1 flex-col"
                    >
                        <div className="min-h-0 flex-1 space-y-4 overflow-y-auto px-6 py-4">
                            {serverError && (
                                <div className="rounded-lg border border-red-500/40 bg-red-500/10 px-3 py-2 text-xs text-red-700 dark:text-red-300">
                                    {serverError}
                                </div>
                            )}

                            <div className="space-y-2">
                                <Label className="flex items-center gap-1.5 text-xs font-semibold">
                                    <Sparkles className="size-3.5 text-emerald-600" />
                                    Presets en 1 clic
                                </Label>
                                <div className="grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
                                    {rulePresets.map((preset) => {
                                        const isSelected =
                                            selectedPreset === preset.key;
                                        return (
                                            <button
                                                key={preset.key}
                                                type="button"
                                                onClick={() =>
                                                    applyPreset(preset)
                                                }
                                                className={`flex flex-col items-start rounded-lg border p-2.5 text-left transition ${
                                                    isSelected
                                                        ? 'border-emerald-500 bg-emerald-500/10'
                                                        : 'border-border hover:bg-muted/40'
                                                }`}
                                            >
                                                <span className="text-xs font-semibold">
                                                    {preset.label}
                                                </span>
                                                <span className="mt-0.5 line-clamp-2 text-[10px] leading-snug text-muted-foreground">
                                                    {preset.description}
                                                </span>
                                            </button>
                                        );
                                    })}
                                </div>
                            </div>

                            <div className="space-y-3 rounded-xl border p-4">
                                <div className="flex flex-wrap items-center justify-between gap-2">
                                    <span className="text-xs font-semibold">
                                        Expressions par opération
                                    </span>
                                    <span className="font-mono text-[10px] text-muted-foreground">
                                        Opérateurs : == != &gt; &gt;= &lt; &lt;=
                                        &amp;&amp; || ! in contains
                                    </span>
                                </div>

                                {OPERATIONS.map((op) => (
                                    <div key={op.key} className="space-y-1">
                                        <div className="flex items-center justify-between gap-2">
                                            <Label
                                                htmlFor={`rule-${op.key}`}
                                                className="font-mono text-xs font-semibold"
                                            >
                                                {op.label}
                                            </Label>
                                            <span className="text-[10px] text-muted-foreground">
                                                {op.hint}
                                            </span>
                                        </div>
                                        <Input
                                            id={`rule-${op.key}`}
                                            value={rulesDraft[op.key]}
                                            onChange={(e) =>
                                                handleExpressionChange(
                                                    op.key,
                                                    e.target.value,
                                                )
                                            }
                                            placeholder="ex: auth != null && doc.user_id == auth.id"
                                            className="font-mono text-xs"
                                        />
                                    </div>
                                ))}
                            </div>

                            <div className="rounded-lg bg-muted/40 px-3 py-2 text-[11px] text-muted-foreground">
                                <strong>Astuce champs immuables :</strong> dans{' '}
                                <code className="font-mono">update</code>,
                                utilisez{' '}
                                <code className="font-mono">
                                    !(&apos;role&apos; in changed) &amp;&amp;
                                    !(&apos;is_paid&apos; in changed)
                                </code>{' '}
                                pour empêcher le client de modifier des champs
                                sensibles.
                            </div>
                        </div>

                        <DialogFooter className="shrink-0 flex-wrap items-center justify-between gap-2 border-t bg-background px-6 py-3.5 sm:justify-between">
                            {activeRules ? (
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="sm"
                                    disabled={saving}
                                    onClick={handleClearRules}
                                    className="text-red-600 hover:bg-red-500/10 hover:text-red-700"
                                >
                                    Supprimer les règles
                                </Button>
                            ) : (
                                <div />
                            )}
                            <div className="flex gap-2">
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    onClick={() => onOpenChange(false)}
                                >
                                    Annuler
                                </Button>
                                <Button
                                    type="submit"
                                    size="sm"
                                    disabled={saving}
                                >
                                    <Lock className="mr-1.5 size-3.5" />
                                    Enregistrer les règles
                                </Button>
                            </div>
                        </DialogFooter>
                    </form>
                ) : (
                    <div className="flex min-h-0 flex-1 flex-col">
                        <div className="min-h-0 flex-1 space-y-4 overflow-y-auto px-6 py-4">
                            <div className="grid gap-3 sm:grid-cols-2">
                                <div className="space-y-1.5">
                                    <Label className="text-xs font-semibold">
                                        Opération à tester
                                    </Label>
                                    <select
                                        value={simOperation}
                                        onChange={(e) =>
                                            setSimOperation(
                                                e.target.value as RuleOperation,
                                            )
                                        }
                                        className="flex h-9 w-full rounded-md border border-input bg-background px-3 py-1 text-xs shadow-xs"
                                    >
                                        {OPERATIONS.map((op) => (
                                            <option key={op.key} value={op.key}>
                                                {op.label}
                                            </option>
                                        ))}
                                    </select>
                                </div>

                                <div className="space-y-1.5">
                                    <Label className="text-xs font-semibold">
                                        Session utilisateur simulée (`auth`)
                                    </Label>
                                    <select
                                        value={simUserId}
                                        onChange={(e) =>
                                            setSimUserId(e.target.value)
                                        }
                                        className="flex h-9 w-full rounded-md border border-input bg-background px-3 py-1 text-xs shadow-xs"
                                    >
                                        <option value="">
                                            Anonyme (auth == null)
                                        </option>
                                        {sampleTenantUsers.map((u) => (
                                            <option key={u.id} value={u.id}>
                                                {u.email}{' '}
                                                {u.name ? `(${u.name})` : ''}
                                            </option>
                                        ))}
                                    </select>
                                </div>
                            </div>

                            <div className="rounded-lg bg-muted/40 px-3 py-2 font-mono text-xs">
                                <span className="text-muted-foreground">
                                    Expression testée ({simOperation}) :{' '}
                                </span>
                                <span className="font-semibold text-foreground">
                                    {rulesDraft[simOperation] ||
                                        '(politique défaut)'}
                                </span>
                            </div>

                            <div className="grid gap-3 sm:grid-cols-2">
                                {simOperation !== 'create' && (
                                    <div className="space-y-1.5">
                                        <Label className="text-xs font-semibold">
                                            Document existant (`doc` JSON)
                                        </Label>
                                        <textarea
                                            value={simDocJson}
                                            onChange={(e) =>
                                                setSimDocJson(e.target.value)
                                            }
                                            rows={6}
                                            className="w-full rounded-md border border-input bg-background p-2.5 font-mono text-xs"
                                        />
                                    </div>
                                )}

                                {(simOperation === 'create' ||
                                    simOperation === 'update') && (
                                    <div className="space-y-1.5">
                                        <Label className="text-xs font-semibold">
                                            Payload entrant (`input` JSON)
                                        </Label>
                                        <textarea
                                            value={simInputJson}
                                            onChange={(e) =>
                                                setSimInputJson(e.target.value)
                                            }
                                            rows={6}
                                            className="w-full rounded-md border border-input bg-background p-2.5 font-mono text-xs"
                                        />
                                    </div>
                                )}
                            </div>

                            {simError && (
                                <div className="flex items-start gap-2 rounded-lg border border-red-500/40 bg-red-500/10 p-3 text-xs text-red-700 dark:text-red-300">
                                    <ShieldAlert className="mt-0.5 size-4 shrink-0" />
                                    <span>{simError}</span>
                                </div>
                            )}

                            {simResult && (
                                <div
                                    className={`space-y-2 rounded-xl border p-3.5 text-xs ${
                                        simResult.allowed
                                            ? 'border-emerald-500/40 bg-emerald-500/10'
                                            : 'border-red-500/40 bg-red-500/10'
                                    }`}
                                >
                                    <div className="flex items-center justify-between gap-2">
                                        <span className="flex items-center gap-1.5 font-bold">
                                            {simResult.allowed ? (
                                                <>
                                                    <CheckCircle2 className="size-4 text-emerald-600" />
                                                    AUTORISÉ
                                                </>
                                            ) : (
                                                <>
                                                    <XCircle className="size-4 text-red-600" />
                                                    REFUSÉ (403)
                                                </>
                                            )}
                                        </span>
                                        <Badge
                                            variant="secondary"
                                            className="font-mono text-[10px]"
                                        >
                                            mode: {simResult.mode}
                                        </Badge>
                                    </div>
                                    <p className="text-muted-foreground">
                                        {simResult.reason}
                                    </p>
                                    {simResult.sql_preview && (
                                        <div className="rounded-md bg-background/80 p-2 font-mono text-[11px]">
                                            <span className="text-muted-foreground">
                                                SQLite JSON1 WHERE :{' '}
                                            </span>
                                            <span>{simResult.sql_preview}</span>
                                        </div>
                                    )}
                                    {simResult.changed.length > 0 && (
                                        <div className="font-mono text-[11px] text-muted-foreground">
                                            Champs modifiés (`changed`) :{' '}
                                            {simResult.changed.join(', ')}
                                        </div>
                                    )}
                                </div>
                            )}
                        </div>

                        <DialogFooter className="shrink-0 gap-2 border-t bg-background px-6 py-3.5">
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                onClick={() => onOpenChange(false)}
                            >
                                Fermer
                            </Button>
                            <Button
                                type="button"
                                size="sm"
                                disabled={simLoading}
                                onClick={handleRunSimulation}
                            >
                                <Play className="mr-1.5 size-3.5" />
                                {simLoading
                                    ? 'Simulation...'
                                    : 'Tester la règle'}
                            </Button>
                        </DialogFooter>
                    </div>
                )}
            </DialogContent>
        </Dialog>
    );
}
