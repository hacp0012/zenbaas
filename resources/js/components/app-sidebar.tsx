import { Link, usePage } from '@inertiajs/react';
import {
    Activity,
    BookOpen,
    Check,
    ChevronRight,
    Database,
    Globe,
    HardDrive,
    Inbox,
    Layers,
    MessageSquare,
    Rocket,
    ScrollText,
    Settings,
    ShieldAlert,
    SlidersHorizontal,
    Users,
} from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { useEffect, useState } from 'react';
import AppLogo from '@/components/app-logo';
import { NavFooter } from '@/components/nav-footer';
import { NavMain } from '@/components/nav-main';
import { NavUser } from '@/components/nav-user';
import { QuickStartGuidePanel } from '@/components/quick-start-guide-panel';
import { SidebarThemeSwitcher } from '@/components/sidebar-theme-switcher';
import {
    Collapsible,
    CollapsibleContent,
    CollapsibleTrigger,
} from '@/components/ui/collapsible';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import {
    Sidebar,
    SidebarContent,
    SidebarFooter,
    SidebarGroup,
    SidebarGroupLabel,
    SidebarHeader,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
    SidebarMenuSub,
    SidebarMenuSubButton,
    SidebarMenuSubItem,
    useSidebar,
} from '@/components/ui/sidebar';
import { cn } from '@/lib/utils';
import { dashboard, home } from '@/routes';
import type { Auth, NavItem } from '@/types';

type AdminGroup = {
    key: string;
    title: string;
    icon: LucideIcon;
    isActive: boolean;
    items: Array<{
        title: string;
        href: string;
        icon: LucideIcon;
        isActive: boolean;
    }>;
};

export function AppSidebar() {
    const page = usePage<{
        auth: Auth;
        support?: { email: string | null; unread_count: number };
    }>();
    const isAdmin = Boolean(page.props.auth?.user?.is_admin);
    const unreadSupportCount = Number(page.props.support?.unread_count ?? 0);
    const currentUrl = page.url;
    const { state, isMobile } = useSidebar();
    const isCollapsed = state === 'collapsed' && !isMobile;

    const isSettingsActive = currentUrl.startsWith('/admin/settings');
    const isDiagnosticActive = currentUrl.startsWith('/admin/diagnostic');

    const [openGroups, setOpenGroups] = useState<Record<string, boolean>>({
        settings: isSettingsActive,
        diagnostic: isDiagnosticActive,
    });
    const [quickStartOpen, setQuickStartOpen] = useState(false);

    useEffect(() => {
        if (isSettingsActive) {
            setOpenGroups((prev) =>
                prev.settings ? prev : { ...prev, settings: true },
            );
        }
    }, [isSettingsActive]);

    useEffect(() => {
        if (isDiagnosticActive) {
            setOpenGroups((prev) =>
                prev.diagnostic ? prev : { ...prev, diagnostic: true },
            );
        }
    }, [isDiagnosticActive]);

    const mainNavItems: NavItem[] = isAdmin
        ? [
              {
                  title: 'Supervision Admin',
                  href: '/admin/dashboard',
                  icon: ShieldAlert,
              },
              {
                  title: 'Gestion des Clients',
                  href: '/admin/users',
                  icon: Users,
              },
              {
                  title: 'Messagerie Support',
                  href: '/admin/support',
                  icon: Inbox,
                  badge: unreadSupportCount > 0 ? unreadSupportCount : null,
              },
          ]
        : [
              {
                  title: 'Mes Applications',
                  href: dashboard(),
                  icon: Database,
              },
              {
                  title: 'Support & Messages',
                  href: '/dashboard/support',
                  icon: MessageSquare,
                  badge: unreadSupportCount > 0 ? unreadSupportCount : null,
              },
          ];

    const adminGroups: AdminGroup[] = [
        {
            key: 'settings',
            title: 'Settings',
            icon: Settings,
            isActive: isSettingsActive,
            items: [
                {
                    title: 'Configs',
                    href: '/admin/settings/configs',
                    icon: SlidersHorizontal,
                    isActive: currentUrl.startsWith('/admin/settings/configs'),
                },
                {
                    title: 'Storage',
                    href: '/admin/settings/storage',
                    icon: HardDrive,
                    isActive: currentUrl.startsWith('/admin/settings/storage'),
                },
            ],
        },
        {
            key: 'diagnostic',
            title: 'Diagnostic',
            icon: Activity,
            isActive: isDiagnosticActive,
            items: [
                {
                    title: 'App List',
                    href: '/admin/diagnostic/apps',
                    icon: Layers,
                    isActive: currentUrl.startsWith('/admin/diagnostic/apps'),
                },
                {
                    title: 'Logs',
                    href: '/admin/diagnostic/logs',
                    icon: ScrollText,
                    isActive: currentUrl.startsWith('/admin/diagnostic/logs'),
                },
            ],
        },
    ];

    const footerNavItems: NavItem[] = [
        {
            title: 'Documentation SDK (/docs)',
            href: '/docs',
            icon: BookOpen,
        },
        {
            title: 'Accueil Public Zenbase',
            href: home(),
            icon: Globe,
        },
    ];

    return (
        <Sidebar collapsible="icon" variant="inset">
            <SidebarHeader>
                <SidebarMenu>
                    <SidebarMenuItem>
                        <SidebarMenuButton size="lg" asChild>
                            <Link
                                href={
                                    isAdmin ? '/admin/dashboard' : dashboard()
                                }
                                prefetch
                            >
                                <AppLogo />
                            </Link>
                        </SidebarMenuButton>
                    </SidebarMenuItem>
                </SidebarMenu>
            </SidebarHeader>

            <SidebarContent>
                <NavMain items={mainNavItems}>
                    {!isAdmin && (
                        <SidebarMenuItem>
                            <SidebarMenuButton
                                type="button"
                                className="cursor-pointer"
                                tooltip={{ children: 'Guide de démarrage' }}
                                onClick={() => setQuickStartOpen(true)}
                            >
                                <Rocket className="size-4 text-emerald-600 dark:text-emerald-400" />
                                <span>Guide de démarrage</span>
                            </SidebarMenuButton>
                        </SidebarMenuItem>
                    )}
                </NavMain>

                {isAdmin && (
                    <SidebarGroup className="px-2 py-0">
                        <SidebarGroupLabel>Système</SidebarGroupLabel>
                        <SidebarMenu>
                            {adminGroups.map((group) => {
                                if (isCollapsed) {
                                    return (
                                        <SidebarMenuItem key={group.key}>
                                            <DropdownMenu>
                                                <DropdownMenuTrigger asChild>
                                                    <SidebarMenuButton
                                                        isActive={
                                                            group.isActive
                                                        }
                                                        className="cursor-pointer"
                                                        tooltip={{
                                                            children:
                                                                group.title,
                                                        }}
                                                        aria-label={group.title}
                                                    >
                                                        <group.icon className="size-4" />
                                                        <span>
                                                            {group.title}
                                                        </span>
                                                    </SidebarMenuButton>
                                                </DropdownMenuTrigger>
                                                <DropdownMenuContent
                                                    side="right"
                                                    align="start"
                                                    sideOffset={8}
                                                    className="min-w-52"
                                                >
                                                    <DropdownMenuLabel className="px-2 py-1 text-xs font-medium text-muted-foreground">
                                                        {group.title}
                                                    </DropdownMenuLabel>
                                                    <DropdownMenuSeparator />
                                                    {group.items.map((item) => (
                                                        <DropdownMenuItem
                                                            key={item.href}
                                                            asChild
                                                            className={cn(
                                                                'cursor-pointer',
                                                                item.isActive &&
                                                                    'bg-accent font-medium text-accent-foreground',
                                                            )}
                                                        >
                                                            <Link
                                                                href={item.href}
                                                                prefetch
                                                                className="flex w-full items-center justify-between gap-2"
                                                            >
                                                                <span className="flex min-w-0 items-center gap-2">
                                                                    <item.icon className="size-3.5 shrink-0" />
                                                                    <span className="truncate">
                                                                        {
                                                                            item.title
                                                                        }
                                                                    </span>
                                                                </span>
                                                                {item.isActive && (
                                                                    <Check className="size-3.5 shrink-0 text-emerald-600 dark:text-emerald-400" />
                                                                )}
                                                            </Link>
                                                        </DropdownMenuItem>
                                                    ))}
                                                </DropdownMenuContent>
                                            </DropdownMenu>
                                        </SidebarMenuItem>
                                    );
                                }

                                const isOpen = Boolean(openGroups[group.key]);

                                return (
                                    <Collapsible
                                        key={group.key}
                                        asChild
                                        open={isOpen}
                                        onOpenChange={(open) =>
                                            setOpenGroups((prev) => ({
                                                ...prev,
                                                [group.key]: open,
                                            }))
                                        }
                                        className="group/collapsible"
                                    >
                                        <SidebarMenuItem>
                                            <CollapsibleTrigger asChild>
                                                <SidebarMenuButton
                                                    isActive={group.isActive}
                                                    tooltip={{
                                                        children: group.title,
                                                    }}
                                                >
                                                    <group.icon className="size-4" />
                                                    <span>{group.title}</span>
                                                    <ChevronRight className="ml-auto size-4 transition-transform duration-200 group-data-[state=open]/collapsible:rotate-90" />
                                                </SidebarMenuButton>
                                            </CollapsibleTrigger>
                                            <CollapsibleContent>
                                                <SidebarMenuSub>
                                                    {group.items.map((item) => (
                                                        <SidebarMenuSubItem
                                                            key={item.href}
                                                        >
                                                            <SidebarMenuSubButton
                                                                asChild
                                                                isActive={
                                                                    item.isActive
                                                                }
                                                            >
                                                                <Link
                                                                    href={
                                                                        item.href
                                                                    }
                                                                    prefetch
                                                                >
                                                                    <item.icon className="size-3.5" />
                                                                    <span>
                                                                        {
                                                                            item.title
                                                                        }
                                                                    </span>
                                                                </Link>
                                                            </SidebarMenuSubButton>
                                                        </SidebarMenuSubItem>
                                                    ))}
                                                </SidebarMenuSub>
                                            </CollapsibleContent>
                                        </SidebarMenuItem>
                                    </Collapsible>
                                );
                            })}
                        </SidebarMenu>
                    </SidebarGroup>
                )}
            </SidebarContent>

            <SidebarFooter>
                <NavFooter items={footerNavItems} className="mt-auto" />
                <SidebarThemeSwitcher />
                <NavUser />
            </SidebarFooter>

            {!isAdmin && (
                <QuickStartGuidePanel
                    open={quickStartOpen}
                    onOpenChange={setQuickStartOpen}
                />
            )}
        </Sidebar>
    );
}
