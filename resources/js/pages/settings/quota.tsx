import { Head, Link, usePage } from '@inertiajs/react';
import {
    CalendarClock,
    HardDrive,
    Infinity as InfinityIcon,
    Layers,
    LifeBuoy,
    ShieldCheck,
    Smartphone,
} from 'lucide-react';
import Heading from '@/components/heading';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import type { Auth } from '@/types';

type PageProps = {
    auth: Auth;
};

function formatBytes(bytes: number): string {
    if (!bytes || bytes <= 0) {
        return '0 B';
    }
    const k = 1024;
    const sizes = ['B', 'KB', 'MB', 'GB'];
    const i = Math.min(
        Math.floor(Math.log(bytes) / Math.log(k)),
        sizes.length - 1,
    );

    return `${parseFloat((bytes / Math.pow(k, i)).toFixed(2))} ${sizes[i]}`;
}

function formatStorageMb(mb: number | null | undefined): string {
    if (mb === null || mb === undefined) {
        return 'Illimité';
    }
    if (mb >= 1024 && mb % 1024 === 0) {
        return `${mb / 1024} Go`;
    }

    return `${mb} Mo`;
}

export default function AccountQuota() {
    const { auth } = usePage<PageProps>().props;
    const user = auth.user;

    const appsCount = user.apps_count ?? 0;
    const maxApps = user.max_apps ?? 1;
    const appsPct = Math.min(
        100,
        Math.round((appsCount / Math.max(1, maxApps)) * 100),
    );

    const usedBytes = user.used_storage_bytes ?? 0;
    const maxStorageMb = user.max_storage_mb ?? null;
    const maxStorageBytes =
        maxStorageMb !== null ? maxStorageMb * 1024 * 1024 : null;
    const storagePct =
        maxStorageBytes !== null && maxStorageBytes > 0
            ? Math.min(100, Math.round((usedBytes / maxStorageBytes) * 100))
            : null;

    const maxConnectionsPerApp = user.max_connections_per_app ?? 100;

    return (
        <>
            <Head title="Quotas & Validité du compte" />

            <h1 className="sr-only">
                Quota d&apos;applications &amp; Validité du compte Zenbase
            </h1>

            <div className="space-y-6">
                <Heading
                    variant="small"
                    title="Quota d'applications & Validité du compte Zenbase"
                    description="Limites et paramètres de ressources définis par l'administrateur de la plateforme pour votre compte développeur."
                />

                {user.is_admin ? (
                    <div className="flex items-start gap-3 rounded-xl border bg-muted/30 p-5 text-sm">
                        <ShieldCheck className="mt-0.5 size-5 shrink-0 text-amber-500" />
                        <div className="space-y-1">
                            <p className="font-semibold">
                                Compte Super-Administrateur
                            </p>
                            <p className="text-xs text-muted-foreground">
                                Les comptes administrateurs supervisent
                                l&apos;ensemble de la plateforme et ne sont pas
                                soumis aux quotas clients individuels. Gérez les
                                valeurs par défaut depuis{' '}
                                <Link
                                    href="/admin/settings/configs"
                                    className="font-medium text-foreground underline underline-offset-4"
                                >
                                    Admin → Configs par défaut
                                </Link>
                                .
                            </p>
                        </div>
                    </div>
                ) : (
                    <>
                        <div className="grid gap-4 sm:grid-cols-2">
                            {/* Applications Quota */}
                            <div className="rounded-xl border bg-background p-4">
                                <div className="flex items-center justify-between text-xs text-muted-foreground">
                                    <span className="flex items-center gap-1.5 font-medium">
                                        <Layers className="size-4 text-emerald-600" />
                                        Nombre maximal d&apos;applications
                                    </span>
                                    <Badge
                                        variant="secondary"
                                        className="font-mono text-xs"
                                    >
                                        {appsCount} / {maxApps}
                                    </Badge>
                                </div>
                                <p className="mt-2 font-mono text-lg font-bold">
                                    {maxApps} application(s) max
                                </p>
                                <div className="mt-2 h-1.5 w-full overflow-hidden rounded-full bg-muted">
                                    <div
                                        className={`h-full rounded-full ${
                                            appsPct >= 100
                                                ? 'bg-amber-500'
                                                : 'bg-emerald-500'
                                        }`}
                                        style={{ width: `${appsPct}%` }}
                                    />
                                </div>
                                <p className="mt-2 text-xs text-muted-foreground">
                                    Vous utilisez actuellement {appsCount} sur{' '}
                                    {maxApps} application(s) autorisée(s).
                                </p>
                            </div>

                            {/* Account Expiration */}
                            <div className="rounded-xl border bg-background p-4">
                                <div className="flex items-center justify-between text-xs text-muted-foreground">
                                    <span className="flex items-center gap-1.5 font-medium">
                                        <CalendarClock className="size-4 text-amber-500" />
                                        Date d&apos;expiration du compte
                                    </span>
                                    <Badge
                                        variant="secondary"
                                        className="bg-emerald-500/10 text-emerald-700 dark:text-emerald-300"
                                    >
                                        {user.expires_at
                                            ? 'Planifiée'
                                            : 'Illimitée'}
                                    </Badge>
                                </div>
                                <p className="mt-2 flex items-center gap-1.5 font-mono text-lg font-bold">
                                    {user.expires_at ? (
                                        new Date(
                                            user.expires_at,
                                        ).toLocaleDateString('fr-FR', {
                                            day: '2-digit',
                                            month: 'long',
                                            year: 'numeric',
                                        })
                                    ) : (
                                        <>
                                            <InfinityIcon className="size-5 text-emerald-600" />
                                            <span>Infini</span>
                                        </>
                                    )}
                                </p>
                                <p className="mt-2 text-xs text-muted-foreground">
                                    {user.expires_at
                                        ? "Contactez l'administrateur avant cette échéance pour prolonger votre accès."
                                        : "Votre compte ne possède aucune date limite d'expiration."}
                                </p>
                            </div>

                            {/* Storage Quota */}
                            <div className="rounded-xl border bg-background p-4">
                                <div className="flex items-center justify-between text-xs text-muted-foreground">
                                    <span className="flex items-center gap-1.5 font-medium">
                                        <HardDrive className="size-4 text-blue-500" />
                                        Stockage cumulé (Storage)
                                    </span>
                                    <Badge
                                        variant="secondary"
                                        className="font-mono text-xs"
                                    >
                                        {formatBytes(usedBytes)} /{' '}
                                        {formatStorageMb(maxStorageMb)}
                                    </Badge>
                                </div>
                                <p className="mt-2 font-mono text-lg font-bold">
                                    {formatStorageMb(maxStorageMb)}
                                </p>
                                {storagePct !== null && (
                                    <div className="mt-2 h-1.5 w-full overflow-hidden rounded-full bg-muted">
                                        <div
                                            className={`h-full rounded-full ${
                                                storagePct >= 90
                                                    ? 'bg-red-500'
                                                    : 'bg-blue-500'
                                            }`}
                                            style={{ width: `${storagePct}%` }}
                                        />
                                    </div>
                                )}
                                <p className="mt-2 text-xs text-muted-foreground">
                                    Espace total cumulé de fichiers stockés sur
                                    l&apos;ensemble de vos applications.
                                </p>
                            </div>

                            {/* Simultaneous Connections Quota */}
                            <div className="rounded-xl border bg-background p-4">
                                <div className="flex items-center justify-between text-xs text-muted-foreground">
                                    <span className="flex items-center gap-1.5 font-medium">
                                        <Smartphone className="size-4 text-purple-500" />
                                        Connexions simultanées / app
                                    </span>
                                    <Badge
                                        variant="secondary"
                                        className="font-mono text-xs"
                                    >
                                        WS &amp; SSE
                                    </Badge>
                                </div>
                                <p className="mt-2 font-mono text-lg font-bold">
                                    {maxConnectionsPerApp.toLocaleString(
                                        'fr-FR',
                                    )}{' '}
                                    appareil(s) max
                                </p>
                                <p className="mt-2 text-xs text-muted-foreground">
                                    Plafond d&apos;appareils connectés en
                                    simultané (Realtime &amp; Push live) par
                                    application.
                                </p>
                            </div>
                        </div>

                        <div className="flex flex-wrap items-center justify-between gap-3 rounded-xl border bg-muted/30 p-4">
                            <div className="space-y-0.5">
                                <p className="text-xs font-semibold">
                                    Besoin de plus de ressources ?
                                </p>
                                <p className="text-xs text-muted-foreground">
                                    Contactez l&apos;équipe
                                    d&apos;administration pour ajuster votre
                                    quota d&apos;applications, de stockage ou de
                                    connexions simultanées.
                                </p>
                            </div>
                            <Button asChild size="sm" variant="outline">
                                <Link href="/dashboard/support">
                                    <LifeBuoy className="mr-1.5 size-3.5" />
                                    Contacter le support
                                </Link>
                            </Button>
                        </div>
                    </>
                )}
            </div>
        </>
    );
}

AccountQuota.layout = {
    breadcrumbs: [
        {
            title: 'Quotas & Validité',
            href: '/settings/quota',
        },
    ],
};
