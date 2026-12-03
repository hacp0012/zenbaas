import { Link } from '@inertiajs/react';
import { Moon, Sun } from 'lucide-react';
import type { ReactNode } from 'react';
import AppLogoIcon from '@/components/app-logo-icon';
import { Button } from '@/components/ui/button';
import { useAppearance } from '@/hooks/use-appearance';
import { cn } from '@/lib/utils';
import { home } from '@/routes';

export type EmptyLayoutProps = {
    children: ReactNode;
    centered?: boolean;
    showBrand?: boolean;
    showThemeToggle?: boolean;
    className?: string;
};

export default function EmptyLayout({
    children,
    centered = false,
    showBrand = false,
    showThemeToggle = false,
    className,
}: EmptyLayoutProps) {
    const { resolvedAppearance, updateAppearance } = useAppearance();

    if (!centered && !showBrand && !showThemeToggle) {
        return (
            <div
                className={cn(
                    'min-h-svh bg-sidebar text-foreground',
                    className,
                )}
            >
                {children}
            </div>
        );
    }

    return (
        <div
            className={cn(
                'relative flex min-h-svh flex-col bg-sidebar text-foreground',
                centered && 'items-center justify-center px-4 py-8',
                className,
            )}
        >
            {showThemeToggle && (
                <div className="absolute top-4 right-4 z-10">
                    <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        onClick={() =>
                            updateAppearance(
                                resolvedAppearance === 'dark'
                                    ? 'light'
                                    : 'dark',
                            )
                        }
                    >
                        {resolvedAppearance === 'dark' ? (
                            <Sun className="mr-1.5 size-3.5 text-amber-400" />
                        ) : (
                            <Moon className="mr-1.5 size-3.5 text-zinc-600" />
                        )}
                        {resolvedAppearance === 'dark' ? 'Clair' : 'Sombre'}
                    </Button>
                </div>
            )}

            {showBrand && (
                <Link
                    href={home()}
                    className="mb-6 flex shrink-0 items-center gap-2.5"
                >
                    <div className="flex size-10 items-center justify-center rounded-xl bg-[#081a14] text-emerald-500 ring-1 ring-emerald-500/25 ring-inset">
                        <AppLogoIcon className="size-6 text-emerald-500" />
                    </div>
                    <span className="text-xl font-bold tracking-tight">
                        Zenbase BaaS
                    </span>
                </Link>
            )}

            {children}
        </div>
    );
}
