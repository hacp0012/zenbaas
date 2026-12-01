import type { LucideIcon } from 'lucide-react';
import type { ReactNode } from 'react';
import { Badge } from '@/components/ui/badge';
import { Label } from '@/components/ui/label';
import { Switch } from '@/components/ui/switch';
import { cn } from '@/lib/utils';

type ServiceActivationToggleProps = {
    id: string;
    icon: LucideIcon;
    title: string;
    description: ReactNode;
    checked: boolean;
    savedChecked?: boolean;
    onCheckedChange: (checked: boolean) => void;
    disabled?: boolean;
    activeLabel?: string;
    inactiveLabel?: string;
    className?: string;
};

export function ServiceActivationToggle({
    id,
    icon: Icon,
    title,
    description,
    checked,
    savedChecked,
    onCheckedChange,
    disabled = false,
    activeLabel = 'Actif',
    inactiveLabel = 'Inactif',
    className,
}: ServiceActivationToggleProps) {
    const hasUnsavedChange =
        savedChecked !== undefined && savedChecked !== checked;

    return (
        <div
            data-state={checked ? 'checked' : 'unchecked'}
            className={cn(
                'relative flex flex-col gap-4 rounded-xl border-2 p-4 transition-all duration-200 sm:flex-row sm:items-center sm:justify-between',
                checked
                    ? 'border-emerald-500/45 bg-emerald-500/[0.06] shadow-xs dark:border-emerald-500/40 dark:bg-emerald-500/10'
                    : 'border-border bg-muted/40 dark:bg-muted/25',
                className,
            )}
        >
            <div className="flex items-start gap-3.5">
                <div
                    className={cn(
                        'mt-0.5 flex size-10 shrink-0 items-center justify-center rounded-lg ring-1 transition-colors duration-200',
                        checked
                            ? 'bg-emerald-500/15 text-emerald-600 ring-emerald-500/30 dark:text-emerald-400'
                            : 'bg-background text-muted-foreground ring-border',
                    )}
                >
                    <Icon className="size-5" />
                </div>

                <div className="min-w-0 space-y-1">
                    <div className="flex flex-wrap items-center gap-2">
                        <Label
                            htmlFor={id}
                            className="cursor-pointer text-sm font-semibold text-foreground sm:text-[15px]"
                        >
                            {title}
                        </Label>

                        <Badge
                            variant={checked ? 'default' : 'secondary'}
                            className={cn(
                                'gap-1.5 px-2 py-0.5 text-[11px] font-semibold',
                                checked
                                    ? 'bg-emerald-600/15 text-emerald-700 hover:bg-emerald-600/15 dark:bg-emerald-500/20 dark:text-emerald-300'
                                    : 'bg-muted text-muted-foreground hover:bg-muted',
                            )}
                        >
                            <span
                                className={cn(
                                    'size-1.5 rounded-full',
                                    checked
                                        ? 'bg-emerald-500'
                                        : 'bg-muted-foreground/60',
                                )}
                            />
                            {checked ? activeLabel : inactiveLabel}
                        </Badge>

                        {hasUnsavedChange && (
                            <Badge
                                variant="outline"
                                className="border-amber-500/40 bg-amber-500/10 text-[10px] font-medium text-amber-700 dark:text-amber-300"
                            >
                                Non enregistré
                            </Badge>
                        )}
                    </div>

                    <p className="text-xs leading-relaxed text-muted-foreground">
                        {description}
                    </p>
                </div>
            </div>

            <div className="flex items-center justify-between gap-3 border-t border-border/60 pt-3 sm:shrink-0 sm:justify-end sm:border-t-0 sm:pt-0">
                <span
                    className={cn(
                        'text-xs font-medium sm:hidden',
                        checked
                            ? 'text-emerald-700 dark:text-emerald-400'
                            : 'text-muted-foreground',
                    )}
                >
                    {checked ? 'Service activé' : 'Service désactivé'}
                </span>
                <Switch
                    id={id}
                    size="lg"
                    variant="emerald"
                    checked={checked}
                    disabled={disabled}
                    onCheckedChange={onCheckedChange}
                    aria-label={title}
                />
            </div>
        </div>
    );
}
