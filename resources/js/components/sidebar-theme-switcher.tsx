import { Check, Monitor, Moon, Sun } from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import {
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
    useSidebar,
} from '@/components/ui/sidebar';
import type { Appearance } from '@/hooks/use-appearance';
import { useAppearance } from '@/hooks/use-appearance';
import { cn } from '@/lib/utils';

const THEME_MODES: ReadonlyArray<{
    value: Appearance;
    label: string;
    icon: LucideIcon;
}> = [
    { value: 'light', label: 'Clair', icon: Sun },
    { value: 'dark', label: 'Sombre', icon: Moon },
    { value: 'system', label: 'Système', icon: Monitor },
];

export function SidebarThemeSwitcher({ className }: { className?: string }) {
    const { appearance, updateAppearance } = useAppearance();
    const { state, isMobile } = useSidebar();
    const isCollapsed = state === 'collapsed' && !isMobile;

    const currentMode =
        THEME_MODES.find((mode) => mode.value === appearance) ?? THEME_MODES[2];
    const CurrentIcon = currentMode.icon;

    if (isCollapsed) {
        return (
            <SidebarMenu className={className}>
                <SidebarMenuItem>
                    <DropdownMenu>
                        <DropdownMenuTrigger asChild>
                            <SidebarMenuButton
                                className="cursor-pointer"
                                tooltip={{
                                    children: `Thème : ${currentMode.label}`,
                                }}
                                aria-label={`Changer le thème (${currentMode.label})`}
                            >
                                <CurrentIcon className="size-4" />
                                <span>Thème : {currentMode.label}</span>
                            </SidebarMenuButton>
                        </DropdownMenuTrigger>
                        <DropdownMenuContent
                            side="right"
                            align="end"
                            sideOffset={8}
                            className="w-40"
                        >
                            {THEME_MODES.map(({ value, label, icon: Icon }) => {
                                const isActive = appearance === value;

                                return (
                                    <DropdownMenuItem
                                        key={value}
                                        onSelect={() => updateAppearance(value)}
                                        className="flex cursor-pointer items-center justify-between gap-2"
                                    >
                                        <span className="flex items-center gap-2">
                                            <Icon className="size-3.5" />
                                            <span>{label}</span>
                                        </span>
                                        {isActive && (
                                            <Check className="size-3.5 text-emerald-600 dark:text-emerald-400" />
                                        )}
                                    </DropdownMenuItem>
                                );
                            })}
                        </DropdownMenuContent>
                    </DropdownMenu>
                </SidebarMenuItem>
            </SidebarMenu>
        );
    }

    return (
        <div
            role="radiogroup"
            aria-label="Sélecteur de thème"
            className={cn(
                'grid grid-cols-3 gap-0.5 rounded-lg bg-sidebar-accent/70 p-1',
                className,
            )}
        >
            {THEME_MODES.map(({ value, label, icon: Icon }) => {
                const isActive = appearance === value;

                return (
                    <button
                        key={value}
                        type="button"
                        role="radio"
                        aria-checked={isActive}
                        title={`Mode ${label}`}
                        onClick={() => updateAppearance(value)}
                        className={cn(
                            'flex cursor-pointer items-center justify-center gap-1 rounded-md px-2 py-1.5 text-[11px] font-medium transition-all',
                            isActive
                                ? 'bg-background text-foreground shadow-2xs ring-1 ring-border/60'
                                : 'text-sidebar-foreground/70 hover:text-sidebar-foreground',
                        )}
                    >
                        <Icon
                            className={cn(
                                'size-3.5 shrink-0',
                                isActive &&
                                    value === 'light' &&
                                    'text-amber-500',
                                isActive &&
                                    value === 'dark' &&
                                    'text-indigo-400',
                                isActive &&
                                    value === 'system' &&
                                    'text-emerald-500',
                            )}
                        />
                        <span className="truncate">{label}</span>
                    </button>
                );
            })}
        </div>
    );
}
