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
    updateSupportEmail,
} from '@/actions/App/Http/Controllers/Admin/AdminSupportController';
import { ConfirmActionDialog } from '@/components/confirm-action-dialog';
import { LiveStatusBadge } from '@/components/live-status-badge';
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

    const emailForm = useForm({
        support_email: supportEmail ?? '',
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

    function handleSaveSupportEmail(e: FormEvent) {
        e.preventDefault();
        emailForm.transform((data) => ({
            support_email:
                data.support_email.trim() !== ''
                    ? data.support_email.trim()
                    : null,
        }));
        emailForm.submit(updateSupportEmail(), {
            preserveScroll: true,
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

    return (
        <>
            <Head title="Messagerie Support — Administration Zenbase" />
            <div className="flex flex-1 flex-col gap-6 p-6">
                {/* Header */}
                <div className="flex flex-wrap items-start justify-between gap-4">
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

                    {/* Support email inline config */}
                    <form
                        onSubmit={handleSaveSupportEmail}
                        className="flex flex-wrap items-end gap-2 rounded-xl border bg-muted/30 p-3"
                    >
                        <div className="space-y-1">
                            <Label
                                htmlFor="admin-support-email"
                                className="flex items-center gap-1.5 text-[11px] font-medium text-muted-foreground"
                            >
                                <Mail className="size-3.5 text-emerald-600 dark:text-emerald-400" />
                                Adresse e-mail de support client
                            </Label>
                            <Input
                                id="admin-support-email"
                                type="email"
                                placeholder="support@zenbase.io"
                                value={emailForm.data.support_email}
                                onChange={(e) =>
                                    emailForm.setData(
                                        'support_email',
                                        e.target.value,
                                    )
                                }
                                className="h-8 w-64 text-xs"
                            />
                            {emailForm.errors.support_email && (
                                <p className="text-[11px] text-red-500">
                                    {emailForm.errors.support_email}
                                </p>
                            )}
                        </div>
                        <Button
                            type="submit"
                            size="sm"
                            className="h-8 text-xs"
                            disabled={emailForm.processing}
                        >
                            Enregistrer
                        </Button>
                    </form>
                </div>

                {/* KPI Strip */}
                <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-5">
                    <Card>
                        <CardContent className="p-4">
                            <div className="text-xs text-muted-foreground">
                                Total messages
                            </div>
                            <div className="mt-1 font-mono text-2xl font-bold">
                                {stats.total}
                            </div>
                        </CardContent>
                    </Card>
                    <Card className="border-emerald-500/30">
                        <CardContent className="p-4">
                            <div className="text-xs text-muted-foreground">
                                Non lus
                            </div>
                            <div className="mt-1 font-mono text-2xl font-bold text-emerald-600 dark:text-emerald-400">
                                {stats.unread}
                            </div>
                        </CardContent>
                    </Card>
                    <Card>
                        <CardContent className="p-4">
                            <div className="text-xs text-muted-foreground">
                                Ouverts / En cours
                            </div>
                            <div className="mt-1 font-mono text-2xl font-bold">
                                {stats.open}
                            </div>
                        </CardContent>
                    </Card>
                    <Card>
                        <CardContent className="p-4">
                            <div className="text-xs text-muted-foreground">
                                Demandes de fonctionnalités
                            </div>
                            <div className="mt-1 font-mono text-2xl font-bold">
                                {stats.feature_requests}
                            </div>
                        </CardContent>
                    </Card>
                    <Card>
                        <CardContent className="p-4">
                            <div className="text-xs text-muted-foreground">
                                Rapports de bugs
                            </div>
                            <div className="mt-1 font-mono text-2xl font-bold">
                                {stats.bug_reports}
                            </div>
                        </CardContent>
                    </Card>
                </div>

                {/* Filter Bar */}
                <div className="flex flex-wrap items-center gap-3">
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
                        className="h-9 text-xs"
                        onClick={() =>
                            applyFilters({ unread: !filters.unread, page: 1 })
                        }
                    >
                        Non lus uniquement ({stats.unread})
                    </Button>
                </div>

                {/* Split Inbox View */}
                <div className="grid gap-6 lg:grid-cols-12">
                    {/* Left: Message list */}
                    <Card className="lg:col-span-5">
                        <CardHeader className="pb-3">
                            <CardTitle className="text-base">
                                Boîte de réception ({messages.total})
                            </CardTitle>
                        </CardHeader>
                        <CardContent className="space-y-2">
                            {messages.items.length === 0 ? (
                                <div className="rounded-xl border border-dashed p-8 text-center text-xs text-muted-foreground">
                                    Aucun message ne correspond à vos filtres.
                                </div>
                            ) : (
                                <div className="max-h-[38rem] space-y-2 overflow-y-auto pr-1">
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
                                                className={`w-full rounded-xl border p-3.5 text-left transition ${
                                                    isActive
                                                        ? 'border-emerald-500/50 bg-emerald-500/5'
                                                        : msg.is_unread
                                                          ? 'border-emerald-500/25 bg-muted/30 hover:bg-muted/50'
                                                          : 'border-border/60 hover:bg-muted/30'
                                                }`}
                                            >
                                                <div className="flex items-start justify-between gap-2">
                                                    <div className="flex min-w-0 items-center gap-2">
                                                        {msg.is_unread && (
                                                            <span className="size-2 shrink-0 rounded-full bg-emerald-500" />
                                                        )}
                                                        <span
                                                            className={`truncate text-sm ${
                                                                msg.is_unread
                                                                    ? 'font-bold'
                                                                    : 'font-medium'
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
                                                    <span className="font-medium text-foreground">
                                                        {msg.sender?.name ??
                                                            'Client'}
                                                    </span>
                                                    <span>·</span>
                                                    <span className="truncate font-mono text-[11px]">
                                                        {msg.sender?.email ??
                                                            '—'}
                                                    </span>
                                                </div>

                                                <p className="mt-1.5 line-clamp-2 text-xs text-muted-foreground">
                                                    {msg.body_preview}
                                                </p>

                                                <div className="mt-2 flex flex-wrap items-center justify-between gap-2 text-[11px] text-muted-foreground">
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
                                <div className="flex items-center justify-between pt-2 text-xs text-muted-foreground">
                                    <span>
                                        Page {messages.page} /{' '}
                                        {messages.last_page}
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
                                                messages.page >=
                                                messages.last_page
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
                        </CardContent>
                    </Card>

                    {/* Right: Conversation Detail */}
                    <Card className="lg:col-span-7">
                        {!activeMessage ? (
                            <CardContent className="flex h-full min-h-80 items-center justify-center p-8 text-center text-sm text-muted-foreground">
                                Sélectionnez un message client pour le lire et y
                                répondre.
                            </CardContent>
                        ) : (
                            <>
                                <CardHeader className="border-b pb-4">
                                    <div className="flex flex-wrap items-start justify-between gap-3">
                                        <div className="space-y-1">
                                            <div className="flex flex-wrap items-center gap-1.5">
                                                <Badge
                                                    variant="outline"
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
                                                    <Badge
                                                        variant="outline"
                                                        className="border-emerald-500/40 text-[11px] text-emerald-700 dark:text-emerald-300"
                                                    >
                                                        <Mail className="mr-1 size-3" />
                                                        Copie e-mail envoyée
                                                    </Badge>
                                                )}
                                            </div>

                                            <CardTitle className="text-lg">
                                                {activeMessage.subject}
                                            </CardTitle>

                                            <CardDescription className="text-xs">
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
                                            </CardDescription>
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
                                                variant="outline"
                                                size="sm"
                                                className="h-8 px-2.5 text-xs"
                                                onClick={handleToggleRead}
                                            >
                                                <MailOpen className="mr-1.5 size-3.5" />
                                                {activeMessage.is_unread
                                                    ? 'Marquer lu'
                                                    : 'Marquer non lu'}
                                            </Button>

                                            <Button
                                                type="button"
                                                variant="outline"
                                                size="sm"
                                                className="h-8 px-2 text-red-600 hover:text-red-700 dark:text-red-400"
                                                onClick={() =>
                                                    setDeleteDialogOpen(true)
                                                }
                                            >
                                                <Trash2 className="size-3.5" />
                                            </Button>
                                        </div>
                                    </div>
                                </CardHeader>

                                <CardContent className="space-y-4 pt-4">
                                    {/* Original client message */}
                                    <div className="rounded-xl border bg-muted/20 p-4 text-sm whitespace-pre-wrap">
                                        {activeMessage.body}
                                    </div>

                                    {/* Replies */}
                                    {activeMessage.replies.length > 0 && (
                                        <div className="space-y-3">
                                            {activeMessage.replies.map(
                                                (reply) => (
                                                    <div
                                                        key={reply.id}
                                                        className={`rounded-xl border p-3.5 text-sm ${
                                                            reply.is_admin_reply
                                                                ? 'border-emerald-500/30 bg-emerald-500/5'
                                                                : 'bg-muted/20'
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
                                                        <p className="whitespace-pre-wrap">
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
                                        className="space-y-3 border-t pt-4"
                                    >
                                        <Label htmlFor="admin-reply-body">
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
                                            className="w-full rounded-lg border border-input bg-transparent px-3 py-2 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50"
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
                                </CardContent>
                            </>
                        )}
                    </Card>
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
