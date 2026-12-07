import { Link } from '@inertiajs/react';
import type { ReactNode } from 'react';
import { Badge } from '@/components/ui/badge';
import {
    SidebarGroup,
    SidebarGroupLabel,
    SidebarMenu,
    SidebarMenuBadge,
    SidebarMenuButton,
    SidebarMenuItem,
} from '@/components/ui/sidebar';
import { useCurrentUrl } from '@/hooks/use-current-url';
import type { NavItem } from '@/types';

export function NavMain({
    items,
    children,
}: {
    items: NavItem[];
    children?: ReactNode;
}) {
    const { isCurrentUrl } = useCurrentUrl();

    return (
        <SidebarGroup className="px-2 py-0">
            <SidebarGroupLabel>Platform</SidebarGroupLabel>
            <SidebarMenu>
                {items.map((item) => (
                    <SidebarMenuItem key={item.title}>
                        <SidebarMenuButton
                            asChild
                            isActive={isCurrentUrl(item.href)}
                            tooltip={{ children: item.title }}
                        >
                            <Link href={item.href} prefetch>
                                {item.icon && <item.icon />}
                                <span>{item.title}</span>
                            </Link>
                        </SidebarMenuButton>
                        {item.badge !== undefined && item.badge !== null && (
                            <SidebarMenuBadge>
                                <Badge
                                    variant="secondary"
                                    className="h-5 bg-emerald-500/15 px-1.5 font-mono text-[10px] text-emerald-700 dark:text-emerald-300"
                                >
                                    {item.badge}
                                </Badge>
                            </SidebarMenuBadge>
                        )}
                    </SidebarMenuItem>
                ))}
                {children}
            </SidebarMenu>
        </SidebarGroup>
    );
}
