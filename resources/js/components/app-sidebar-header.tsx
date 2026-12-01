import type { ReactNode } from 'react';
import { Breadcrumbs } from '@/components/breadcrumbs';
import { SidebarTrigger } from '@/components/ui/sidebar';
import type { BreadcrumbItem as BreadcrumbItemType } from '@/types';

export function AppSidebarHeader({
    breadcrumbs = [],
    rightContent,
}: {
    breadcrumbs?: BreadcrumbItemType[];
    rightContent?: ReactNode;
}) {
    return (
        <header className="flex h-14 shrink-0 items-center justify-between gap-3 rounded-t-[inherit] px-6 transition-[width,height] ease-linear group-has-data-[collapsible=icon]/sidebar-wrapper:h-12 md:px-5">
            <div className="flex min-w-0 items-center gap-2">
                <SidebarTrigger className="-ml-1 shrink-0" />
                <Breadcrumbs breadcrumbs={breadcrumbs} />
            </div>
            {rightContent && (
                <div className="flex shrink-0 items-center gap-2">
                    {rightContent}
                </div>
            )}
        </header>
    );
}
