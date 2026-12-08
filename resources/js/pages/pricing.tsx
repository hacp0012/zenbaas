import { Head, Link, usePage } from '@inertiajs/react';
import {
    ArrowRight,
    Bell,
    Bot,
    Check,
    Cpu,
    Gauge,
    HardDrive,
    Layers,
    Mail,
    MessageSquare,
    Radio,
} from 'lucide-react';
import { PublicSiteShell } from '@/components/public-site-shell';
import { contact, dashboard, register } from '@/routes';
import type { Auth } from '@/types';

type PricingQuotas = {
    max_apps: number;
    max_storage_mb: number | null;
    max_upload_mb: number;
    max_functions_per_app: number | null;
    max_push_devices_per_app: number;
    max_realtime_connections_per_app: number;
    realtime_max_payload_kb: number;
    api_rate_limit: number;
    auth_rate_limit: number;
    functions_rate_limit: number;
    storage_rate_limit: number;
    mcp_rate_limit: number;
    function_mail_per_minute: number;
    user_expiration_days: number | null;
};

function formatStorageQuota(mb: number | null): string {
    if (mb === null) {
        return 'Illimité';
    }
    if (mb >= 1024 && mb % 1024 === 0) {
        return `${mb / 1024} Go`;
    }

    return `${mb.toLocaleString('fr-FR')} Mo`;
}

export default function Pricing({ quotas }: { quotas: PricingQuotas }) {
    const { auth } = usePage<{ auth: Auth }>().props;
    const user = auth?.user;

    const startHref = user
        ? user.is_admin
            ? '/admin/dashboard'
            : dashboard()
        : register();
    const startLabel = user
        ? user.is_admin
            ? 'Ouvrir l’espace Admin'
            : 'Accéder à mon Dashboard'
        : 'Démarrer gratuitement';

    const contactCustomUrl = contact.url({
        query: { subject: 'Demande de quotas personnalisés' },
    });

    const quotaItems = [
        {
            icon: HardDrive,
            label: 'Espace de stockage',
            value: `${formatStorageQuota(quotas.max_storage_mb)} inclus`,
            detail: `Stockage isolé par application, fichiers jusqu'à ${quotas.max_upload_mb.toLocaleString('fr-FR')} Mo par upload et optimisation d'images serveur (WebP, redimensionnement).`,
        },
        {
            icon: Cpu,
            label: 'Web Functions serverless',
            value:
                quotas.max_functions_per_app === null
                    ? 'Illimité par application'
                    : `${quotas.max_functions_per_app.toLocaleString('fr-FR')} fonction${quotas.max_functions_per_app > 1 ? 's' : ''} max par application`,
            detail: 'Exécution isolée PHP 8.5 & JavaScript / Node.js avec variables d’environnement chiffrées et IDE intégré.',
        },
        {
            icon: Bell,
            label: 'Notifications Web Push',
            value: `${quotas.max_push_devices_per_app.toLocaleString('fr-FR')} appareils max par application`,
            detail: 'Service Push souverain VAPID, topics, Store & Forward hors-ligne et clé serveur dédiée.',
        },
        {
            icon: Radio,
            label: 'Realtime (WebSocket & SSE)',
            value: `${quotas.max_realtime_connections_per_app.toLocaleString('fr-FR')} connexions simultanées par application`,
            detail: `Événements DB en direct, salons Presence & Broadcast (payload jusqu'à ${quotas.realtime_max_payload_kb} Ko).`,
        },
        {
            icon: Layers,
            label: 'Applications & Base NoSQL',
            value: `${quotas.max_apps.toLocaleString('fr-FR')} application${quotas.max_apps > 1 ? 's' : ''} isolée${quotas.max_apps > 1 ? 's' : ''} par compte`,
            detail: 'Base SQLite JSON1 isolée par application, schémas de validation, règles de sécurité RLS et Auth JWT/OTP.',
        },
        {
            icon: Gauge,
            label: 'Rate Limits par défaut',
            value: `API ${quotas.api_rate_limit}/min · MCP ${quotas.mcp_rate_limit}/min`,
            detail: `Auth ${quotas.auth_rate_limit}/min · Functions ${quotas.functions_rate_limit}/min · Storage ${quotas.storage_rate_limit}/min.`,
        },
        {
            icon: Mail,
            label: 'E-mails Functions & Validité',
            value: `${quotas.function_mail_per_minute} e-mails/min · ${quotas.user_expiration_days === null ? 'Compte sans expiration' : `Validité ${quotas.user_expiration_days} jours`}`,
            detail: 'Envoi d’e-mails depuis vos Web Functions et accès complet au tableau de bord.',
        },
        {
            icon: Bot,
            label: 'Serveur MCP & SDKs officiels',
            value: 'Inclus nativement',
            detail: 'Serveur MCP Streamable HTTP + OAuth 2.1, SDKs JS/TS & Dart/Flutter et Agent Skills.',
        },
    ];

    return (
        <>
            <Head title="Tarifs — Zenbase">
                <meta
                    head-key="description"
                    name="description"
                    content="Découvrez l'offre gratuite Zenbase (0 $) incluant base NoSQL SQLite isolée, stockage, Web Functions, Web Push, Realtime et serveur MCP."
                />
                <link rel="preconnect" href="https://fonts.googleapis.com" />
                <link
                    rel="preconnect"
                    href="https://fonts.gstatic.com"
                    crossOrigin="anonymous"
                />
                <link
                    href="https://fonts.googleapis.com/css2?family=Space+Grotesk:wght@600;700&family=Geist:wght@400;500;600&family=Geist+Mono:wght@500&display=swap"
                    rel="stylesheet"
                />
            </Head>

            <PublicSiteShell activePage="pricing">
                <section className="px-4 py-14 sm:px-6 sm:py-20">
                    <div className="mx-auto max-w-4xl">
                        {/* Header */}
                        <div className="mx-auto max-w-2xl text-center">
                            <h1 className="zb-headline-lg">
                                Lancez votre backend gratuitement
                            </h1>
                            <p className="zb-body-lg mt-3 text-[var(--zb-on-surface-variant)]">
                                Commencez immédiatement sans carte bancaire avec
                                tous les modules Zenbase préconfigurés et vos
                                ressources isolées dès la création du compte.
                            </p>
                        </div>

                        {/* Single Centered Pricing Card (Borderless, No Nested Cards) */}
                        <div className="mx-auto mt-10 max-w-2xl overflow-hidden rounded-2xl border-0 bg-[var(--zb-surface-lowest)] shadow-[var(--zb-shadow-lg)]">
                            {/* Top Emerald Accent Strip */}
                            <div className="h-1.5 w-full bg-gradient-to-r from-emerald-500 via-teal-500 to-emerald-600" />

                            <div className="p-6 sm:p-8">
                                <div className="flex flex-wrap items-start justify-between gap-4 pb-6">
                                    <div>
                                        <span className="zb-badge zb-badge--emerald zb-label-sm">
                                            Plan Gratuit · Par défaut
                                        </span>
                                        <h2 className="zb-headline-sm mt-2">
                                            Starter Zenbase
                                        </h2>
                                        <p className="zb-body-sm mt-1 text-[var(--zb-on-surface-variant)]">
                                            Attribué automatiquement à chaque
                                            nouveau compte développeur.
                                        </p>
                                    </div>

                                    <div className="text-left sm:text-right">
                                        <div className="flex items-baseline gap-1.5 sm:justify-end">
                                            <span
                                                className="font-bold tracking-tight"
                                                style={{
                                                    fontFamily:
                                                        'var(--zb-font-display)',
                                                    fontSize: '48px',
                                                    lineHeight: '52px',
                                                }}
                                            >
                                                0 $
                                            </span>
                                            <span className="zb-body-sm text-[var(--zb-on-surface-variant)]">
                                                / Gratuit
                                            </span>
                                        </div>
                                        <p className="zb-body-sm mt-1 text-emerald-600 dark:text-emerald-400">
                                            Sans carte bancaire
                                        </p>
                                    </div>
                                </div>

                                {/* Primary Action */}
                                <div className="mt-6 flex flex-col gap-3 sm:flex-row">
                                    <Link
                                        href={startHref}
                                        className="zb-btn-primary zb-label-lg flex-1"
                                    >
                                        <span>{startLabel}</span>
                                        <ArrowRight className="size-4" />
                                    </Link>
                                    <Link
                                        href="/docs?doc=docs%2Fguide-de-demarrage-rapide.md"
                                        className="zb-btn-secondary zb-label-lg"
                                    >
                                        Guide de démarrage
                                    </Link>
                                </div>

                                {/* Default Quotas & Included Resources List */}
                                <div className="mt-8">
                                    <p className="text-xs font-semibold tracking-wider text-[var(--zb-on-surface-variant)] uppercase">
                                        Quotas et capacités inclus par défaut
                                    </p>

                                    <ul className="mt-4 space-y-4">
                                        {quotaItems.map((item) => {
                                            const Icon = item.icon;

                                            return (
                                                <li
                                                    key={item.label}
                                                    className="flex items-start gap-3"
                                                >
                                                    <span className="mt-0.5 flex size-5 shrink-0 items-center justify-center rounded-full bg-emerald-500/15 text-emerald-600 dark:text-emerald-400">
                                                        <Check className="size-3" />
                                                    </span>
                                                    <div className="min-w-0 flex-1">
                                                        <div className="flex flex-wrap items-center justify-between gap-x-3 gap-y-1">
                                                            <span className="inline-flex items-center gap-1.5 text-sm font-semibold text-[var(--zb-on-surface)]">
                                                                <Icon className="size-3.5 text-emerald-600 dark:text-emerald-400" />
                                                                {item.label}
                                                            </span>
                                                            <span
                                                                className="text-xs font-semibold text-emerald-700 dark:text-emerald-400"
                                                                style={{
                                                                    fontFamily:
                                                                        'var(--zb-font-code)',
                                                                }}
                                                            >
                                                                {item.value}
                                                            </span>
                                                        </div>
                                                        <p className="mt-0.5 text-xs leading-relaxed text-[var(--zb-on-surface-variant)]">
                                                            {item.detail}
                                                        </p>
                                                    </div>
                                                </li>
                                            );
                                        })}
                                    </ul>
                                </div>
                            </div>
                        </div>

                        {/* Explanatory Note on Free Model & Fair-Use Quotas */}
                        <div className="mx-auto mt-8 max-w-2xl rounded-2xl border-0 bg-[var(--zb-surface-low)] p-6 text-center sm:flex sm:items-center sm:justify-between sm:gap-6 sm:text-left">
                            <div className="space-y-1.5">
                                <h3 className="zb-title-md text-[var(--zb-on-surface)]">
                                    Zenbase est fondamentalement gratuit
                                </h3>
                                <p className="zb-body-sm text-[var(--zb-on-surface-variant)]">
                                    Les quotas par défaut sont uniquement mis en
                                    place à titre préventif afin de protéger
                                    l&apos;infrastructure et d&apos;éviter toute
                                    utilisation abusive des ressources serveur (
                                    <em>fair use</em>). Si vous avez besoin
                                    d&apos;un espace de stockage plus important
                                    ou de limites plus élevées (applications,
                                    Web Functions, Web Push, Realtime), vous
                                    pouvez en faire la{' '}
                                    <strong className="font-semibold text-[var(--zb-on-surface)]">
                                        demande gratuitement
                                    </strong>{' '}
                                    en contactant directement notre équipe.
                                </p>
                            </div>
                            <div className="mt-4 shrink-0 sm:mt-0">
                                <Link
                                    href={contactCustomUrl}
                                    className="zb-btn-primary zb-label-md"
                                >
                                    <MessageSquare className="size-4" />
                                    <span>Contacter le support</span>
                                </Link>
                            </div>
                        </div>
                    </div>
                </section>
            </PublicSiteShell>
        </>
    );
}
