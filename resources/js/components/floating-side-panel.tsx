import { GripVertical, Maximize2, Minimize2, X } from 'lucide-react';
import { useCallback, useEffect, useRef, useState } from 'react';
import type { PointerEvent as ReactPointerEvent, ReactNode } from 'react';
import { createPortal } from 'react-dom';
import { Button } from '@/components/ui/button';
import { cn } from '@/lib/utils';

type FloatingSidePanelProps = {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    title: ReactNode;
    description?: ReactNode;
    icon?: ReactNode;
    badge?: ReactNode;
    headerExtra?: ReactNode;
    footer?: ReactNode;
    children: ReactNode;
    defaultWidth?: number;
    minWidth?: number;
    maxWidthRatio?: number;
    storageKey?: string;
    showBackdrop?: boolean;
    closeOnBackdropClick?: boolean;
    className?: string;
    headerClassName?: string;
    contentClassName?: string;
    footerClassName?: string;
};

const STORAGE_PREFIX = 'zenbase:floating-side-panel-width:';

function clampWidth(
    value: number,
    minWidth: number,
    maxWidthRatio: number,
): number {
    if (typeof window === 'undefined') {
        return Math.max(minWidth, value);
    }
    const maxPx = Math.max(
        minWidth + 80,
        Math.floor(window.innerWidth * maxWidthRatio),
    );
    return Math.min(maxPx, Math.max(minWidth, Math.round(value)));
}

export function FloatingSidePanel({
    open,
    onOpenChange,
    title,
    description,
    icon,
    badge,
    headerExtra,
    footer,
    children,
    defaultWidth = 580,
    minWidth = 380,
    maxWidthRatio = 0.85,
    storageKey = 'default',
    showBackdrop = true,
    closeOnBackdropClick = true,
    className,
    headerClassName,
    contentClassName,
    footerClassName,
}: FloatingSidePanelProps) {
    const [width, setWidth] = useState<number>(() => {
        if (typeof window === 'undefined') {
            return defaultWidth;
        }
        try {
            const stored = window.localStorage.getItem(
                `${STORAGE_PREFIX}${storageKey}`,
            );
            if (stored) {
                const parsed = Number(stored);
                if (!Number.isNaN(parsed) && parsed >= minWidth) {
                    return clampWidth(parsed, minWidth, maxWidthRatio);
                }
            }
        } catch {
            // Ignore localStorage access errors
        }
        return clampWidth(defaultWidth, minWidth, maxWidthRatio);
    });

    const [isDragging, setIsDragging] = useState(false);
    const [isExpanded, setIsExpanded] = useState(false);
    const previousWidthRef = useRef<number>(defaultWidth);
    const dragStartXRef = useRef<number>(0);
    const dragStartWidthRef = useRef<number>(width);

    const persistWidth = useCallback(
        (nextWidth: number) => {
            try {
                window.localStorage.setItem(
                    `${STORAGE_PREFIX}${storageKey}`,
                    String(nextWidth),
                );
            } catch {
                // Ignore localStorage write errors
            }
        },
        [storageKey],
    );

    // Clamp width on viewport resize
    useEffect(() => {
        if (!open) {
            return;
        }
        const handleResize = () => {
            setWidth((prev) => clampWidth(prev, minWidth, maxWidthRatio));
        };
        window.addEventListener('resize', handleResize);
        return () => window.removeEventListener('resize', handleResize);
    }, [open, minWidth, maxWidthRatio]);

    // Close on Escape key
    useEffect(() => {
        if (!open) {
            return;
        }
        const handleKeyDown = (event: KeyboardEvent) => {
            if (event.key === 'Escape') {
                onOpenChange(false);
            }
        };
        window.addEventListener('keydown', handleKeyDown);
        return () => window.removeEventListener('keydown', handleKeyDown);
    }, [open, onOpenChange]);

    // Drag-to-resize handlers
    useEffect(() => {
        if (!isDragging) {
            return;
        }

        const previousUserSelect = document.body.style.userSelect;
        const previousCursor = document.body.style.cursor;
        document.body.style.userSelect = 'none';
        document.body.style.cursor = 'col-resize';

        const handlePointerMove = (event: PointerEvent) => {
            const deltaX = dragStartXRef.current - event.clientX;
            const nextWidth = clampWidth(
                dragStartWidthRef.current + deltaX,
                minWidth,
                maxWidthRatio,
            );
            setWidth(nextWidth);
            setIsExpanded(false);
        };

        const handlePointerUp = () => {
            setIsDragging(false);
            setWidth((current) => {
                persistWidth(current);
                return current;
            });
        };

        window.addEventListener('pointermove', handlePointerMove);
        window.addEventListener('pointerup', handlePointerUp);

        return () => {
            document.body.style.userSelect = previousUserSelect;
            document.body.style.cursor = previousCursor;
            window.removeEventListener('pointermove', handlePointerMove);
            window.removeEventListener('pointerup', handlePointerUp);
        };
    }, [isDragging, minWidth, maxWidthRatio, persistWidth]);

    const handleResizePointerDown = (
        event: ReactPointerEvent<HTMLDivElement>,
    ) => {
        event.preventDefault();
        dragStartXRef.current = event.clientX;
        dragStartWidthRef.current = width;
        setIsDragging(true);
    };

    const handleResetWidth = () => {
        const nextWidth = clampWidth(defaultWidth, minWidth, maxWidthRatio);
        setWidth(nextWidth);
        setIsExpanded(false);
        persistWidth(nextWidth);
    };

    const handleToggleExpand = () => {
        if (typeof window === 'undefined') {
            return;
        }
        if (isExpanded) {
            const restored = clampWidth(
                previousWidthRef.current,
                minWidth,
                maxWidthRatio,
            );
            setWidth(restored);
            setIsExpanded(false);
            persistWidth(restored);
        } else {
            previousWidthRef.current = width;
            const expanded = clampWidth(
                Math.floor(window.innerWidth * maxWidthRatio),
                minWidth,
                maxWidthRatio,
            );
            setWidth(expanded);
            setIsExpanded(true);
        }
    };

    if (!open || typeof document === 'undefined') {
        return null;
    }

    return createPortal(
        <div
            data-slot="floating-side-panel-root"
            className="pointer-events-none fixed inset-0 z-50"
        >
            {showBackdrop && (
                <div
                    aria-hidden="true"
                    onClick={() => {
                        if (closeOnBackdropClick) {
                            onOpenChange(false);
                        }
                    }}
                    className="pointer-events-auto fixed inset-0 bg-black/25 backdrop-blur-[1px] transition-opacity duration-200 dark:bg-black/45"
                />
            )}

            <aside
                role="dialog"
                aria-modal={showBackdrop}
                data-slot="floating-side-panel"
                style={{
                    width: `min(calc(100vw - 1rem), ${width}px)`,
                }}
                className={cn(
                    'pointer-events-auto fixed inset-y-2 right-2 flex flex-col overflow-hidden rounded-2xl border border-border/80 bg-background/98 shadow-2xl ring-1 ring-black/5 backdrop-blur-md sm:inset-y-3 sm:right-3 dark:ring-white/10',
                    !isDragging &&
                        'animate-in duration-200 fade-in-0 slide-in-from-right-6',
                    className,
                )}
            >
                {/* Interactive left-edge resize handle */}
                <div
                    role="separator"
                    aria-orientation="vertical"
                    aria-label="Redimensionner le panneau latéral"
                    title="Glisser pour redimensionner · Double-clic pour réinitialiser"
                    onPointerDown={handleResizePointerDown}
                    onDoubleClick={handleResetWidth}
                    className={cn(
                        'group absolute inset-y-0 left-0 z-20 hidden w-3 -translate-x-1 cursor-col-resize items-center justify-center sm:flex',
                        isDragging && 'bg-emerald-500/10',
                    )}
                >
                    <div
                        className={cn(
                            'h-full w-0.5 transition-colors duration-150',
                            isDragging
                                ? 'bg-emerald-500'
                                : 'bg-transparent group-hover:bg-emerald-500/60',
                        )}
                    />
                    <div
                        className={cn(
                            'absolute left-0.5 flex h-10 w-3.5 items-center justify-center rounded-full border bg-background/95 text-muted-foreground shadow-xs transition-all duration-150',
                            isDragging
                                ? 'scale-105 border-emerald-500/60 text-emerald-600 dark:text-emerald-400'
                                : 'opacity-65 group-hover:border-emerald-500/40 group-hover:text-foreground group-hover:opacity-100',
                        )}
                    >
                        <GripVertical className="size-3" />
                    </div>
                </div>

                {/* Sticky Header */}
                <div
                    className={cn(
                        'shrink-0 border-b bg-muted/20 px-5 pt-4 pb-3.5',
                        headerClassName,
                    )}
                >
                    <div className="flex items-start justify-between gap-3">
                        <div className="flex min-w-0 items-start gap-2.5">
                            {icon && (
                                <div className="mt-0.5 flex size-8 shrink-0 items-center justify-center rounded-lg border bg-background text-emerald-600 shadow-2xs dark:text-emerald-400">
                                    {icon}
                                </div>
                            )}
                            <div className="min-w-0 space-y-0.5">
                                <div className="flex flex-wrap items-center gap-2">
                                    <h2 className="truncate text-sm font-semibold text-foreground sm:text-base">
                                        {title}
                                    </h2>
                                    {badge}
                                </div>
                                {description && (
                                    <p className="text-xs leading-relaxed text-muted-foreground">
                                        {description}
                                    </p>
                                )}
                            </div>
                        </div>

                        <div className="flex shrink-0 items-center gap-1">
                            <Button
                                type="button"
                                size="icon"
                                variant="ghost"
                                className="hidden size-7 text-muted-foreground hover:text-foreground sm:inline-flex"
                                onClick={handleToggleExpand}
                                title={
                                    isExpanded
                                        ? 'Restaurer la largeur'
                                        : 'Élargir le panneau'
                                }
                            >
                                {isExpanded ? (
                                    <Minimize2 className="size-3.5" />
                                ) : (
                                    <Maximize2 className="size-3.5" />
                                )}
                            </Button>
                            <Button
                                type="button"
                                size="icon"
                                variant="ghost"
                                className="size-7 text-muted-foreground hover:text-foreground"
                                onClick={() => onOpenChange(false)}
                                title="Fermer (Échap)"
                            >
                                <X className="size-4" />
                                <span className="sr-only">Fermer</span>
                            </Button>
                        </div>
                    </div>

                    {headerExtra && <div className="mt-3">{headerExtra}</div>}
                </div>

                {/* Scrollable Body */}
                <div
                    className={cn(
                        'flex-1 overflow-y-auto px-5 py-4',
                        contentClassName,
                    )}
                >
                    {children}
                </div>

                {/* Optional Sticky Footer */}
                {footer && (
                    <div
                        className={cn(
                            'flex shrink-0 flex-wrap items-center justify-end gap-2 border-t bg-muted/20 px-5 py-3',
                            footerClassName,
                        )}
                    >
                        {footer}
                    </div>
                )}
            </aside>
        </div>,
        document.body,
    );
}
