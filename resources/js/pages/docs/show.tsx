import { Head, Link, router, usePage } from '@inertiajs/react';
import {
    ArrowLeft,
    Bell,
    BookOpen,
    ChevronDown,
    ChevronRight,
    Code2,
    Copy,
    Database,
    Eye,
    FileCode2,
    FileText,
    HardDrive,
    KeyRound,
    ListTree,
    Menu,
    Moon,
    Package,
    Radio,
    Rocket,
    ShieldAlert,
    Sparkles,
    Sun,
    Terminal,
    Zap,
} from 'lucide-react';
import { useEffect, useMemo, useRef, useState } from 'react';
import type { MouseEvent } from 'react';
import { show as showDocs } from '@/actions/App/Http/Controllers/DocsController';
import AppLogoIcon from '@/components/app-logo-icon';
import { PrismCodeBlock } from '@/components/prism-code-block';
import { Button } from '@/components/ui/button';
import {
    Collapsible,
    CollapsibleContent,
    CollapsibleTrigger,
} from '@/components/ui/collapsible';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetHeader,
    SheetTitle,
} from '@/components/ui/sheet';
import { useAppearance } from '@/hooks/use-appearance';
import Prism from '@/lib/prism';
import { dashboard, home, login } from '@/routes';
import type { Auth } from '@/types';

type DocFileItem = {
    path: string;
    title: string;
    nav_label: string;
    category: string;
    sdk_slug?: string | null;
    sdk_label?: string | null;
    filename: string;
    updated_at: string;
    parent_path?: string | null;
    sort_order?: number;
};

type DocTreeEntry = {
    doc: DocFileItem;
    children: DocFileItem[];
};

type DocHeading = {
    level: number;
    text: string;
    id: string;
};

function getDocHref(path: string): string {
    return showDocs.url({ query: { doc: path } });
}

function renderChildIcon(filename: string) {
    const lower = filename.toLowerCase();
    if (lower.includes('reference') || lower.includes('api')) {
        return <Code2 className="size-3.5 shrink-0" />;
    }
    if (lower.includes('getting-started') || lower.includes('quickstart')) {
        return <Rocket className="size-3.5 shrink-0" />;
    }
    if (lower.includes('database') || lower.includes('db')) {
        return <Database className="size-3.5 shrink-0" />;
    }
    if (lower.includes('auth')) {
        return <KeyRound className="size-3.5 shrink-0" />;
    }
    if (lower.includes('storage') || lower.includes('files')) {
        return <HardDrive className="size-3.5 shrink-0" />;
    }
    if (lower.includes('function')) {
        return <Zap className="size-3.5 shrink-0" />;
    }
    if (lower.includes('push')) {
        return <Bell className="size-3.5 shrink-0" />;
    }
    if (lower.includes('realtime')) {
        return <Radio className="size-3.5 shrink-0" />;
    }

    return <BookOpen className="size-3.5 shrink-0" />;
}

export default function DocsShow({
    documents,
    currentDoc,
    rawMarkdown,
    htmlContent,
    headings,
}: {
    documents: DocFileItem[];
    currentDoc: DocFileItem | null;
    rawMarkdown: string;
    htmlContent: string;
    headings: DocHeading[];
}) {
    const { auth } = usePage<{ auth: Auth }>().props;
    const user = auth?.user;
    const { resolvedAppearance, updateAppearance } = useAppearance();

    const [viewMode, setViewMode] = useState<'rendered' | 'raw'>('rendered');
    const [copied, setCopied] = useState(false);
    const [mobileNavOpen, setMobileNavOpen] = useState(false);
    const [mobileTocOpen, setMobileTocOpen] = useState(false);
    const [activeHeadingId, setActiveHeadingId] = useState<string | null>(
        () => headings[0]?.id ?? null,
    );
    const markdownContainerRef = useRef<HTMLDivElement | null>(null);

    const flatEntries = useMemo<DocTreeEntry[]>(() => {
        const childrenByParent: Record<string, DocFileItem[]> = {};
        const docPaths = new Set(documents.map((d) => d.path));

        for (const doc of documents) {
            if (doc.parent_path && docPaths.has(doc.parent_path)) {
                if (!childrenByParent[doc.parent_path]) {
                    childrenByParent[doc.parent_path] = [];
                }
                childrenByParent[doc.parent_path].push(doc);
            }
        }

        const entries: DocTreeEntry[] = [];
        for (const doc of documents) {
            if (doc.parent_path && docPaths.has(doc.parent_path)) {
                continue;
            }
            entries.push({
                doc,
                children: childrenByParent[doc.path] ?? [],
            });
        }

        return entries;
    }, [documents]);

    const [openSdkMenus, setOpenSdkMenus] = useState<Record<string, boolean>>(
        () => {
            if (!currentDoc) {
                return {};
            }
            const activeParent = currentDoc.parent_path ?? currentDoc.path;
            return activeParent ? { [activeParent]: true } : {};
        },
    );

    useEffect(() => {
        if (!currentDoc) {
            return;
        }
        const activeEntry = flatEntries.find(
            ({ doc, children }) =>
                children.length > 0 &&
                (doc.path === currentDoc.path ||
                    children.some((child) => child.path === currentDoc.path)),
        );
        if (activeEntry) {
            setOpenSdkMenus((prev) =>
                prev[activeEntry.doc.path]
                    ? prev
                    : { ...prev, [activeEntry.doc.path]: true },
            );
        }
    }, [currentDoc, flatEntries]);

    useEffect(() => {
        if (viewMode === 'rendered' && markdownContainerRef.current) {
            Prism.highlightAllUnder(markdownContainerRef.current);
        }
    }, [htmlContent, viewMode, resolvedAppearance]);

    useEffect(() => {
        if (headings.length === 0) {
            setActiveHeadingId(null);
            return;
        }

        const hashId = window.location.hash.replace(/^#/, '');
        if (hashId && headings.some((h) => h.id === hashId)) {
            setActiveHeadingId(hashId);
        } else {
            setActiveHeadingId(headings[0].id);
            window.scrollTo({ top: 0 });
        }
    }, [currentDoc?.path, headings]);

    useEffect(() => {
        if (viewMode !== 'rendered' || headings.length === 0) {
            return;
        }

        let rafId: number | null = null;

        const updateActiveHeading = () => {
            rafId = null;

            const elements = headings
                .map((h) => ({
                    id: h.id,
                    el: document.getElementById(h.id),
                }))
                .filter(
                    (item): item is { id: string; el: HTMLElement } =>
                        item.el !== null,
                );

            if (elements.length === 0) {
                return;
            }

            const isAtBottom =
                window.innerHeight + window.scrollY >=
                document.documentElement.scrollHeight - 24;

            if (isAtBottom) {
                setActiveHeadingId(elements[elements.length - 1].id);
                return;
            }

            const windowOffset = 120;
            let currentId = elements[0].id;
            for (const item of elements) {
                if (item.el.getBoundingClientRect().top <= windowOffset) {
                    currentId = item.id;
                } else {
                    break;
                }
            }

            setActiveHeadingId(currentId);
        };

        const handleScroll = () => {
            if (rafId !== null) {
                return;
            }
            rafId = window.requestAnimationFrame(updateActiveHeading);
        };

        updateActiveHeading();
        window.addEventListener('scroll', handleScroll, { passive: true });
        window.addEventListener('resize', handleScroll, { passive: true });

        return () => {
            window.removeEventListener('scroll', handleScroll);
            window.removeEventListener('resize', handleScroll);
            if (rafId !== null) {
                window.cancelAnimationFrame(rafId);
            }
        };
    }, [headings, viewMode, currentDoc?.path]);

    function handleCopyMarkdown() {
        void navigator.clipboard.writeText(rawMarkdown);
        setCopied(true);
        setTimeout(() => setCopied(false), 2000);
    }

    function handleContentClick(e: MouseEvent<HTMLDivElement>) {
        const target = (e.target as HTMLElement).closest('a');
        if (!target) {
            return;
        }
        const href = target.getAttribute('href');
        if (href && href.startsWith('/docs')) {
            e.preventDefault();
            router.visit(href, { preserveState: true });
        }
    }

    function handleHeadingClick(e: MouseEvent<HTMLAnchorElement>, id: string) {
        e.preventDefault();
        setActiveHeadingId(id);
        setMobileTocOpen(false);
        if (viewMode !== 'rendered') {
            setViewMode('rendered');
            setTimeout(() => {
                const el = document.getElementById(id);
                el?.scrollIntoView({ behavior: 'smooth', block: 'start' });
            }, 60);
            return;
        }
        const el = document.getElementById(id);
        if (el) {
            el.scrollIntoView({ behavior: 'smooth', block: 'start' });
            window.history.replaceState(null, '', `#${id}`);
        }
    }

    function renderNavigationList(onNavigate?: () => void) {
        return (
            <nav
                aria-label="Navigation de la documentation"
                className="space-y-1"
            >
                {flatEntries.map(({ doc, children }) => {
                    const isActive = currentDoc?.path === doc.path;
                    const hasActiveChild = children.some(
                        (child) => child.path === currentDoc?.path,
                    );
                    const hasSubsections = children.length > 0;
                    const label = doc.sdk_label ?? doc.nav_label ?? doc.title;

                    if (!hasSubsections) {
                        return (
                            <Link
                                key={doc.path}
                                href={getDocHref(doc.path)}
                                prefetch
                                preserveState
                                onClick={onNavigate}
                                className={`flex items-center gap-2 rounded-lg px-3 py-2 text-sm transition ${
                                    isActive
                                        ? 'bg-primary font-semibold text-primary-foreground shadow-xs'
                                        : 'text-zinc-700 hover:bg-muted hover:text-foreground dark:text-zinc-300'
                                }`}
                            >
                                {doc.path ===
                                'docs/guide-de-demarrage-rapide.md' ? (
                                    <Rocket className="size-3.5 shrink-0" />
                                ) : doc.sdk_slug ? (
                                    <Terminal className="size-3.5 shrink-0" />
                                ) : (
                                    <FileText className="size-3.5 shrink-0" />
                                )}
                                <span className="truncate">{label}</span>
                            </Link>
                        );
                    }

                    const isExpanded = Boolean(openSdkMenus[doc.path]);

                    return (
                        <Collapsible
                            key={doc.path}
                            open={isExpanded}
                            onOpenChange={(open) =>
                                setOpenSdkMenus((prev) => ({
                                    ...prev,
                                    [doc.path]: open,
                                }))
                            }
                            className="group/sdk space-y-1"
                        >
                            <CollapsibleTrigger asChild>
                                <button
                                    type="button"
                                    className={`flex w-full cursor-pointer items-center justify-between gap-2 rounded-lg px-3 py-2 text-left text-sm transition ${
                                        isActive || hasActiveChild
                                            ? 'bg-muted font-semibold text-foreground'
                                            : 'text-zinc-700 hover:bg-muted hover:text-foreground dark:text-zinc-300'
                                    }`}
                                >
                                    <span className="flex min-w-0 items-center gap-2">
                                        <Package className="size-3.5 shrink-0 text-emerald-600 dark:text-emerald-400" />
                                        <span className="truncate">
                                            SDK {label}
                                        </span>
                                    </span>
                                    <ChevronRight className="size-4 shrink-0 text-muted-foreground transition-transform duration-200 group-data-[state=open]/sdk:rotate-90" />
                                </button>
                            </CollapsibleTrigger>

                            <CollapsibleContent className="ml-4 space-y-1 border-l-2 border-emerald-500/30 pl-2.5">
                                <Link
                                    href={getDocHref(doc.path)}
                                    prefetch
                                    preserveState
                                    onClick={onNavigate}
                                    className={`flex items-center gap-2 rounded-lg px-2.5 py-1.5 text-xs transition ${
                                        isActive
                                            ? 'bg-primary font-semibold text-primary-foreground shadow-xs'
                                            : 'text-zinc-600 hover:bg-muted hover:text-foreground dark:text-zinc-400'
                                    }`}
                                >
                                    <Sparkles className="size-3.5 shrink-0" />
                                    <span className="truncate">
                                        {doc.nav_label || 'Introduction'}
                                    </span>
                                </Link>

                                {children.map((child) => {
                                    const isChildActive =
                                        currentDoc?.path === child.path;

                                    return (
                                        <Link
                                            key={child.path}
                                            href={getDocHref(child.path)}
                                            prefetch
                                            preserveState
                                            onClick={onNavigate}
                                            className={`flex items-center gap-2 rounded-lg px-2.5 py-1.5 text-xs transition ${
                                                isChildActive
                                                    ? 'bg-primary font-semibold text-primary-foreground shadow-xs'
                                                    : 'text-zinc-600 hover:bg-muted hover:text-foreground dark:text-zinc-400'
                                            }`}
                                        >
                                            {renderChildIcon(child.filename)}
                                            <span className="truncate">
                                                {child.nav_label || child.title}
                                            </span>
                                        </Link>
                                    );
                                })}
                            </CollapsibleContent>
                        </Collapsible>
                    );
                })}
            </nav>
        );
    }

    function renderTocList() {
        if (headings.length === 0) {
            return (
                <p className="text-xs text-muted-foreground">
                    Aucune sous-section détectée.
                </p>
            );
        }

        return (
            <ul className="space-y-1 border-l border-border text-xs">
                {headings.map((h, i) => {
                    const isHeadingActive = activeHeadingId === h.id;

                    return (
                        <li key={`${h.id}-${i}`}>
                            <a
                                href={`#${h.id}`}
                                aria-current={
                                    isHeadingActive ? 'location' : undefined
                                }
                                onClick={(e) => handleHeadingClick(e, h.id)}
                                className={`-ml-px block rounded-r-md border-l-2 py-1 pr-2 transition ${
                                    h.level === 3 ? 'pl-5' : 'pl-3'
                                } ${
                                    isHeadingActive
                                        ? 'border-emerald-600 bg-emerald-500/10 font-semibold text-emerald-700 dark:border-emerald-400 dark:bg-emerald-500/15 dark:text-emerald-300'
                                        : h.level === 3
                                          ? 'border-transparent text-muted-foreground hover:border-border hover:text-foreground'
                                          : 'border-transparent font-medium text-foreground/80 hover:border-border hover:text-foreground'
                                }`}
                            >
                                {h.text}
                            </a>
                        </li>
                    );
                })}
            </ul>
        );
    }

    return (
        <>
            <Head
                title={`${currentDoc?.title ?? 'Documentation SDK'} — Documentation Zenbase`}
            />
            <div className="flex min-h-screen flex-col bg-background text-foreground">
                {/* Sticky Top Navigation Bar */}
                <header className="sticky top-0 z-30 border-b border-border/70 bg-background/90 backdrop-blur">
                    <div className="mx-auto flex max-w-[1600px] items-center justify-between gap-3 px-4 py-3 sm:px-6">
                        <div className="flex min-w-0 items-center gap-2.5 sm:gap-4">
                            <Button
                                type="button"
                                size="icon"
                                variant="ghost"
                                className="size-9 shrink-0 lg:hidden"
                                onClick={() => setMobileNavOpen(true)}
                                aria-label="Ouvrir le menu de documentation"
                            >
                                <Menu className="size-5" />
                            </Button>

                            <Link
                                href={home()}
                                className="flex min-w-0 items-center gap-2.5"
                            >
                                <div className="flex size-8 shrink-0 items-center justify-center rounded-xl bg-[#081a14] text-emerald-500 ring-1 ring-emerald-500/25 ring-inset sm:size-9">
                                    <AppLogoIcon className="size-4 text-emerald-500 sm:size-5" />
                                </div>
                                <div className="flex min-w-0 items-center gap-2">
                                    <span className="truncate text-sm font-bold tracking-tight sm:text-base">
                                        Zenbase
                                    </span>
                                    <span className="hidden rounded-md bg-emerald-500/10 px-2 py-0.5 text-xs font-semibold text-emerald-700 sm:inline-block dark:text-emerald-300">
                                        Docs & SDKs
                                    </span>
                                </div>
                            </Link>

                            <span className="hidden text-zinc-300 md:inline dark:text-zinc-700">
                                |
                            </span>

                            <Link
                                href={home()}
                                className="hidden items-center gap-1.5 text-xs font-medium text-muted-foreground hover:text-foreground md:inline-flex"
                            >
                                <ArrowLeft className="size-3.5" />
                                Retour à l&apos;accueil
                            </Link>
                        </div>

                        <div className="flex shrink-0 items-center gap-2">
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
                                aria-label={
                                    resolvedAppearance === 'dark'
                                        ? 'Passer en mode clair'
                                        : 'Passer en mode sombre'
                                }
                            >
                                {resolvedAppearance === 'dark' ? (
                                    <Sun className="size-3.5 text-amber-400 sm:mr-1.5" />
                                ) : (
                                    <Moon className="size-3.5 text-zinc-600 sm:mr-1.5" />
                                )}
                                <span className="hidden sm:inline">
                                    {resolvedAppearance === 'dark'
                                        ? 'Mode Clair'
                                        : 'Mode Sombre'}
                                </span>
                            </Button>

                            {user ? (
                                user.is_admin ? (
                                    <Link
                                        href="/admin/dashboard"
                                        className="inline-flex items-center gap-1.5 rounded-lg bg-amber-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-amber-500 sm:px-3.5"
                                    >
                                        <ShieldAlert className="size-3.5" />
                                        <span className="hidden sm:inline">
                                            Administration
                                        </span>
                                    </Link>
                                ) : (
                                    <Link
                                        href={dashboard()}
                                        className="inline-flex items-center gap-1.5 rounded-lg bg-primary px-3 py-1.5 text-xs font-semibold text-primary-foreground hover:bg-primary/90 sm:px-3.5"
                                    >
                                        <Terminal className="size-3.5" />
                                        <span className="hidden sm:inline">
                                            Mon Dashboard
                                        </span>
                                    </Link>
                                )
                            ) : (
                                <Link
                                    href={login()}
                                    className="inline-flex items-center gap-1.5 rounded-lg bg-primary px-3 py-1.5 text-xs font-semibold text-primary-foreground hover:bg-primary/90 sm:px-3.5"
                                >
                                    Espace Développeur
                                </Link>
                            )}
                        </div>
                    </div>
                </header>

                {/* Mobile Navigation Drawer */}
                <Sheet open={mobileNavOpen} onOpenChange={setMobileNavOpen}>
                    <SheetContent
                        side="left"
                        className="w-[85vw] max-w-xs gap-0 p-0"
                    >
                        <SheetHeader className="border-b border-border/70 px-4 py-3.5">
                            <SheetTitle className="flex items-center gap-2 text-sm">
                                <BookOpen className="size-4 text-emerald-600" />
                                Documentation
                            </SheetTitle>
                            <SheetDescription className="text-xs">
                                Guides de la plateforme et SDKs Zenbase
                            </SheetDescription>
                        </SheetHeader>
                        <div className="flex-1 overflow-y-auto px-3 py-4">
                            {renderNavigationList(() =>
                                setMobileNavOpen(false),
                            )}
                        </div>
                    </SheetContent>
                </Sheet>

                {/* Main 3-Column Documentation Layout (Global Page Scroll) */}
                <div className="mx-auto grid w-full max-w-[1600px] flex-1 items-start gap-8 px-4 py-6 sm:px-6 lg:grid-cols-12 lg:py-8">
                    {/* Left Sidebar: Desktop Flat Navigation */}
                    <aside className="hidden lg:sticky lg:top-20 lg:col-span-3 lg:block lg:max-h-[calc(100svh-6rem)] lg:overflow-y-auto lg:border-r lg:border-border/60 lg:pr-4 xl:col-span-2">
                        {renderNavigationList()}
                    </aside>

                    {/* Center: Seamless Reading Area (No Card, No Background, Global Scroll) */}
                    <main className="min-w-0 lg:col-span-6 xl:col-span-8">
                        {/* Mobile Table of Contents Dropdown */}
                        {currentDoc &&
                            viewMode === 'rendered' &&
                            headings.length > 0 && (
                                <Collapsible
                                    open={mobileTocOpen}
                                    onOpenChange={setMobileTocOpen}
                                    className="mb-5 border-b border-border/60 pb-3 lg:hidden"
                                >
                                    <CollapsibleTrigger asChild>
                                        <button
                                            type="button"
                                            className="flex w-full items-center justify-between gap-2 py-1 text-left text-xs font-semibold tracking-wider text-muted-foreground uppercase"
                                        >
                                            <span className="flex items-center gap-2">
                                                <ListTree className="size-3.5 text-emerald-600" />
                                                Sur cette page
                                            </span>
                                            <ChevronDown
                                                className={`size-4 transition-transform duration-200 ${
                                                    mobileTocOpen
                                                        ? 'rotate-180'
                                                        : ''
                                                }`}
                                            />
                                        </button>
                                    </CollapsibleTrigger>
                                    <CollapsibleContent className="pt-2.5">
                                        {renderTocList()}
                                    </CollapsibleContent>
                                </Collapsible>
                            )}

                        {!currentDoc ? (
                            <div className="flex flex-col items-center justify-center py-16 text-center">
                                <BookOpen className="mx-auto size-10 text-muted-foreground" />
                                <p className="mt-3 text-sm text-muted-foreground">
                                    Aucun fichier Markdown (.md) trouvé dans{' '}
                                    <code>/docs</code> ou <code>/sdks</code>.
                                </p>
                            </div>
                        ) : (
                            <article className="mx-auto max-w-4xl">
                                {/* File Metadata Toolbar */}
                                <div className="mb-6 flex flex-wrap items-center justify-between gap-3 border-b border-border/60 pb-4">
                                    <div className="flex min-w-0 flex-wrap items-center gap-x-2 gap-y-1">
                                        <FileCode2 className="size-4 shrink-0 text-emerald-600" />
                                        <span className="truncate font-mono text-xs text-muted-foreground">
                                            {currentDoc.path}
                                        </span>
                                        <span className="text-xs text-muted-foreground/70">
                                            · Mis à jour :{' '}
                                            {currentDoc.updated_at}
                                        </span>
                                    </div>

                                    <div className="flex items-center gap-2">
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant={
                                                viewMode === 'rendered'
                                                    ? 'default'
                                                    : 'outline'
                                            }
                                            onClick={() =>
                                                setViewMode('rendered')
                                            }
                                        >
                                            <Eye className="mr-1.5 size-3.5" />
                                            Rendu
                                        </Button>
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant={
                                                viewMode === 'raw'
                                                    ? 'default'
                                                    : 'outline'
                                            }
                                            onClick={() => setViewMode('raw')}
                                        >
                                            <Code2 className="mr-1.5 size-3.5" />
                                            Source .md
                                        </Button>
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant="outline"
                                            onClick={handleCopyMarkdown}
                                        >
                                            <Copy className="mr-1.5 size-3.5" />
                                            {copied ? 'Copié !' : 'Copier'}
                                        </Button>
                                    </div>
                                </div>

                                {viewMode === 'raw' ? (
                                    <PrismCodeBlock
                                        code={rawMarkdown}
                                        language="markdown"
                                        title={currentDoc.path}
                                    />
                                ) : (
                                    <div
                                        ref={markdownContainerRef}
                                        onClick={handleContentClick}
                                        className="zenbase-markdown space-y-4 pb-12 text-sm leading-relaxed [&_a]:font-semibold [&_a]:text-emerald-600 [&_a]:underline [&_blockquote]:border-l-4 [&_blockquote]:border-emerald-500 [&_blockquote]:bg-emerald-500/5 [&_blockquote]:py-2 [&_blockquote]:pl-4 [&_code]:rounded [&_code]:bg-zinc-100 [&_code]:px-1.5 [&_code]:py-0.5 [&_code]:font-mono [&_code]:text-xs dark:[&_code]:bg-zinc-800 [&_h1]:mb-4 [&_h1]:text-2xl [&_h1]:font-extrabold [&_h1]:tracking-tight [&_h2]:mt-8 [&_h2]:mb-3 [&_h2]:scroll-mt-24 [&_h2]:border-b [&_h2]:pb-2 [&_h2]:text-lg [&_h2]:font-bold [&_h3]:mt-6 [&_h3]:mb-2 [&_h3]:scroll-mt-24 [&_h3]:text-base [&_h3]:font-semibold [&_hr]:my-6 [&_hr]:border-zinc-200 dark:[&_hr]:border-zinc-800 [&_li]:ml-5 [&_li]:list-disc [&_ol_li]:list-decimal [&_pre]:my-4 [&_pre]:overflow-x-auto [&_pre]:rounded-xl [&_pre]:border [&_pre]:border-zinc-300 [&_pre]:bg-[#FAFAF8] [&_pre]:p-4 [&_pre]:text-[#272822] dark:[&_pre]:border-zinc-800 dark:[&_pre]:bg-[#1E1F1C] dark:[&_pre]:text-[#F8F8F2] [&_pre_code]:bg-transparent [&_pre_code]:p-0 [&_table]:my-4 [&_table]:w-full [&_table]:border-collapse [&_table]:text-left [&_table]:text-xs [&_td]:border [&_td]:border-zinc-200 [&_td]:p-2.5 dark:[&_td]:border-zinc-800 [&_th]:border [&_th]:border-zinc-200 [&_th]:bg-zinc-100 [&_th]:p-2.5 [&_th]:font-semibold dark:[&_th]:border-zinc-800 dark:[&_th]:bg-zinc-800/60"
                                        dangerouslySetInnerHTML={{
                                            __html: htmlContent,
                                        }}
                                    />
                                )}
                            </article>
                        )}
                    </main>

                    {/* Right Sidebar: Desktop Table of Contents (Scrollspy) */}
                    <aside className="hidden lg:sticky lg:top-20 lg:col-span-3 lg:block lg:max-h-[calc(100svh-6rem)] lg:overflow-y-auto lg:border-l lg:border-border/60 lg:pl-4 xl:col-span-2">
                        <div className="mb-3 flex items-center gap-2 text-xs font-bold tracking-wider text-muted-foreground uppercase">
                            <BookOpen className="size-3.5 text-emerald-600" />
                            Sur cette page
                        </div>
                        {renderTocList()}
                    </aside>
                </div>
            </div>
        </>
    );
}
