import { Head, router, useForm } from '@inertiajs/react';
import {
    Bug,
    Check,
    Copy,
    Gauge,
    HelpCircle,
    Inbox,
    Lightbulb,
    Mail,
    MessageSquare,
    Plus,
    Send,
    Sparkles,
} from 'lucide-react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import {
    reply as replySupportMessage,
    store as storeSupportMessage,
} from '@/actions/App/Http/Controllers/Dashboard/ClientSupportController';
import { FloatingSidePanel } from '@/components/floating-side-panel';
import { LiveStatusBadge } from '@/components/live-status-badge';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useLiveSync } from '@/hooks/use-live-sync';

type SupportMessageListItem = {
    id: number;
    category: string;
    priority: string;
    status: string;
    subject: string;
    body_preview: string;
    app_name: string | null;
    sent_via_email: boolean;
    email_recipient: string | null;
    replies_count: number;
    has_unread_reply: boolean;
    created_at: string | null;
    updated_at: string | null;
};

type SupportReply = {
    id: number;
    body: string;
    is_admin_reply: boolean;
    author_name: string;
    created_at: string | null;
};

type ActiveSupportMessage = {
    id: number;
    category: string;
    priority: string;
    status: string;
    subject: string;
    body: string;
    app_name: string | null;
    sent_via_email: boolean;
    email_recipient: string | null;
    created_at: string | null;
    updated_at: string | null;
    replies: SupportReply[];
};

const CATEGORY_META: Record<string, { label: string; icon: typeof Lightbulb }> =
    {
        feature_request: {
            label: 'Demande de fonctionnalité',
            icon: Lightbulb,
        },
        bug_report: { label: 'Rapport de bug', icon: Bug },
        support: { label: 'Support technique', icon: HelpCircle },
        quota: { label: 'Quota / Compte', icon: Gauge },
        other: { label: 'Autre suggestion', icon: Sparkles },
    };

const STATUS_META: Record<string, { label: string; className: string }> = {
    open: {
        label: 'Ouvert',
        className:
            'bg-emerald-500/15 text-emerald-700 hover:bg-emerald-500/15 dark:text-emerald-300',
    },
    in_progress: {
        label: 'En cours',
        className:
            'bg-blue-500/15 text-blue-700 hover:bg-blue-500/15 dark:text-blue-300',
    },
    resolved: {
        label: 'Résolu',
        className:
            'bg-zinc-500/15 text-zinc-700 hover:bg-zinc-500/15 dark:text-zinc-300',
    },
    closed: {
        label: 'Fermé',
        className: 'bg-muted text-muted-foreground hover:bg-muted',
    },
};

function formatDateTime(iso: string | null): string {
    if (!iso) {
        return '—';
    }

    return new Date(iso).toLocaleString('fr-FR', {
        dateStyle: 'medium',
        timeStyle: 'short',
    });
}

export default function ClientSupportIndex({
    supportEmail,
    apps,
    preselectedAppId,
    stats,
    filters,
    messages,
    activeMessage,
}: {
    supportEmail: string | null;
    apps: Array<{ id: string; name: string }>;
    preselectedAppId: string;
    stats: {
        total: number;
        unread: number;
        open: number;
        resolved: number;
    };
    filters: { status: string };
    messages: SupportMessageListItem[];
    activeMessage: ActiveSupportMessage | null;
}) {
    const [copiedEmail, setCopiedEmail] = useState(false);
    const [liveEnabled, setLiveEnabled] = useState(true);
    const [composeOpen, setComposeOpen] = useState(Boolean(preselectedAppId));

    const liveSync = useLiveSync({
        enabled: liveEnabled,
        tokenUrl: '/dashboard/realtime/token',
        channels: ['broadcast:support'],
        onlyProps: ['messages', 'activeMessage', 'stats'],
        throttleMs: 400,
        fallbackPollMs: 15000,
    });

    const createForm = useForm({
        category: 'feature_request',
        priority: 'normal',
        app_id: preselectedAppId,
        subject: '',
        body: '',
        send_email: Boolean(supportEmail),
    });

    const replyForm = useForm({
        body: '',
    });

    function handleCopySupportEmail() {
        if (!supportEmail) {
            return;
        }
        void navigator.clipboard.writeText(supportEmail);
        setCopiedEmail(true);
        setTimeout(() => setCopiedEmail(false), 2000);
    }

    function handleCreateSubmit(e: FormEvent) {
        e.preventDefault();
        createForm.transform((data) => ({
            ...data,
            app_id:
                data.app_id === '__none__' || data.app_id === ''
                    ? null
                    : data.app_id,
        }));
        createForm.submit(storeSupportMessage(), {
            preserveScroll: true,
            onSuccess: () => {
                createForm.reset('subject', 'body');
                setComposeOpen(false);
            },
        });
    }

    function handleReplySubmit(e: FormEvent) {
        e.preventDefault();
        if (!activeMessage) {
            return;
        }
        replyForm.submit(replySupportMessage(activeMessage.id), {
            preserveScroll: true,
            onSuccess: () => replyForm.reset('body'),
        });
    }

    function handleFilterStatus(nextStatus: string) {
        router.get(
            '/dashboard/support',
            { status: nextStatus === 'all' ? undefined : nextStatus },
            { preserveState: true, preserveScroll: true },
        );
    }

    function selectMessage(id: number) {
        router.get(
            '/dashboard/support',
            {
                status: filters.status === 'all' ? undefined : filters.status,
                message: id,
            },
            { preserveState: true, preserveScroll: true },
        );
    }

    const kpis = [
        {
            label: 'Total messages',
            value: stats.total,
            accent: 'text-foreground',
        },
        {
            label: 'Réponses non lues',
            value: stats.unread,
            accent:
                stats.unread > 0
                    ? 'text-emerald-600 dark:text-emerald-400'
                    : 'text-foreground',
        },
        {
            label: 'Ouverts / En cours',
            value: stats.open,
            accent: 'text-foreground',
        },
        {
            label: 'Résolus / Fermés',
            value: stats.resolved,
            accent: 'text-foreground',
        },
    ];

    return (
        <>
            <Head title="Support & Messagerie — Espace Développeur Zenbase" />
            <div className="flex flex-1 flex-col gap-5 p-6">
                {/* Header + Sober Support Email + Primary Compose Action */}
                <div className="flex flex-wrap items-end justify-between gap-4">
                    <div>
                        <div className="flex flex-wrap items-center gap-2">
                            <span className="text-xs font-semibold tracking-wider text-emerald-600 uppercase dark:text-emerald-400">
                                Support Client &amp; Messagerie Interne
                            </span>
                            <LiveStatusBadge
                                enabled={liveEnabled}
                                status={liveSync.status}
                                lastUpdatedAt={liveSync.lastUpdatedAt}
                                isReloading={liveSync.isReloading}
                                onToggle={() => setLiveEnabled((prev) => !prev)}
                            />
                        </div>
                        <h1 className="mt-1 flex items-center gap-2 text-2xl font-bold tracking-tight">
                            <Inbox className="size-6 text-emerald-600 dark:text-emerald-400" />
                            Support &amp; Messages
                        </h1>
                        <p className="text-sm text-muted-foreground">
                            Suivez vos échanges avec l&apos;administrateur,
                            proposez de nouvelles fonctionnalités ou signalez un
                            bug.
                        </p>
                    </div>

                    <div className="flex flex-wrap items-center gap-3">
                        {supportEmail && (
                            <div className="flex items-center gap-2 text-xs text-muted-foreground">
                                <Mail className="size-3.5 shrink-0 text-emerald-600 dark:text-emerald-400" />
                                <span>Support :</span>
                                <a
                                    href={`mailto:${supportEmail}?subject=${encodeURIComponent('[Zenbase] Demande de support')}`}
                                    className="font-mono font-medium text-foreground transition-colors hover:text-emerald-600 hover:underline dark:hover:text-emerald-400"
                                >
                                    {supportEmail}
                                </a>
                                <button
                                    type="button"
                                    onClick={handleCopySupportEmail}
                                    title="Copier l'adresse e-mail du support"
                                    className="inline-flex cursor-pointer items-center rounded p-1 text-muted-foreground transition-colors hover:bg-muted hover:text-foreground"
                                >
                                    {copiedEmail ? (
                                        <Check className="size-3.5 text-emerald-500" />
                                    ) : (
                                        <Copy className="size-3.5" />
                                    )}
                                </button>
                            </div>
                        )}

                        <Button
                            type="button"
                            className="cursor-pointer"
                            onClick={() => setComposeOpen(true)}
                        >
                            <Plus className="mr-1.5 size-4" />
                            Contacter le support
                        </Button>
                    </div>
                </div>

                {/* Compact Unified KPI Bar */}
                <div className="grid grid-cols-2 divide-y divide-border/50 rounded-xl bg-card ring-1 ring-border/60 sm:grid-cols-4 sm:divide-x sm:divide-y-0">
                    {kpis.map((item) => (
                        <div
                            key={item.label}
                            className="flex items-center justify-between gap-2 px-4 py-2.5"
                        >
                            <span className="truncate text-xs text-muted-foreground">
                                {item.label}
                            </span>
                            <span
                                className={`font-mono text-base font-bold tabular-nums ${item.accent}`}
                            >
                                {item.value}
                            </span>
                        </div>
                    ))}
                </div>

                {/* Split Inbox & Conversation Reader */}
                <div className="grid gap-5 lg:grid-cols-12">
                    {/* Left: Messages List (clean, borderless rows with clear hover + cursor-pointer) */}
                    <section className="flex flex-col overflow-hidden rounded-2xl bg-card ring-1 ring-border/60 lg:col-span-5">
                        <div className="flex items-center justify-between gap-2 border-b border-border/50 px-5 py-3.5">
                            <div className="flex items-center gap-2">
                                <h2 className="text-sm font-semibold">
                                    Mes messages
                                </h2>
                                <span className="font-mono text-xs text-muted-foreground">
                                    ({messages.length})
                                </span>
                            </div>
                            <Select
                                value={filters.status}
                                onValueChange={handleFilterStatus}
                            >
                                <SelectTrigger className="h-8 w-36 text-xs">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="all">
                                        Tous les statuts
                                    </SelectItem>
                                    <SelectItem value="open">
                                        Ouverts
                                    </SelectItem>
                                    <SelectItem value="in_progress">
                                        En cours
                                    </SelectItem>
                                    <SelectItem value="resolved">
                                        Résolus
                                    </SelectItem>
                                    <SelectItem value="closed">
                                        Fermés
                                    </SelectItem>
                                </SelectContent>
                            </Select>
                        </div>

                        {messages.length === 0 ? (
                            <div className="flex flex-1 flex-col items-center justify-center gap-3 p-10 text-center">
                                <MessageSquare className="size-8 text-muted-foreground/40" />
                                <p className="max-w-xs text-xs text-muted-foreground">
                                    {filters.status === 'all'
                                        ? "Vous n'avez pas encore envoyé de message au support."
                                        : 'Aucun message ne correspond à ce statut.'}
                                </p>
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="outline"
                                    className="cursor-pointer"
                                    onClick={() => setComposeOpen(true)}
                                >
                                    <Send className="mr-1.5 size-3.5" />
                                    Envoyer un message
                                </Button>
                            </div>
                        ) : (
                            <div className="max-h-[40rem] divide-y divide-border/40 overflow-y-auto">
                                {messages.map((msg) => {
                                    const isActive =
                                        activeMessage?.id === msg.id;
                                    const statusInfo =
                                        STATUS_META[msg.status] ??
                                        STATUS_META.open;
                                    const catInfo =
                                        CATEGORY_META[msg.category] ??
                                        CATEGORY_META.support;

                                    return (
                                        <button
                                            key={msg.id}
                                            type="button"
                                            onClick={() =>
                                                selectMessage(msg.id)
                                            }
                                            className={`group relative block w-full cursor-pointer px-5 py-3.5 text-left transition-colors ${
                                                isActive
                                                    ? 'bg-emerald-500/8'
                                                    : msg.has_unread_reply
                                                      ? 'bg-muted/30 hover:bg-muted/60'
                                                      : 'hover:bg-muted/50'
                                            }`}
                                        >
                                            {isActive && (
                                                <span
                                                    aria-hidden="true"
                                                    className="absolute inset-y-2 left-0 w-1 rounded-r-full bg-emerald-500"
                                                />
                                            )}

                                            <div className="flex items-start justify-between gap-2">
                                                <div className="flex min-w-0 items-center gap-2">
                                                    {msg.has_unread_reply && (
                                                        <span className="size-2 shrink-0 rounded-full bg-emerald-500" />
                                                    )}
                                                    <span
                                                        className={`truncate text-sm transition-colors group-hover:text-emerald-700 dark:group-hover:text-emerald-300 ${
                                                            msg.has_unread_reply
                                                                ? 'font-semibold text-foreground'
                                                                : 'font-medium text-foreground/90'
                                                        }`}
                                                    >
                                                        {msg.subject}
                                                    </span>
                                                </div>
                                                <Badge
                                                    className={`shrink-0 text-[10px] ${statusInfo.className}`}
                                                >
                                                    {statusInfo.label}
                                                </Badge>
                                            </div>

                                            <p className="mt-1.5 line-clamp-2 text-xs leading-relaxed text-muted-foreground">
                                                {msg.body_preview}
                                            </p>

                                            <div className="mt-2 flex flex-wrap items-center justify-between gap-2 text-[11px] text-muted-foreground/90">
                                                <span className="inline-flex items-center gap-1">
                                                    <catInfo.icon className="size-3" />
                                                    {catInfo.label}
                                                    {msg.app_name && (
                                                        <span className="ml-1 rounded bg-muted px-1.5 py-0.5 font-mono text-[10px]">
                                                            {msg.app_name}
                                                        </span>
                                                    )}
                                                    {msg.sent_via_email && (
                                                        <Mail className="ml-1 size-3 text-emerald-600 dark:text-emerald-400" />
                                                    )}
                                                </span>
                                                <span>
                                                    {msg.replies_count} réponse
                                                    {msg.replies_count > 1
                                                        ? 's'
                                                        : ''}{' '}
                                                    ·{' '}
                                                    {formatDateTime(
                                                        msg.updated_at,
                                                    )}
                                                </span>
                                            </div>
                                        </button>
                                    );
                                })}
                            </div>
                        )}
                    </section>

                    {/* Right: Active Conversation Reader */}
                    <section className="flex flex-col overflow-hidden rounded-2xl bg-card ring-1 ring-border/60 lg:col-span-7">
                        {!activeMessage ? (
                            <div className="flex h-full min-h-80 flex-col items-center justify-center gap-2 p-8 text-center text-sm text-muted-foreground">
                                <Inbox className="size-8 text-muted-foreground/40" />
                                <p>
                                    Sélectionnez un message dans la liste pour
                                    consulter l&apos;historique et les réponses
                                    de l&apos;administrateur.
                                </p>
                            </div>
                        ) : (
                            <>
                                {/* Conversation Header */}
                                <div className="border-b border-border/50 px-6 py-4">
                                    <div className="flex flex-wrap items-start justify-between gap-3">
                                        <div className="min-w-0 flex-1 space-y-1.5">
                                            <div className="flex flex-wrap items-center gap-1.5">
                                                <Badge
                                                    variant="secondary"
                                                    className="text-[11px]"
                                                >
                                                    {CATEGORY_META[
                                                        activeMessage.category
                                                    ]?.label ??
                                                        activeMessage.category}
                                                </Badge>
                                                {activeMessage.app_name && (
                                                    <Badge
                                                        variant="secondary"
                                                        className="font-mono text-[11px]"
                                                    >
                                                        App :{' '}
                                                        {activeMessage.app_name}
                                                    </Badge>
                                                )}
                                                {activeMessage.sent_via_email && (
                                                    <span className="inline-flex items-center gap-1 rounded-md bg-emerald-500/10 px-2 py-0.5 text-[11px] font-medium text-emerald-700 dark:text-emerald-300">
                                                        <Mail className="size-3" />
                                                        Transmis par e-mail
                                                    </span>
                                                )}
                                            </div>
                                            <h2 className="text-lg font-semibold tracking-tight">
                                                {activeMessage.subject}
                                            </h2>
                                            <p className="text-xs text-muted-foreground">
                                                Envoyé le{' '}
                                                {formatDateTime(
                                                    activeMessage.created_at,
                                                )}
                                            </p>
                                        </div>
                                        <Badge
                                            className={
                                                (
                                                    STATUS_META[
                                                        activeMessage.status
                                                    ] ?? STATUS_META.open
                                                ).className
                                            }
                                        >
                                            {
                                                (
                                                    STATUS_META[
                                                        activeMessage.status
                                                    ] ?? STATUS_META.open
                                                ).label
                                            }
                                        </Badge>
                                    </div>
                                </div>

                                {/* Thread Body (soft borderless surfaces) */}
                                <div className="flex-1 space-y-4 px-6 py-5">
                                    <div className="rounded-xl bg-muted/40 p-4 text-sm leading-relaxed whitespace-pre-wrap">
                                        {activeMessage.body}
                                    </div>

                                    {activeMessage.replies.length > 0 && (
                                        <div className="space-y-3">
                                            {activeMessage.replies.map(
                                                (reply) => (
                                                    <div
                                                        key={reply.id}
                                                        className={`rounded-xl p-4 text-sm ${
                                                            reply.is_admin_reply
                                                                ? 'bg-emerald-500/8'
                                                                : 'bg-muted/35'
                                                        }`}
                                                    >
                                                        <div className="mb-1.5 flex items-center justify-between text-xs">
                                                            <span className="font-semibold">
                                                                {
                                                                    reply.author_name
                                                                }{' '}
                                                                {reply.is_admin_reply && (
                                                                    <Badge className="ml-1.5 bg-emerald-500/15 text-[10px] text-emerald-700 hover:bg-emerald-500/15 dark:text-emerald-300">
                                                                        Administrateur
                                                                    </Badge>
                                                                )}
                                                            </span>
                                                            <span className="text-muted-foreground">
                                                                {formatDateTime(
                                                                    reply.created_at,
                                                                )}
                                                            </span>
                                                        </div>
                                                        <p className="leading-relaxed whitespace-pre-wrap">
                                                            {reply.body}
                                                        </p>
                                                    </div>
                                                ),
                                            )}
                                        </div>
                                    )}

                                    {/* Client Reply Form */}
                                    <form
                                        onSubmit={handleReplySubmit}
                                        className="space-y-3 border-t border-border/50 pt-4"
                                    >
                                        <Label
                                            htmlFor="client-reply-body"
                                            className="text-xs font-semibold"
                                        >
                                            Ajouter une réponse
                                        </Label>
                                        <textarea
                                            id="client-reply-body"
                                            rows={3}
                                            placeholder="Complétez votre demande ou répondez à l'administrateur..."
                                            value={replyForm.data.body}
                                            onChange={(e) =>
                                                replyForm.setData(
                                                    'body',
                                                    e.target.value,
                                                )
                                            }
                                            required
                                            className="w-full rounded-xl bg-muted/35 px-3.5 py-2.5 text-sm ring-1 ring-border/60 transition outline-none focus-visible:bg-background focus-visible:ring-2 focus-visible:ring-ring"
                                        />
                                        {replyForm.errors.body && (
                                            <p className="text-xs text-red-500">
                                                {replyForm.errors.body}
                                            </p>
                                        )}
                                        <div className="flex justify-end">
                                            <Button
                                                type="submit"
                                                size="sm"
                                                className="cursor-pointer"
                                                disabled={replyForm.processing}
                                            >
                                                <Send className="mr-1.5 size-3.5" />
                                                {replyForm.processing
                                                    ? 'Envoi...'
                                                    : 'Répondre'}
                                            </Button>
                                        </div>
                                    </form>
                                </div>
                            </>
                        )}
                    </section>
                </div>
            </div>

            {/* Floating Sidebar: Contacter l'administrateur & le support */}
            <FloatingSidePanel
                open={composeOpen}
                onOpenChange={setComposeOpen}
                title="Contacter l'administrateur & le support"
                description="Votre message est enregistré dans la messagerie interne de l'administrateur et peut également être envoyé par e-mail."
                icon={<Send className="size-4" />}
                defaultWidth={560}
                minWidth={420}
                storageKey="client-support-compose"
                footer={
                    <div className="flex items-center justify-end gap-2">
                        <Button
                            type="button"
                            variant="outline"
                            className="cursor-pointer"
                            onClick={() => setComposeOpen(false)}
                        >
                            Annuler
                        </Button>
                        <Button
                            type="submit"
                            form="client-support-create-form"
                            className="cursor-pointer"
                            disabled={createForm.processing}
                        >
                            <Send className="mr-1.5 size-4" />
                            {createForm.processing
                                ? 'Envoi en cours...'
                                : 'Envoyer le message'}
                        </Button>
                    </div>
                }
            >
                <form
                    id="client-support-create-form"
                    onSubmit={handleCreateSubmit}
                    className="space-y-4"
                >
                    <div className="grid gap-4 sm:grid-cols-2">
                        <div className="space-y-1.5">
                            <Label htmlFor="support-category">Catégorie</Label>
                            <Select
                                value={createForm.data.category}
                                onValueChange={(v) =>
                                    createForm.setData('category', v)
                                }
                            >
                                <SelectTrigger id="support-category">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="feature_request">
                                        Demande de fonctionnalité
                                    </SelectItem>
                                    <SelectItem value="bug_report">
                                        Rapport de bug
                                    </SelectItem>
                                    <SelectItem value="support">
                                        Support technique
                                    </SelectItem>
                                    <SelectItem value="quota">
                                        Demande de quota / compte
                                    </SelectItem>
                                    <SelectItem value="other">
                                        Autre suggestion
                                    </SelectItem>
                                </SelectContent>
                            </Select>
                        </div>

                        <div className="space-y-1.5">
                            <Label htmlFor="support-priority">Priorité</Label>
                            <Select
                                value={createForm.data.priority}
                                onValueChange={(v) =>
                                    createForm.setData('priority', v)
                                }
                            >
                                <SelectTrigger id="support-priority">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="low">Basse</SelectItem>
                                    <SelectItem value="normal">
                                        Normale
                                    </SelectItem>
                                    <SelectItem value="high">Haute</SelectItem>
                                </SelectContent>
                            </Select>
                        </div>
                    </div>

                    <div className="space-y-1.5">
                        <Label htmlFor="support-app">
                            Application concernée (optionnel)
                        </Label>
                        <Select
                            value={createForm.data.app_id || '__none__'}
                            onValueChange={(v) =>
                                createForm.setData(
                                    'app_id',
                                    v === '__none__' ? '' : v,
                                )
                            }
                        >
                            <SelectTrigger id="support-app">
                                <SelectValue placeholder="Général (aucune app)" />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="__none__">
                                    Général (aucune app)
                                </SelectItem>
                                {apps.map((app) => (
                                    <SelectItem key={app.id} value={app.id}>
                                        {app.name}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    </div>

                    <div className="space-y-1.5">
                        <Label htmlFor="support-subject">Sujet</Label>
                        <Input
                            id="support-subject"
                            placeholder="Ex. : Ajouter un export CSV dans l'explorateur NoSQL"
                            value={createForm.data.subject}
                            onChange={(e) =>
                                createForm.setData('subject', e.target.value)
                            }
                            required
                        />
                        {createForm.errors.subject && (
                            <p className="text-xs text-red-500">
                                {createForm.errors.subject}
                            </p>
                        )}
                    </div>

                    <div className="space-y-1.5">
                        <Label htmlFor="support-body">Message</Label>
                        <textarea
                            id="support-body"
                            rows={6}
                            placeholder="Décrivez votre besoin, le contexte, les étapes pour reproduire un bug ou votre suggestion..."
                            value={createForm.data.body}
                            onChange={(e) =>
                                createForm.setData('body', e.target.value)
                            }
                            required
                            className="w-full rounded-xl bg-muted/35 px-3.5 py-2.5 text-sm ring-1 ring-border/60 transition outline-none focus-visible:bg-background focus-visible:ring-2 focus-visible:ring-ring"
                        />
                        {createForm.errors.body && (
                            <p className="text-xs text-red-500">
                                {createForm.errors.body}
                            </p>
                        )}
                    </div>

                    <label
                        htmlFor="support-send-email"
                        className={`flex items-start gap-2.5 rounded-xl bg-muted/40 p-3.5 text-xs ${
                            supportEmail
                                ? 'cursor-pointer'
                                : 'cursor-not-allowed opacity-60'
                        }`}
                    >
                        <Checkbox
                            id="support-send-email"
                            className="mt-0.5"
                            disabled={!supportEmail}
                            checked={
                                Boolean(supportEmail) &&
                                createForm.data.send_email
                            }
                            onCheckedChange={(val) =>
                                createForm.setData('send_email', val === true)
                            }
                        />
                        <span className="leading-relaxed text-muted-foreground">
                            {supportEmail ? (
                                <>
                                    Envoyer également une copie par e-mail à{' '}
                                    <strong className="font-mono text-foreground">
                                        {supportEmail}
                                    </strong>
                                </>
                            ) : (
                                "Aucune adresse e-mail de support n'est configurée par l'administrateur (envoi via messagerie interne uniquement)."
                            )}
                        </span>
                    </label>
                </form>
            </FloatingSidePanel>
        </>
    );
}

ClientSupportIndex.layout = {
    breadcrumbs: [
        { title: 'Mes Applications', href: '/dashboard' },
        { title: 'Support & Messages', href: '/dashboard/support' },
    ],
};
