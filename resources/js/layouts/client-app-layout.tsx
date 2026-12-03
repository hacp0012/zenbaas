import { Link, usePage } from '@inertiajs/react';
import { AppContent } from '@/components/app-content';
import { AppShell } from '@/components/app-shell';
import { AppSidebarHeader } from '@/components/app-sidebar-header';
import { ClientAppSidebar } from '@/components/client-app-sidebar';
import { DesktopTabletGate } from '@/components/desktop-tablet-gate';
import type { AppLayoutProps, ZenbaseApp } from '@/types';

export default function ClientAppLayout({
    children,
    breadcrumbs = [],
    fixedViewport = false,
}: AppLayoutProps & { app?: ZenbaseApp; fixedViewport?: boolean }) {
    const { app } = usePage<{
        app?: ZenbaseApp;
    }>().props;

    return (
        <DesktopTabletGate>
            <AppShell variant="sidebar">
                <ClientAppSidebar />
                <AppContent variant="sidebar" className="min-w-0">
                    <AppSidebarHeader
                        breadcrumbs={breadcrumbs}
                        rightContent={
                            app ? (
                                <Link
                                    href={`/dashboard/apps/${app.id}`}
                                    title={
                                        app.description
                                            ? `${app.name} — ${app.description} (app_${app.id}.sqlite)`
                                            : `${app.name} (app_${app.id}.sqlite)`
                                    }
                                    className="inline-flex items-center gap-2.5 rounded-lg px-2 py-1 transition hover:bg-muted/60"
                                >
                                    <span className="max-w-[200px] truncate text-base font-bold tracking-tight text-foreground sm:max-w-[280px] sm:text-lg">
                                        {app.name}
                                    </span>
                                    <span className="inline-flex shrink-0 items-center gap-1.5 rounded-full bg-emerald-500/15 px-2.5 py-0.5 text-[11px] font-medium text-emerald-700 dark:text-emerald-300">
                                        <span className="size-1.5 rounded-full bg-emerald-500" />
                                        Active
                                    </span>
                                </Link>
                            ) : undefined
                        }
                    />

                    <div
                        scroll-region=""
                        className={`flex min-h-0 flex-1 flex-col overflow-x-clip overflow-y-auto ${
                            fixedViewport ? 'lg:overflow-hidden' : ''
                        }`}
                    >
                        <div
                            className={`flex flex-1 flex-col gap-6 p-6 ${
                                fixedViewport
                                    ? 'lg:min-h-0 lg:overflow-hidden'
                                    : ''
                            }`}
                        >
                            {children}
                        </div>
                    </div>
                </AppContent>
            </AppShell>
        </DesktopTabletGate>
    );
}
