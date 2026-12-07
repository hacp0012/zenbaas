import { Link, router } from '@inertiajs/react';
import {
    AlertTriangle,
    BookOpen,
    Check,
    Copy,
    ExternalLink,
    RefreshCw,
    Rocket,
} from 'lucide-react';
import { useCallback, useEffect, useRef, useState } from 'react';
import type { MouseEvent } from 'react';
import {
    quickStart as fetchQuickStartGuide,
    show as showDocs,
} from '@/actions/App/Http/Controllers/DocsController';
import { FloatingSidePanel } from '@/components/floating-side-panel';
import { Button } from '@/components/ui/button';
import { useAppearance } from '@/hooks/use-appearance';
import Prism from '@/lib/prism';

type QuickStartHeading = {
    level: number;
    text: string;
    id: string;
};

type QuickStartGuidePayload = {
    title: string;
    path: string;
    updated_at: string;
    rawMarkdown: string;
    htmlContent: string;
    headings: QuickStartHeading[];
};

const QUICK_START_DEFAULT_PATH = 'docs/guide-de-demarrage-rapide.md';

let cachedQuickStartGuide: QuickStartGuidePayload | null = null;

export function QuickStartGuidePanel({
    open,
    onOpenChange,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
}) {
    const { resolvedAppearance } = useAppearance();
    const [guide, setGuide] = useState<QuickStartGuidePayload | null>(
        cachedQuickStartGuide,
    );
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [copied, setCopied] = useState(false);
    const markdownContainerRef = useRef<HTMLDivElement | null>(null);

    const loadGuide = useCallback(async (force = false) => {
        if (!force && cachedQuickStartGuide !== null) {
            setGuide(cachedQuickStartGuide);
            setError(null);
            return;
        }

        setLoading(true);
        setError(null);

        try {
            const response = await fetch(fetchQuickStartGuide.url(), {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
            });

            if (!response.ok) {
                throw new Error(
                    `Impossible de charger le guide (HTTP ${response.status}).`,
                );
            }

            const payload = (await response.json()) as QuickStartGuidePayload;
            cachedQuickStartGuide = payload;
            setGuide(payload);
        } catch (err) {
            setError(
                err instanceof Error
                    ? err.message
                    : 'Impossible de charger le guide de démarrage.',
            );
        } finally {
            setLoading(false);
        }
    }, []);

    useEffect(() => {
        if (open && guide === null && !loading) {
            void loadGuide(false);
        }
    }, [open, guide, loading, loadGuide]);

    useEffect(() => {
        if (open && guide?.htmlContent && markdownContainerRef.current) {
            Prism.highlightAllUnder(markdownContainerRef.current);
        }
    }, [open, guide?.htmlContent, resolvedAppearance]);

    const scrollToSection = (headingId: string) => {
        const container = markdownContainerRef.current;
        if (!container) {
            return;
        }
        const target = container.querySelector<HTMLElement>(
            `[id="${CSS.escape(headingId)}"]`,
        );
        target?.scrollIntoView({ behavior: 'smooth', block: 'start' });
    };

    const handleContentClick = (event: MouseEvent<HTMLDivElement>) => {
        const anchor = (event.target as HTMLElement).closest('a');
        if (!anchor) {
            return;
        }
        const href = anchor.getAttribute('href');
        if (!href) {
            return;
        }
        if (href.startsWith('#')) {
            event.preventDefault();
            scrollToSection(href.slice(1));
            return;
        }
        if (href.startsWith('/docs')) {
            event.preventDefault();
            onOpenChange(false);
            router.visit(href);
        }
    };

    const handleCopyMarkdown = () => {
        if (!guide?.rawMarkdown) {
            return;
        }
        void navigator.clipboard.writeText(guide.rawMarkdown);
        setCopied(true);
        setTimeout(() => setCopied(false), 2000);
    };

    const fullDocUrl = showDocs.url({
        query: { doc: guide?.path ?? QUICK_START_DEFAULT_PATH },
    });

    return (
        <FloatingSidePanel
            open={open}
            onOpenChange={onOpenChange}
            storageKey="quick-start-guide"
            defaultWidth={680}
            minWidth={420}
            icon={<Rocket className="size-4" />}
            title={guide?.title ?? 'Guide de démarrage rapide'}
            headerClassName="bg-transparent px-4 py-2.5"
            contentClassName="px-4 py-2.5"
            footerClassName="bg-transparent px-4 py-2"
            footer={
                <>
                    {guide?.rawMarkdown && (
                        <Button
                            type="button"
                            size="sm"
                            variant="outline"
                            onClick={handleCopyMarkdown}
                        >
                            {copied ? (
                                <>
                                    <Check className="mr-1.5 size-3.5 text-emerald-600" />
                                    Markdown copié
                                </>
                            ) : (
                                <>
                                    <Copy className="mr-1.5 size-3.5" />
                                    Copier (.md)
                                </>
                            )}
                        </Button>
                    )}
                    <Button asChild size="sm" variant="outline">
                        <Link
                            href={fullDocUrl}
                            onClick={() => onOpenChange(false)}
                        >
                            <BookOpen className="mr-1.5 size-3.5" />
                            Ouvrir dans /docs
                            <ExternalLink className="ml-1.5 size-3" />
                        </Link>
                    </Button>
                    <Button
                        type="button"
                        size="sm"
                        onClick={() => onOpenChange(false)}
                    >
                        Fermer
                    </Button>
                </>
            }
        >
            {loading && !guide ? (
                <div className="animate-pulse space-y-2.5 py-1">
                    <div className="h-5 w-2/3 rounded bg-muted" />
                    <div className="space-y-1.5">
                        <div className="h-3.5 w-full rounded bg-muted" />
                        <div className="h-3.5 w-5/6 rounded bg-muted" />
                    </div>
                    <div className="h-24 w-full rounded-md bg-muted" />
                    <div className="h-4 w-1/2 rounded bg-muted" />
                    <div className="space-y-1.5">
                        <div className="h-3.5 w-full rounded bg-muted" />
                        <div className="h-3.5 w-4/5 rounded bg-muted" />
                    </div>
                </div>
            ) : error ? (
                <div className="flex flex-col items-start gap-2 py-2 text-sm">
                    <div className="flex items-center gap-2 font-medium text-amber-700 dark:text-amber-300">
                        <AlertTriangle className="size-4 shrink-0" />
                        <span>{error}</span>
                    </div>
                    <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        onClick={() => void loadGuide(true)}
                    >
                        <RefreshCw className="mr-1.5 size-3.5" />
                        Réessayer
                    </Button>
                </div>
            ) : guide ? (
                <div
                    ref={markdownContainerRef}
                    onClick={handleContentClick}
                    className="zenbase-markdown space-y-2 text-sm leading-snug [&_a]:font-semibold [&_a]:text-emerald-600 [&_a]:underline [&_blockquote]:my-1.5 [&_blockquote]:border-l-2 [&_blockquote]:border-emerald-500/70 [&_blockquote]:bg-transparent [&_blockquote]:py-0.5 [&_blockquote]:pl-3 [&_blockquote]:text-xs [&_blockquote]:text-muted-foreground [&_code]:rounded [&_code]:bg-zinc-100 [&_code]:px-1 [&_code]:py-0.5 [&_code]:font-mono [&_code]:text-xs dark:[&_code]:bg-zinc-800 [&_h1]:hidden [&_h2]:mt-4 [&_h2]:mb-1.5 [&_h2]:scroll-mt-3 [&_h2]:border-b [&_h2]:border-border/60 [&_h2]:pb-1 [&_h2]:text-[15px] [&_h2]:font-bold [&_h2:first-of-type]:mt-2 [&_h3]:mt-3 [&_h3]:mb-1 [&_h3]:scroll-mt-3 [&_h3]:text-sm [&_h3]:font-semibold [&_h4]:mt-2 [&_h4]:mb-1 [&_h4]:text-xs [&_h4]:font-semibold [&_h4]:text-muted-foreground [&_hr]:hidden [&_li]:ml-4 [&_li]:list-disc [&_ol]:space-y-1 [&_ol_li]:list-decimal [&_pre]:my-1.5 [&_pre]:overflow-x-auto [&_pre]:rounded-md [&_pre]:border-0 [&_pre]:bg-zinc-100/80 [&_pre]:px-3 [&_pre]:py-2.5 [&_pre]:text-xs [&_pre]:leading-snug [&_pre]:text-[#272822] dark:[&_pre]:bg-zinc-900/90 dark:[&_pre]:text-[#F8F8F2] [&_pre_code]:bg-transparent [&_pre_code]:p-0 [&_table]:my-2 [&_table]:w-full [&_table]:border-collapse [&_table]:text-left [&_table]:text-xs [&_td]:border-b [&_td]:border-border/60 [&_td]:px-2 [&_td]:py-1.5 [&_th]:border-b [&_th]:border-border [&_th]:bg-transparent [&_th]:px-2 [&_th]:py-1.5 [&_th]:font-semibold [&_ul]:space-y-1"
                    dangerouslySetInnerHTML={{ __html: guide.htmlContent }}
                />
            ) : null}
        </FloatingSidePanel>
    );
}
