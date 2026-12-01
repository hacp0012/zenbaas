import { Head, router, useForm } from '@inertiajs/react';
import {
    Bug,
    Check,
    Copy,
    ExternalLink,
    Gauge,
    HelpCircle,
    Lightbulb,
    Mail,
    MessageSquare,
    Send,
    Sparkles,
} from 'lucide-react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import {
    reply as replySupportMessage,
    store as storeSupportMessage,
} from '@/actions/App/Http/Controllers/Dashboard/ClientSupportController';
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
    filters,
    messages,
    activeMessage,
}: {
    supportEmail: string | null;
    apps: Array<{ id: string; name: string }>;
    preselectedAppId: string;
    filters: { status: string };
    messages: SupportMessageListItem[];
    activeMessage: ActiveSupportMessage | null;
}) {
    const [copiedEmail, setCopiedEmail] = useState(false);
    const [liveEnabled, setLiveEnabled] = useState(true);

    const liveSync = useLiveSync({
        enabled: liveEnabled,
        tokenUrl: '/dashboard/realtime/token',
        channels: ['broadcast:support'],
        onlyProps: ['messages', 'activeMessage'],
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

    return (
        <>
            <Head title="Support & Messagerie — Espace Développeur Zenbase" />
            <div className="flex flex-1 flex-col gap-6 p-6">
                {/* Header */}
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <div>
                        <span className="text-xs font-semibold tracking-wider text-emerald-600 uppercase dark:text-emerald-400">
                            Support Client &amp; Messagerie Interne
                        </span>
                        <h1 className="mt-1 text-2xl font-bold tracking-tight">
                            Contacter l&apos;administrateur &amp; le support
                        </h1>
                        <p className="text-sm text-muted-foreground">
                            Proposez de nouvelles fonctionnalités, signalez un
                            bug ou échangez directement avec
                            l&apos;administrateur de la plateforme.
                        </p>
                    </div>

                    <div className="flex flex-wrap items-center gap-2">
                        <LiveStatusBadge
                            enabled={liveEnabled}
                            status={liveSync.status}
                            lastUpdatedAt={liveSync.lastUpdatedAt}
                            isReloading={liveSync.isReloading}
                            onToggle={() => setLiveEnabled((prev) => !prev)}
                        />
                        {supportEmail && (
                            <div className="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/30 px-3.5 py-2">
                                <Mail className="size-4 text-emerald-600 dark:text-emerald-400" />
                                <span className="font-mono text-xs font-medium">
                                    {supportEmail}
                                </span>
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="ghost"
                                    className="h-7 px-2 text-xs"
                                    onClick={handleCopySupportEmail}
                                >
                                    {copiedEmail ? (
                                        <Check className="size-3.5 text-emerald-500" />
                                    ) : (
                                        <Copy className="size-3.5" />
                                    )}
                                </Button>
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="secondary"
                                    className="h-7 px-2.5 text-xs"
                                    asChild
                                >
                                    <a
                                        href={`mailto:${supportEmail}?subject=${encodeURIComponent('[Zenbase] Demande de support')}`}
                                    >
                                        <ExternalLink className="mr-1.5 size-3" />
                                        Écrire par e-mail
                                    </a>
                                </Button>
                            </div>
                        )}
                    </div>
                </div>

                {/* New Message / Feature Request Form */}
                <Card>
                    <CardHeader>
                        <CardTitle className="flex items-center gap-2 text-base">
                            <Send className="size-4 text-emerald-600 dark:text-emerald-400" />
                            Nouveau message, rapport ou suggestion
                        </CardTitle>
                        <CardDescription>
                            Votre message est enregistré dans la messagerie
                            interne de l&apos;administrateur et peut également
                            être envoyé par e-mail.
                        </CardDescription>
                    </CardHeader>
                    <CardContent>
                        <form
                            onSubmit={handleCreateSubmit}
                            className="space-y-4"
                        >
                            <div className="grid gap-4 md:grid-cols-3">
                                <div className="space-y-1.5">
                                    <Label htmlFor="support-category">
                                        Catégorie
                                    </Label>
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
                                    <Label htmlFor="support-priority">
                                        Priorité
                                    </Label>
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
                                            <SelectItem value="low">
                                                Basse
                                            </SelectItem>
                                            <SelectItem value="normal">
                                                Normale
                                            </SelectItem>
                                            <SelectItem value="high">
                                                Haute
                                            </SelectItem>
                                        </SelectContent>
                                    </Select>
                                </div>

                                <div className="space-y-1.5">
                                    <Label htmlFor="support-app">
                                        Application concernée (optionnel)
                                    </Label>
                                    <Select
                                        value={
                                            createForm.data.app_id || '__none__'
                                        }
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
                                                <SelectItem
                                                    key={app.id}
                                                    value={app.id}
                                                >
                                                    {app.name}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                </div>
                            </div>

                            <div className="space-y-1.5">
                                <Label htmlFor="support-subject">Sujet</Label>
                                <Input
                                    id="support-subject"
                                    placeholder="Ex. : Ajouter un export CSV dans l'explorateur NoSQL"
                                    value={createForm.data.subject}
                                    onChange={(e) =>
                                        createForm.setData(
                                            'subject',
                                            e.target.value,
                                        )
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
                                    rows={4}
                                    placeholder="Décrivez votre besoin, le contexte, les étapes pour reproduire un bug ou votre suggestion..."
                                    value={createForm.data.body}
                                    onChange={(e) =>
                                        createForm.setData(
                                            'body',
                                            e.target.value,
                                        )
                                    }
                                    required
                                    className="w-full rounded-lg border border-input bg-transparent px-3 py-2 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50"
                                />
                                {createForm.errors.body && (
                                    <p className="text-xs text-red-500">
                                        {createForm.errors.body}
                                    </p>
                                )}
                            </div>

                            <div className="flex flex-wrap items-center justify-between gap-4 pt-1">
                                <label
                                    htmlFor="support-send-email"
                                    className={`flex items-center gap-2.5 text-xs ${
                                        supportEmail
                                            ? 'cursor-pointer'
                                            : 'cursor-not-allowed opacity-60'
                                    }`}
                                >
                                    <Checkbox
                                        id="support-send-email"
                                        disabled={!supportEmail}
                                        checked={
                                            Boolean(supportEmail) &&
                                            createForm.data.send_email
                                        }
                                        onCheckedChange={(val) =>
                                            createForm.setData(
                                                'send_email',
                                                val === true,
                                            )
                                        }
                                    />
                                    <span>
                                        {supportEmail ? (
                                            <>
                                                Envoyer également une copie par
                                                e-mail à{' '}
                                                <strong className="font-mono">
                                                    {supportEmail}
                                                </strong>
                                            </>
                                        ) : (
                                            "Aucune adresse e-mail de support n'est configurée par l'administrateur (envoi via messagerie interne uniquement)."
                                        )}
                                    </span>
                                </label>

                                <Button
                                    type="submit"
                                    disabled={createForm.processing}
                                >
                                    <Send className="mr-2 size-4" />
                                    {createForm.processing
                                        ? 'Envoi en cours...'
                                        : 'Envoyer le message'}
                                </Button>
                            </div>
                        </form>
                    </CardContent>
                </Card>

                {/* Conversations Split View */}
                <div className="grid gap-6 lg:grid-cols-12">
                    {/* Left: Messages List */}
                    <Card className="lg:col-span-5">
                        <CardHeader className="pb-3">
                            <div className="flex items-center justify-between gap-2">
                                <CardTitle className="flex items-center gap-2 text-base">
                                    <MessageSquare className="size-4 text-muted-foreground" />
                                    Mes messages ({messages.length})
                                </CardTitle>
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
                        </CardHeader>
                        <CardContent className="space-y-2">
                            {messages.length === 0 ? (
                                <div className="rounded-xl border border-dashed p-8 text-center text-xs text-muted-foreground">
                                    Vous n&apos;avez pas encore envoyé de
                                    message au support.
                                </div>
                            ) : (
                                <div className="max-h-[32rem] space-y-2 overflow-y-auto pr-1">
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
                                                className={`w-full rounded-xl border p-3.5 text-left transition ${
                                                    isActive
                                                        ? 'border-emerald-500/50 bg-emerald-500/5'
                                                        : 'border-border/60 hover:bg-muted/40'
                                                }`}
                                            >
                                                <div className="flex items-start justify-between gap-2">
                                                    <div className="flex min-w-0 items-center gap-2">
                                                        {msg.has_unread_reply && (
                                                            <span className="size-2 shrink-0 rounded-full bg-emerald-500" />
                                                        )}
                                                        <span className="truncate text-sm font-semibold">
                                                            {msg.subject}
                                                        </span>
                                                    </div>
                                                    <Badge
                                                        className={`shrink-0 text-[10px] ${statusInfo.className}`}
                                                    >
                                                        {statusInfo.label}
                                                    </Badge>
                                                </div>
                                                <p className="mt-1 line-clamp-2 text-xs text-muted-foreground">
                                                    {msg.body_preview}
                                                </p>
                                                <div className="mt-2 flex flex-wrap items-center justify-between gap-2 text-[11px] text-muted-foreground">
                                                    <span className="inline-flex items-center gap-1">
                                                        <catInfo.icon className="size-3" />
                                                        {catInfo.label}
                                                    </span>
                                                    <span>
                                                        {msg.replies_count}{' '}
                                                        réponse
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
                        </CardContent>
                    </Card>

                    {/* Right: Active Thread */}
                    <Card className="lg:col-span-7">
                        {!activeMessage ? (
                            <CardContent className="flex h-full min-h-72 items-center justify-center p-8 text-center text-sm text-muted-foreground">
                                Sélectionnez un message dans la liste pour
                                consulter l&apos;historique et les réponses de
                                l&apos;administrateur.
                            </CardContent>
                        ) : (
                            <>
                                <CardHeader className="border-b pb-4">
                                    <div className="flex flex-wrap items-start justify-between gap-3">
                                        <div className="space-y-1">
                                            <div className="flex flex-wrap items-center gap-2">
                                                <Badge
                                                    variant="outline"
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
                                                        {activeMessage.app_name}
                                                    </Badge>
                                                )}
                                                {activeMessage.sent_via_email && (
                                                    <Badge
                                                        variant="outline"
                                                        className="border-emerald-500/40 text-[11px] text-emerald-700 dark:text-emerald-300"
                                                    >
                                                        <Mail className="mr-1 size-3" />
                                                        Transmis par e-mail
                                                    </Badge>
                                                )}
                                            </div>
                                            <CardTitle className="text-lg">
                                                {activeMessage.subject}
                                            </CardTitle>
                                            <CardDescription className="text-xs">
                                                Envoyé le{' '}
                                                {formatDateTime(
                                                    activeMessage.created_at,
                                                )}
                                            </CardDescription>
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
                                </CardHeader>
                                <CardContent className="space-y-4 pt-4">
                                    {/* Original message */}
                                    <div className="rounded-xl border bg-muted/20 p-4 text-sm whitespace-pre-wrap">
                                        {activeMessage.body}
                                    </div>

                                    {/* Replies timeline */}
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
                                                        <p className="whitespace-pre-wrap">
                                                            {reply.body}
                                                        </p>
                                                    </div>
                                                ),
                                            )}
                                        </div>
                                    )}

                                    {/* Reply form */}
                                    <form
                                        onSubmit={handleReplySubmit}
                                        className="space-y-3 border-t pt-4"
                                    >
                                        <Label htmlFor="client-reply-body">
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
                                            className="w-full rounded-lg border border-input bg-transparent px-3 py-2 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50"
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
                                                disabled={replyForm.processing}
                                            >
                                                <Send className="mr-1.5 size-3.5" />
                                                {replyForm.processing
                                                    ? 'Envoi...'
                                                    : 'Répondre'}
                                            </Button>
                                        </div>
                                    </form>
                                </CardContent>
                            </>
                        )}
                    </Card>
                </div>
            </div>
        </>
    );
}

ClientSupportIndex.layout = {
    breadcrumbs: [
        { title: 'Mes Applications', href: '/dashboard' },
        { title: 'Support & Messages', href: '/dashboard/support' },
    ],
};
