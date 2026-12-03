import { Head, router, useForm } from '@inertiajs/react';
import {
    Bug,
    CheckCircle2,
    Gauge,
    HelpCircle,
    Inbox,
    Lightbulb,
    Mail,
    MailOpen,
    Search,
    Send,
    Sparkles,
    Trash2,
} from 'lucide-react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import {
    destroy as destroySupportMessage,
    reply as replySupportMessage,
    toggleRead,
    updateStatus,
} from '@/actions/App/Http/Controllers/Admin/AdminSupportController';
import { ConfirmActionDialog } from '@/components/confirm-action-dialog';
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

type AdminMessageItem = {
    id: number;
    category: string;
    priority: string;
    status: string;
    subject: string;
    body_preview: string;
    is_unread: boolean;
    sent_via_email: boolean;
    email_recipient: string | null;
    replies_count: number;
    sender: { id: number; name: string; email: string } | null;
    app_name: string | null;
    created_at: string | null;
    updated_at: string | null;
};

type AdminActiveMessage = {
    id: number;
    category: string;
    priority: string;
    status: string;
    subject: string;
    body: string;
    is_unread: boolean;
    sent_via_email: boolean;
    email_recipient: string | null;
    sender: { id: number; name: string; email: string } | null;
    app_name: string | null;
    created_at: string | null;
    updated_at: string | null;
    replies: Array<{
        id: number;
        body: string;
        is_admin_reply: boolean;
        author_name: string;
        created_at: string | null;
    }>;
};

const CATEGORY_META: Record<string, { label: string; icon: typeof Lightbulb }> =
    {
        feature_request: { label: 'Fonctionnalité', icon: Lightbulb },
        bug_report: { label: 'Rapport de bug', icon: Bug },
        support: { label: 'Support', icon: HelpCircle },
        quota: { label: 'Quota / Compte', icon: Gauge },
        other: { label: 'Suggestion', icon: Sparkles },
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

export default function AdminSupportIndex({
    supportEmail,
    stats,
    filters,
    messages,
    activeMessage,
}: {
    supportEmail: string | null;
    stats: {
        total: number;
        unread: number;
        open: number;
        feature_requests: number;
        bug_reports: number;
    };
    filters: {
        search: string;
        status: string;
        category: string;
        unread: boolean;
    };
    messages: {
        items: AdminMessageItem[];
        total: number;
        page: number;
        last_page: number;
        per_page: number;
    };
    activeMessage: AdminActiveMessage | null;
}) {
    const [searchInput, setSearchInput] = useState(filters.search);
    const [deleteDialogOpen, setDeleteDialogOpen] = useState(false);
    const [liveEnabled, setLiveEnabled] = useState(true);

    const liveSync = useLiveSync({
        enabled: liveEnabled,
        tokenUrl: '/admin/realtime/token',
        channels: ['broadcast:support'],
        onlyProps: ['messages', 'activeMessage', 'stats'],
        throttleMs: 400,
        fallbackPollMs: 15000,
    });

    const replyForm = useForm({
        body: '',
        notify_by_email: true,
    });

    function applyFilters(
        next: Partial<typeof filters> & { message?: number; page?: number },
    ) {
        const merged = {
            search: next.search !== undefined ? next.search : filters.search,
            status: next.status !== undefined ? next.status : filters.status,
            category:
                next.category !== undefined ? next.category : filters.category,
            unread: next.unread !== undefined ? next.unread : filters.unread,
            message: next.message,
            page: next.page,
        };

        router.get(
            '/admin/support',
            {
                search: merged.search || undefined,
                status: merged.status === 'all' ? undefined : merged.status,
                category:
                    merged.category === 'all' ? undefined : merged.category,
                unread: merged.unread ? '1' : undefined,
                message: merged.message,
                page: merged.page,
            },
            { preserveState: true, preserveScroll: true },
        );
    }

    function handleSearchSubmit(e: FormEvent) {
        e.preventDefault();
        applyFilters({ search: searchInput, page: 1 });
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

    function handleStatusChange(nextStatus: string) {
        if (!activeMessage) {
            return;
        }
        router.patch(
            updateStatus.url(activeMessage.id),
            { status: nextStatus },
            { preserveScroll: true },
        );
    }

    function handleToggleRead() {
        if (!activeMessage) {
            return;
        }
        router.patch(
            toggleRead.url(activeMessage.id),
            {},
            { preserveScroll: true },
        );
    }

    function handleConfirmDelete() {
        if (!activeMessage) {
            return;
        }
        router.delete(destroySupportMessage.url(activeMessage.id), {
            preserveScroll: true,
            onFinish: () => setDeleteDialogOpen(false),
        });
    }

    const kpis = [
        {
            label: 'Total',
            value: stats.total,
            accent: 'text-foreground',
        },
        {
            label: 'Non lus',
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
            label: 'Fonctionnalités',
            value: stats.feature_requests,
            accent: 'text-foreground',
        },
        {
            label: 'Bugs',
            value: stats.bug_reports,
            accent: 'text-foreground',
        },
    ];

    return (
        <>
            <Head title="Messagerie Support — Administration Zenbase" />
            <div className="flex flex-1 flex-col gap-5 p-6">
                {/* Header + Sober Support Email Display */}
                <div className="flex flex-wrap items-end justify-between gap-4">
                    <div>
                        <div className="flex flex-wrap items-center gap-2">
                            <span className="text-xs font-semibold tracking-wider text-emerald-600 uppercase dark:text-emerald-400">
                                Supervision &amp; Support Client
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
                            Messagerie interne &amp; Support
                        </h1>
                        <p className="text-sm text-muted-foreground">
                            Consultez les messages, rapports de bugs et demandes
                            de fonctionnalités envoyés par les développeurs
                            clients.
                        </p>
                    </div>

                    {supportEmail && (
                        <div className="flex items-center gap-2 text-xs text-muted-foreground">
                            <Mail className="size-3.5 shrink-0 text-emerald-600 dark:text-emerald-400" />
                            <span>Support :</span>
                            <span className="font-mono font-medium text-foreground">
                                {supportEmail}
                            </span>
                        </div>
                    )}
                </div>

                {/* Compact Unified KPI Bar */}
                <div className="grid grid-cols-2 divide-y divide-border/50 rounded-xl bg-card ring-1 ring-border/60 sm:grid-cols-5 sm:divide-x sm:divide-y-0">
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

                {/* Filter Bar */}
                <div className="flex flex-wrap items-center gap-2.5">
                    <form
                        onSubmit={handleSearchSubmit}
                        className="relative min-w-56 flex-1"
                    >
                        <Search className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground" />
                        <Input
                            placeholder="Rechercher par sujet, contenu, client ou e-mail..."
                            value={searchInput}
                            onChange={(e) => setSearchInput(e.target.value)}
                            className="h-9 pl-9 text-xs"
                        />
                    </form>

                    <Select
                        value={filters.status}
                        onValueChange={(v) =>
                            applyFilters({ status: v, page: 1 })
                        }
                    >
                        <SelectTrigger className="h-9 w-36 text-xs">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value="all">Tous statuts</SelectItem>
                            <SelectItem value="open">Ouverts</SelectItem>
                            <SelectItem value="in_progress">
                                En cours
                            </SelectItem>
                            <SelectItem value="resolved">Résolus</SelectItem>
                            <SelectItem value="closed">Fermés</SelectItem>
                        </SelectContent>
                    </Select>

                    <Select
                        value={filters.category}
                        onValueChange={(v) =>
                            applyFilters({ category: v, page: 1 })
                        }
                    >
                        <SelectTrigger className="h-9 w-44 text-xs">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value="all">
                                Toutes catégories
                            </SelectItem>
                            <SelectItem value="feature_request">
                                Fonctionnalités
                            </SelectItem>
                            <SelectItem value="bug_report">
                                Rapports de bugs
                            </SelectItem>
                            <SelectItem value="support">Support</SelectItem>
                            <SelectItem value="quota">
                                Quota / Compte
                            </SelectItem>
                            <SelectItem value="other">Autres</SelectItem>
                        </SelectContent>
                    </Select>

                    <Button
                        type="button"
                        variant={filters.unread ? 'default' : 'outline'}
                        size="sm"
                        className="h-9 cursor-pointer text-xs"
                        onClick={() =>
                            applyFilters({ unread: !filters.unread, page: 1 })
                        }
                    >
                        Non lus ({stats.unread})
                    </Button>
                </div>

                {/* Split Inbox & Reader Workspace */}
                <div className="grid gap-5 lg:grid-cols-12">
                    {/* Left: Inbox List (clean, borderless rows with clear hover + cursor-pointer) */}
                    <section className="flex flex-col overflow-hidden rounded-2xl bg-card ring-1 ring-border/60 lg:col-span-5">
                        <div className="flex items-center justify-between border-b border-border/50 px-5 py-3.5">
                            <h2 className="text-sm font-semibold">
                                Boîte de réception
                            </h2>
                            <span className="font-mono text-xs text-muted-foreground">
                                {messages.total}
                            </span>
                        </div>

                        {messages.items.length === 0 ? (
                            <div className="flex flex-1 items-center justify-center p-10 text-center text-xs text-muted-foreground">
                                Aucun message ne correspond à vos filtres.
                            </div>
                        ) : (
                            <div className="max-h-[40rem] divide-y divide-border/40 overflow-y-auto">
                                {messages.items.map((msg) => {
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
                                                applyFilters({
                                                    message: msg.id,
                                                })
                                            }
                                            className={`group relative block w-full cursor-pointer px-5 py-3.5 text-left transition-colors ${
                                                isActive
                                                    ? 'bg-emerald-500/8'
                                                    : msg.is_unread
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
                                                    {msg.is_unread && (
                                                        <span className="size-2 shrink-0 rounded-full bg-emerald-500" />
                                                    )}
                                                    <span
                                                        className={`truncate text-sm transition-colors group-hover:text-emerald-700 dark:group-hover:text-emerald-300 ${
                                                            msg.is_unread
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

                                            <div className="mt-1 flex items-center gap-1.5 text-xs text-muted-foreground">
                                                <span className="font-medium text-foreground/85">
                                                    {msg.sender?.name ??
                                                        'Client'}
                                                </span>
                                                <span>·</span>
                                                <span className="truncate font-mono text-[11px]">
                                                    {msg.sender?.email ?? '—'}
                                                </span>
                                            </div>

                                            <p className="mt-1.5 line-clamp-2 text-xs leading-relaxed text-muted-foreground">
                                                {msg.body_preview}
                                            </p>

                                            <div className="mt-2 flex flex-wrap items-center justify-between gap-2 text-[11px] text-muted-foreground/90">
                                                <span className="inline-flex items-center gap-1">
                                                    <catInfo.icon className="size-3" />
                                                    {catInfo.label}
                                                    {msg.sent_via_email && (
                                                        <Mail className="ml-1 size-3 text-emerald-600 dark:text-emerald-400" />
                                                    )}
                                                </span>
                                                <span>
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

                        {messages.last_page > 1 && (
                            <div className="flex items-center justify-between border-t border-border/50 px-5 py-3 text-xs text-muted-foreground">
                                <span>
                                    Page {messages.page} / {messages.last_page}
                                </span>
                                <div className="flex gap-2">
                                    <Button
                                        type="button"
                                        size="sm"
                                        variant="outline"
                                        disabled={messages.page <= 1}
                                        onClick={() =>
                                            applyFilters({
                                                page: messages.page - 1,
                                            })
                                        }
                                    >
                                        Précédent
                                    </Button>
                                    <Button
                                        type="button"
                                        size="sm"
                                        variant="outline"
                                        disabled={
                                            messages.page >= messages.last_page
                                        }
                                        onClick={() =>
                                            applyFilters({
                                                page: messages.page + 1,
                                            })
                                        }
                                    >
                                        Suivant
                                    </Button>
                                </div>
                            </div>
                        )}
                    </section>

                    {/* Right: Email Reader & Conversation Thread */}
                    <section className="flex flex-col overflow-hidden rounded-2xl bg-card ring-1 ring-border/60 lg:col-span-7">
                        {!activeMessage ? (
                            <div className="flex h-full min-h-80 flex-col items-center justify-center gap-2 p-8 text-center text-sm text-muted-foreground">
                                <Inbox className="size-8 text-muted-foreground/40" />
                                <p>
                                    Sélectionnez un message client pour le lire
                                    et y répondre.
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
                                                <Badge
                                                    variant="secondary"
                                                    className="font-mono text-[10px] uppercase"
                                                >
                                                    Priorité :{' '}
                                                    {activeMessage.priority}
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
                                                        Copie e-mail
                                                    </span>
                                                )}
                                            </div>

                                            <h2 className="text-lg font-semibold tracking-tight">
                                                {activeMessage.subject}
                                            </h2>

                                            <p className="text-xs text-muted-foreground">
                                                De{' '}
                                                <strong className="text-foreground">
                                                    {activeMessage.sender
                                                        ?.name ?? 'Client'}
                                                </strong>{' '}
                                                (
                                                <span className="font-mono">
                                                    {activeMessage.sender
                                                        ?.email ?? '—'}
                                                </span>
                                                ) · Reçu le{' '}
                                                {formatDateTime(
                                                    activeMessage.created_at,
                                                )}
                                            </p>
                                        </div>

                                        <div className="flex flex-wrap items-center gap-2">
                                            <Select
                                                value={activeMessage.status}
                                                onValueChange={
                                                    handleStatusChange
                                                }
                                            >
                                                <SelectTrigger className="h-8 w-32 text-xs">
                                                    <SelectValue />
                                                </SelectTrigger>
                                                <SelectContent>
                                                    <SelectItem value="open">
                                                        Ouvert
                                                    </SelectItem>
                                                    <SelectItem value="in_progress">
                                                        En cours
                                                    </SelectItem>
                                                    <SelectItem value="resolved">
                                                        Résolu
                                                    </SelectItem>
                                                    <SelectItem value="closed">
                                                        Fermé
                                                    </SelectItem>
                                                </SelectContent>
                                            </Select>

                                            <Button
                                                type="button"
                                                variant="ghost"
                                                size="sm"
                                                className="h-8 cursor-pointer px-2.5 text-xs"
                                                onClick={handleToggleRead}
                                            >
                                                <MailOpen className="mr-1.5 size-3.5" />
                                                {activeMessage.is_unread
                                                    ? 'Marquer lu'
                                                    : 'Non lu'}
                                            </Button>

                                            <Button
                                                type="button"
                                                variant="ghost"
                                                size="sm"
                                                className="h-8 cursor-pointer px-2 text-red-600 hover:bg-red-500/10 hover:text-red-700 dark:text-red-400"
                                                onClick={() =>
                                                    setDeleteDialogOpen(true)
                                                }
                                                title="Supprimer cette conversation"
                                            >
                                                <Trash2 className="size-3.5" />
                                            </Button>
                                        </div>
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
                                                                        Admin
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

                                    {/* Admin Reply Form */}
                                    <form
                                        onSubmit={handleReplySubmit}
                                        className="space-y-3 border-t border-border/50 pt-4"
                                    >
                                        <Label
                                            htmlFor="admin-reply-body"
                                            className="text-xs font-semibold"
                                        >
                                            Répondre au client
                                        </Label>
                                        <textarea
                                            id="admin-reply-body"
                                            rows={4}
                                            placeholder="Rédigez votre réponse..."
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

                                        <div className="flex flex-wrap items-center justify-between gap-3">
                                            <label
                                                htmlFor="admin-reply-notify"
                                                className="flex cursor-pointer items-center gap-2 text-xs text-muted-foreground"
                                            >
                                                <Checkbox
                                                    id="admin-reply-notify"
                                                    checked={
                                                        replyForm.data
                                                            .notify_by_email
                                                    }
                                                    onCheckedChange={(val) =>
                                                        replyForm.setData(
                                                            'notify_by_email',
                                                            val === true,
                                                        )
                                                    }
                                                />
                                                <span>
                                                    Notifier également{' '}
                                                    <strong className="font-mono text-foreground">
                                                        {activeMessage.sender
                                                            ?.email ??
                                                            'le client'}
                                                    </strong>{' '}
                                                    par e-mail
                                                </span>
                                            </label>

                                            <div className="flex items-center gap-2">
                                                {activeMessage.status !==
                                                    'resolved' && (
                                                    <Button
                                                        type="button"
                                                        variant="outline"
                                                        size="sm"
                                                        className="cursor-pointer"
                                                        onClick={() =>
                                                            handleStatusChange(
                                                                'resolved',
                                                            )
                                                        }
                                                    >
                                                        <CheckCircle2 className="mr-1.5 size-3.5" />
                                                        Marquer résolu
                                                    </Button>
                                                )}
                                                <Button
                                                    type="submit"
                                                    size="sm"
                                                    className="cursor-pointer"
                                                    disabled={
                                                        replyForm.processing
                                                    }
                                                >
                                                    <Send className="mr-1.5 size-3.5" />
                                                    {replyForm.processing
                                                        ? 'Envoi...'
                                                        : 'Envoyer la réponse'}
                                                </Button>
                                            </div>
                                        </div>
                                    </form>
                                </div>
                            </>
                        )}
                    </section>
                </div>
            </div>

            <ConfirmActionDialog
                open={deleteDialogOpen}
                onOpenChange={setDeleteDialogOpen}
                title="Supprimer ce message ?"
                description="Cette conversation et toutes ses réponses seront définitivement supprimées de la messagerie interne."
                confirmLabel="Supprimer"
                variant="destructive"
                onConfirm={handleConfirmDelete}
            />
        </>
    );
}

AdminSupportIndex.layout = {
    breadcrumbs: [
        { title: 'Administration Globale', href: '/admin/dashboard' },
        { title: 'Messagerie Support', href: '/admin/support' },
    ],
};
