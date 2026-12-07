import { Head, router, useForm } from '@inertiajs/react';
import {
    Calendar,
    Check,
    CheckSquare,
    ChevronLeft,
    ChevronRight,
    Copy,
    Download,
    ExternalLink,
    Eye,
    FileCode2,
    FileSpreadsheet,
    FileText,
    Film,
    Folder,
    FolderOpen,
    HardDrive,
    Image as ImageIcon,
    Info,
    LayoutGrid,
    List,
    Music,
    Search,
    SlidersHorizontal,
    Sparkles,
    Square,
    Trash2,
    Upload,
    ZoomIn,
    ZoomOut,
} from 'lucide-react';
import { useEffect, useState } from 'react';
import type { FormEvent } from 'react';
import { toast } from 'sonner';
import { ConfirmActionDialog } from '@/components/confirm-action-dialog';
import { PrismCodeBlock } from '@/components/prism-code-block';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import type { ZenbaseApp, ZenbaseFile } from '@/types';

type PaginatedFiles = {
    items: ZenbaseFile[];
    total: number;
    page: number;
    per_page: number;
    last_page: number;
};

type StorageStats = {
    total_files: number;
    total_bytes: number;
    images_count: number;
};

type StorageQuota = {
    app_bytes: number;
    app_files_count: number;
    user_used_bytes: number;
    max_storage_mb: number | null;
    max_storage_bytes: number | null;
    remaining_bytes: number | null;
    max_upload_mb?: number;
    max_upload_bytes?: number;
};

type StorageFilters = {
    search: string;
    folder: string;
    mime: string;
    sort: string;
    direction: 'asc' | 'desc';
    per_page: number;
};

type StorageImageOptimization = {
    capabilities: {
        enabled: boolean;
        available: boolean;
        driver: string | null;
        supports_webp: boolean;
        max_dimension: number;
        max_source_pixels: number;
        default_quality: number;
        max_variants_per_file: number;
        rate_limit_per_minute: number;
    };
    settings: {
        enabled: boolean;
        default_quality: number;
        default_format: 'auto' | 'webp' | 'jpeg' | 'png' | 'original';
        max_dimension: number;
    };
    cache: {
        variants_count: number;
        cache_bytes: number;
    };
};

const TRANSFORMABLE_IMAGE_MIMES = new Set([
    'image/jpeg',
    'image/jpg',
    'image/png',
    'image/webp',
    'image/gif',
]);

const GRID_THUMBNAIL_WIDTH = 480;
const GRID_THUMBNAIL_HEIGHT = 256;
const GRID_THUMBNAIL_MAX_QUALITY = 75;

function formatBytes(bytes: number): string {
    if (!bytes || bytes <= 0) {
        return '0 B';
    }
    const k = 1024;
    const sizes = ['B', 'KB', 'MB', 'GB'];
    const i = Math.floor(Math.log(bytes) / Math.log(k));

    return `${parseFloat((bytes / Math.pow(k, i)).toFixed(2))} ${sizes[i]}`;
}

function formatDateTime(iso: string | null | undefined): string {
    if (!iso) {
        return '—';
    }
    const d = new Date(iso);
    if (Number.isNaN(d.getTime())) {
        return '—';
    }

    return d.toLocaleString('fr-FR', {
        dateStyle: 'short',
        timeStyle: 'short',
    });
}

function formatDateLong(iso: string | null | undefined): string {
    if (!iso) {
        return '—';
    }
    const d = new Date(iso);
    if (Number.isNaN(d.getTime())) {
        return '—';
    }

    return d.toLocaleString('fr-FR', {
        dateStyle: 'full',
        timeStyle: 'medium',
    });
}

function getFileCategoryLabel(
    category: 'image' | 'pdf' | 'video' | 'audio' | 'code' | 'other',
): string {
    switch (category) {
        case 'image':
            return 'Image';
        case 'pdf':
            return 'Document PDF';
        case 'video':
            return 'Vidéo';
        case 'audio':
            return 'Audio';
        case 'code':
            return 'Code / Texte';
        default:
            return 'Fichier binaire';
    }
}

function getFileCategory(
    file: ZenbaseFile,
): 'image' | 'pdf' | 'video' | 'audio' | 'code' | 'other' {
    const mime = (file.mime_type || '').toLowerCase();
    const ext = (file.original_name.split('.').pop() || '').toLowerCase();

    if (mime.startsWith('image/')) {
        return 'image';
    }
    if (mime === 'application/pdf' || ext === 'pdf') {
        return 'pdf';
    }
    if (mime.startsWith('video/')) {
        return 'video';
    }
    if (mime.startsWith('audio/')) {
        return 'audio';
    }
    const binaryExtensions = [
        'zip',
        'rar',
        '7z',
        'tar',
        'gz',
        'exe',
        'dll',
        'bin',
        'iso',
        'dmg',
        'doc',
        'docx',
        'xls',
        'xlsx',
        'ppt',
        'pptx',
        'sqlite',
        'db',
    ];

    if (binaryExtensions.includes(ext)) {
        return 'other';
    }

    if (
        [
            'json',
            'js',
            'ts',
            'tsx',
            'jsx',
            'php',
            'md',
            'txt',
            'csv',
            'html',
            'css',
            'sql',
            'yml',
            'yaml',
            'xml',
            'env',
            'log',
        ].includes(ext) ||
        mime === 'application/json' ||
        mime === 'application/javascript' ||
        mime === 'application/xml' ||
        mime.startsWith('text/')
    ) {
        return 'code';
    }

    return 'other';
}

export default function ClientAppStorage({
    app,
    paginatedFiles,
    allFolders = ['/'],
    storageStats,
    storageQuota,
    imageOptimization,
    storageFilters,
}: {
    app: ZenbaseApp;
    paginatedFiles?: PaginatedFiles;
    allFolders?: string[];
    storageStats?: StorageStats;
    storageQuota?: StorageQuota;
    imageOptimization?: StorageImageOptimization;
    storageFilters?: StorageFilters;
}) {
    const files: ZenbaseFile[] = paginatedFiles?.items ?? app.files ?? [];
    const totalFilesCount =
        paginatedFiles?.total ?? storageStats?.total_files ?? files.length;

    const [viewMode, setViewMode] = useState<'grid' | 'table'>('table');
    const [searchInput, setSearchInput] = useState(
        storageFilters?.search ?? '',
    );
    const [activeFolder, setActiveFolder] = useState(
        storageFilters?.folder ?? 'all',
    );
    const [activeMime, setActiveMime] = useState(storageFilters?.mime ?? 'all');
    const [sortBy, setSortBy] = useState(storageFilters?.sort ?? 'created_at');
    const [direction, setDirection] = useState<'asc' | 'desc'>(
        storageFilters?.direction ?? 'desc',
    );
    const [perPage, setPerPage] = useState<number>(
        storageFilters?.per_page ?? 24,
    );

    const [selectedIds, setSelectedIds] = useState<string[]>([]);
    const [fileToDelete, setFileToDelete] = useState<ZenbaseFile | null>(null);
    const [confirmBulkDeleteOpen, setConfirmBulkDeleteOpen] = useState(false);

    // Upload Modal
    const [uploadModalOpen, setUploadModalOpen] = useState(false);
    const uploadForm = useForm<{
        files: File[];
        folder: string;
    }>({
        files: [],
        folder: activeFolder !== 'all' ? activeFolder : '/uploads',
    });

    // Rich File Preview & File Details Modals
    const [previewFile, setPreviewFile] = useState<ZenbaseFile | null>(null);
    const [detailsFile, setDetailsFile] = useState<ZenbaseFile | null>(null);
    const [previewTextContent, setPreviewTextContent] = useState<string | null>(
        null,
    );
    const [previewLoading, setPreviewLoading] = useState(false);
    const [imageZoomed, setImageZoomed] = useState(false);
    const [copiedValue, setCopiedValue] = useState<string | null>(null);
    const [purgingCache, setPurgingCache] = useState(false);

    // Image Optimization URL Builder (inside Image Preview Modal)
    const [imgOptOpen, setImgOptOpen] = useState(false);
    const [imgWidth, setImgWidth] = useState('');
    const [imgHeight, setImgHeight] = useState('');
    const [imgScale, setImgScale] = useState('');
    const [imgFit, setImgFit] = useState<
        'inside' | 'cover' | 'contain' | 'fill'
    >('inside');
    const [imgQuality, setImgQuality] = useState(
        String(imageOptimization?.settings.default_quality ?? 80),
    );
    const [imgFormat, setImgFormat] = useState<
        'auto' | 'webp' | 'jpeg' | 'png' | 'original'
    >('auto');

    useEffect(() => {
        if (!previewFile) {
            setPreviewTextContent(null);
            setImageZoomed(false);
            setImgOptOpen(false);
            setImgWidth('');
            setImgHeight('');
            setImgScale('');
            setImgFit('inside');
            setImgQuality(
                String(imageOptimization?.settings.default_quality ?? 80),
            );
            setImgFormat('auto');

            return;
        }
        const category = getFileCategory(previewFile);
        if (category === 'code') {
            setPreviewLoading(true);
            fetch(previewFile.url, {
                headers: { Accept: 'text/plain, application/json, */*' },
            })
                .then(async (res) => {
                    if (!res.ok) {
                        throw new Error(`HTTP ${res.status}`);
                    }
                    const txt = await res.text();
                    if (txt.includes('\0')) {
                        return null;
                    }

                    return txt.slice(0, 50000);
                })
                .then((txt) => {
                    setPreviewTextContent(txt);
                })
                .catch(() => {
                    setPreviewTextContent(null);
                })
                .finally(() => setPreviewLoading(false));
        }
    }, [previewFile]);

    function applyFilters(
        overrides: Partial<StorageFilters & { page?: number }>,
    ) {
        router.get(
            `/dashboard/apps/${app.id}/storage`,
            {
                search: overrides.search ?? searchInput,
                folder: overrides.folder ?? activeFolder,
                mime: overrides.mime ?? activeMime,
                sort: overrides.sort ?? sortBy,
                direction: overrides.direction ?? direction,
                per_page: overrides.per_page ?? perPage,
                page: overrides.page ?? 1,
            },
            { preserveState: true, preserveScroll: true },
        );
    }

    function toggleSelectFile(id: string) {
        setSelectedIds((prev) =>
            prev.includes(id)
                ? prev.filter((item) => item !== id)
                : [...prev, id],
        );
    }

    function toggleSelectAll() {
        if (selectedIds.length === files.length) {
            setSelectedIds([]);
        } else {
            setSelectedIds(files.map((f) => f.id));
        }
    }

    function handleUploadFiles(e: FormEvent) {
        e.preventDefault();
        if (uploadForm.data.files.length === 0) {
            return;
        }
        uploadForm.post(`/dashboard/apps/${app.id}/files`, {
            forceFormData: true,
            onSuccess: () => {
                uploadForm.reset();
                setUploadModalOpen(false);
            },
        });
    }

    function handleBulkDelete() {
        if (selectedIds.length === 0) {
            return;
        }
        router.delete(`/dashboard/apps/${app.id}/files-batch`, {
            data: { ids: selectedIds },
            preserveScroll: true,
            onSuccess: () => setSelectedIds([]),
        });
    }

    function copyToClipboard(
        value: string,
        label = 'URL copiée dans le presse-papiers',
    ) {
        void navigator.clipboard.writeText(value);
        setCopiedValue(value);
        toast.success(label);
        setTimeout(() => {
            setCopiedValue((prev) => (prev === value ? null : prev));
        }, 2000);
    }

    function buildGridThumbnailUrl(file: ZenbaseFile): string {
        if (!file.url) {
            return '';
        }

        const canOptimize =
            imageOptimization !== undefined
                ? imageOptimization.capabilities.enabled &&
                  imageOptimization.capabilities.available &&
                  imageOptimization.settings.enabled
                : true;

        const mime = (file.mime_type || '').toLowerCase().trim();
        if (!canOptimize || !TRANSFORMABLE_IMAGE_MIMES.has(mime)) {
            return file.url;
        }

        const maxDimension =
            imageOptimization?.settings.max_dimension ??
            imageOptimization?.capabilities.max_dimension ??
            2048;
        const width = Math.max(
            16,
            Math.min(GRID_THUMBNAIL_WIDTH, maxDimension),
        );
        const height = Math.max(
            16,
            Math.min(GRID_THUMBNAIL_HEIGHT, maxDimension),
        );
        const configuredQuality =
            imageOptimization?.settings.default_quality ??
            imageOptimization?.capabilities.default_quality ??
            GRID_THUMBNAIL_MAX_QUALITY;
        const quality = Math.max(
            10,
            Math.min(configuredQuality, GRID_THUMBNAIL_MAX_QUALITY),
        );

        const params = new URLSearchParams({
            w: String(width),
            h: String(height),
            fit: 'cover',
            q: String(quality),
            format: 'auto',
        });

        const separator = file.url.includes('?') ? '&' : '?';

        return `${file.url}${separator}${params.toString()}`;
    }

    function buildOptimizedImageUrl(
        file: ZenbaseFile,
        forceDownload = false,
    ): string {
        const params = new URLSearchParams();
        const w = Number.parseInt(imgWidth, 10);
        const h = Number.parseInt(imgHeight, 10);
        const s = Number.parseFloat(imgScale);
        const q = Number.parseInt(imgQuality, 10);

        if (!Number.isNaN(w) && w >= 16) {
            params.set('w', String(w));
        }
        if (!Number.isNaN(h) && h >= 16) {
            params.set('h', String(h));
        }
        if (!Number.isNaN(s) && s > 0 && s < 1) {
            params.set('scale', String(Number(s.toFixed(2))));
        }
        if (imgFit !== 'inside') {
            params.set('fit', imgFit);
        }
        if (!Number.isNaN(q) && q >= 10 && q <= 95) {
            params.set('q', String(q));
        }
        if (imgFormat !== 'original') {
            params.set('format', imgFormat);
        }
        if (forceDownload) {
            params.set('download', '1');
        }

        const qs = params.toString();

        return qs ? `${file.url}?${qs}` : file.url;
    }

    function buildSdkImageSnippet(file: ZenbaseFile): string {
        const lines: string[] = [];
        const w = Number.parseInt(imgWidth, 10);
        const h = Number.parseInt(imgHeight, 10);
        const s = Number.parseFloat(imgScale);
        const q = Number.parseInt(imgQuality, 10);

        if (!Number.isNaN(w) && w >= 16) {
            lines.push(`  width: ${w},`);
        }
        if (!Number.isNaN(h) && h >= 16) {
            lines.push(`  height: ${h},`);
        }
        if (!Number.isNaN(s) && s > 0 && s < 1) {
            lines.push(`  scale: ${Number(s.toFixed(2))},`);
        }
        if (imgFit !== 'inside') {
            lines.push(`  fit: '${imgFit}',`);
        }
        if (!Number.isNaN(q) && q >= 10 && q <= 95) {
            lines.push(`  quality: ${q},`);
        }
        if (imgFormat !== 'original') {
            lines.push(`  format: '${imgFormat}',`);
        }

        return `const optimizedUrl = zb.storage.getImageUrl('${file.id}', {\n${lines.join('\n')}\n});`;
    }

    function handlePurgeImageCache() {
        setPurgingCache(true);
        router.post(
            `/dashboard/apps/${app.id}/storage/image-cache/purge`,
            {},
            {
                preserveScroll: true,
                onFinish: () => setPurgingCache(false),
            },
        );
    }

    function renderFileIcon(file: ZenbaseFile) {
        const cat = getFileCategory(file);
        switch (cat) {
            case 'image':
                return <ImageIcon className="size-4 text-emerald-500" />;
            case 'pdf':
                return <FileText className="size-4 text-rose-500" />;
            case 'video':
                return <Film className="size-4 text-purple-500" />;
            case 'audio':
                return <Music className="size-4 text-amber-500" />;
            case 'code':
                return <FileCode2 className="size-4 text-sky-500" />;
            default:
                return <FileSpreadsheet className="size-4 text-zinc-500" />;
        }
    }

    return (
        <>
            <Head title={`${app.name} — Gestionnaire de Fichiers Pro`} />
            <div className="flex flex-col gap-4 lg:h-[calc(100svh-8.25rem)] lg:min-h-0 lg:overflow-hidden group-has-data-[collapsible=icon]/sidebar-wrapper:lg:h-[calc(100svh-7.75rem)]">
                {/* Storage Pro Header & KPIs */}
                <div className="flex shrink-0 flex-wrap items-center justify-between gap-4 rounded-xl border bg-card px-4 py-3 shadow-xs">
                    <div className="flex items-center gap-3">
                        <div className="flex size-9 items-center justify-center rounded-lg bg-amber-500/15 text-amber-600 dark:text-amber-400">
                            <HardDrive className="size-5" />
                        </div>
                        <div>
                            <div className="flex items-center gap-2">
                                <h2 className="text-base font-bold">
                                    Gestionnaire de Fichiers & Stockage Cloud
                                </h2>
                                <Badge
                                    variant="secondary"
                                    className="font-mono text-[10px]"
                                >
                                    {formatBytes(
                                        storageStats?.total_bytes ?? 0,
                                    )}{' '}
                                    utilisés
                                </Badge>
                            </div>
                            <p className="text-xs text-muted-foreground">
                                Répertoire isolé{' '}
                                <code className="rounded bg-muted px-1 font-mono">
                                    storage/app/public/tenants/
                                    {app.id.slice(0, 8)}…/
                                </code>{' '}
                                · Prévisualisation multimédia & code, filtres
                                MIME et pagination haute capacité.
                            </p>
                        </div>
                    </div>

                    <div className="flex items-center gap-2">
                        {selectedIds.length > 0 && (
                            <Button
                                type="button"
                                size="sm"
                                variant="destructive"
                                onClick={() => setConfirmBulkDeleteOpen(true)}
                            >
                                <Trash2 className="mr-1.5 size-3.5" />
                                Supprimer la sélection ({selectedIds.length})
                            </Button>
                        )}
                        <Button
                            type="button"
                            size="sm"
                            onClick={() => setUploadModalOpen(true)}
                        >
                            <Upload className="mr-1.5 size-4" />
                            Téléverser des Fichiers
                        </Button>
                    </div>
                </div>

                {/* Main Explorer Workspace */}
                <div className="grid min-h-0 flex-1 overflow-hidden rounded-xl border bg-card shadow-xs lg:grid-cols-12 lg:grid-rows-[minmax(0,1fr)]">
                    {/* Left Folder Tree & Quick Filters */}
                    <div className="flex min-h-0 flex-col overflow-hidden border-b bg-muted/25 lg:col-span-3 lg:border-r lg:border-b-0">
                        <div className="shrink-0 border-b px-3.5 py-2.5 text-xs font-bold tracking-wider text-muted-foreground uppercase">
                            Arborescence Dossiers
                        </div>
                        <div className="max-h-64 min-h-0 flex-1 space-y-1 overflow-y-auto p-2 lg:max-h-none">
                            <button
                                type="button"
                                onClick={() => {
                                    setActiveFolder('all');
                                    applyFilters({ folder: 'all', page: 1 });
                                }}
                                className={`flex w-full items-center justify-between rounded-lg px-3 py-2 text-xs font-medium transition ${
                                    activeFolder === 'all'
                                        ? 'bg-primary text-primary-foreground shadow-xs'
                                        : 'hover:bg-muted'
                                }`}
                            >
                                <span className="flex items-center gap-2">
                                    <FolderOpen className="size-4" />
                                    Tous les fichiers
                                </span>
                                <span className="font-mono text-[10px]">
                                    {storageStats?.total_files ?? files.length}
                                </span>
                            </button>

                            {allFolders.map((folderPath) => {
                                const isActive = activeFolder === folderPath;

                                return (
                                    <button
                                        key={folderPath}
                                        type="button"
                                        onClick={() => {
                                            setActiveFolder(folderPath);
                                            applyFilters({
                                                folder: folderPath,
                                                page: 1,
                                            });
                                        }}
                                        className={`flex w-full items-center gap-2 rounded-lg px-3 py-2 font-mono text-xs transition ${
                                            isActive
                                                ? 'bg-emerald-500/15 font-semibold text-emerald-700 dark:text-emerald-300'
                                                : 'text-muted-foreground hover:bg-muted hover:text-foreground'
                                        }`}
                                    >
                                        <Folder className="size-3.5 shrink-0 text-amber-500" />
                                        <span className="truncate">
                                            {folderPath}
                                        </span>
                                    </button>
                                );
                            })}
                        </div>

                        <div className="max-h-[45%] shrink-0 overflow-y-auto border-t p-3.5 text-xs">
                            <div className="font-semibold text-foreground">
                                Statistiques Stockage
                            </div>
                            <div className="mt-2 space-y-1.5 text-muted-foreground">
                                <div className="flex justify-between">
                                    <span>Total fichiers :</span>
                                    <span className="font-mono text-foreground">
                                        {(
                                            storageStats?.total_files ??
                                            files.length
                                        ).toLocaleString()}
                                    </span>
                                </div>
                                <div className="flex justify-between">
                                    <span>Images détectées :</span>
                                    <span className="font-mono text-foreground">
                                        {(
                                            storageStats?.images_count ?? 0
                                        ).toLocaleString()}
                                    </span>
                                </div>
                                <div className="flex justify-between">
                                    <span>Volume app :</span>
                                    <span className="font-mono text-foreground">
                                        {formatBytes(
                                            storageStats?.total_bytes ?? 0,
                                        )}
                                    </span>
                                </div>
                                {storageQuota && (
                                    <div className="mt-2 space-y-1.5 border-t pt-2">
                                        <div className="flex justify-between">
                                            <span>Quota compte :</span>
                                            <span className="font-mono text-foreground">
                                                {formatBytes(
                                                    storageQuota.user_used_bytes,
                                                )}{' '}
                                                /{' '}
                                                {storageQuota.max_storage_mb !==
                                                null
                                                    ? `${storageQuota.max_storage_mb} Mo`
                                                    : 'Illimité'}
                                            </span>
                                        </div>
                                        {storageQuota.max_storage_bytes !==
                                            null && (
                                            <>
                                                <div className="h-1.5 w-full overflow-hidden rounded-full bg-muted">
                                                    <div
                                                        className={`h-full rounded-full transition-all ${
                                                            storageQuota.user_used_bytes /
                                                                storageQuota.max_storage_bytes >=
                                                            0.9
                                                                ? 'bg-red-500'
                                                                : 'bg-emerald-500'
                                                        }`}
                                                        style={{
                                                            width: `${Math.min(100, Math.round((storageQuota.user_used_bytes / storageQuota.max_storage_bytes) * 100))}%`,
                                                        }}
                                                    />
                                                </div>
                                                <div className="flex justify-between text-[11px]">
                                                    <span>Disponible :</span>
                                                    <span className="font-mono text-emerald-600 dark:text-emerald-400">
                                                        {formatBytes(
                                                            storageQuota.remaining_bytes ??
                                                                0,
                                                        )}
                                                    </span>
                                                </div>
                                            </>
                                        )}
                                    </div>
                                )}
                                {imageOptimization && (
                                    <div className="mt-2 space-y-2 border-t pt-2.5">
                                        <div className="flex items-center justify-between gap-2">
                                            <span className="flex items-center gap-1 font-medium text-foreground">
                                                <Sparkles className="size-3 text-emerald-500" />
                                                Optimiseur d&apos;images
                                            </span>
                                            <Badge
                                                variant="secondary"
                                                className={`h-4 px-1.5 font-mono text-[9px] uppercase ${
                                                    imageOptimization
                                                        .capabilities.available
                                                        ? 'bg-emerald-500/15 text-emerald-700 dark:text-emerald-300'
                                                        : 'bg-amber-500/15 text-amber-700 dark:text-amber-300'
                                                }`}
                                            >
                                                {imageOptimization.capabilities
                                                    .driver
                                                    ? `${imageOptimization.capabilities.driver}${imageOptimization.capabilities.supports_webp ? ' · webp' : ''}`
                                                    : 'ext-gd requis'}
                                            </Badge>
                                        </div>
                                        <div className="flex justify-between text-[11px]">
                                            <span>Cache variantes :</span>
                                            <span className="font-mono text-foreground">
                                                {
                                                    imageOptimization.cache
                                                        .variants_count
                                                }{' '}
                                                (
                                                {formatBytes(
                                                    imageOptimization.cache
                                                        .cache_bytes,
                                                )}
                                                )
                                            </span>
                                        </div>
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant="outline"
                                            disabled={
                                                purgingCache ||
                                                imageOptimization.cache
                                                    .variants_count === 0
                                            }
                                            onClick={handlePurgeImageCache}
                                            className="h-7 w-full text-[11px]"
                                        >
                                            <Trash2 className="mr-1.5 size-3" />
                                            {purgingCache
                                                ? 'Nettoyage...'
                                                : "Vider le cache d'images"}
                                        </Button>
                                    </div>
                                )}
                            </div>
                        </div>
                    </div>

                    {/* Right Files Explorer */}
                    <div className="flex min-h-0 flex-col overflow-hidden lg:col-span-9">
                        {/* Toolbar */}
                        <div className="flex shrink-0 flex-wrap items-center justify-between gap-2 border-b bg-muted/30 p-3">
                            <form
                                onSubmit={(e) => {
                                    e.preventDefault();
                                    applyFilters({ page: 1 });
                                }}
                                className="flex flex-1 flex-wrap items-center gap-2"
                            >
                                <div className="relative min-w-[200px] flex-1">
                                    <Search className="pointer-events-none absolute top-2 left-2.5 size-3.5 text-muted-foreground" />
                                    <Input
                                        value={searchInput}
                                        onChange={(e) =>
                                            setSearchInput(e.target.value)
                                        }
                                        placeholder="Rechercher par nom, extension ou type MIME..."
                                        className="h-8 pl-8 text-xs"
                                    />
                                </div>

                                <select
                                    value={activeMime}
                                    onChange={(e) => {
                                        const nextMime = e.target.value;
                                        setActiveMime(nextMime);
                                        applyFilters({
                                            mime: nextMime,
                                            page: 1,
                                        });
                                    }}
                                    aria-label="Filtrer par type de fichier"
                                    className="h-8 rounded-md border bg-background px-2 text-xs"
                                >
                                    <option value="all">
                                        Tous les formats
                                    </option>
                                    <option value="image">Images</option>
                                    <option value="pdf">Documents PDF</option>
                                    <option value="code">
                                        Code / JSON / Texte
                                    </option>
                                    <option value="video">Vidéos</option>
                                    <option value="audio">Audio</option>
                                </select>

                                <select
                                    value={`${sortBy}:${direction}`}
                                    onChange={(e) => {
                                        const [s, d] = e.target.value.split(
                                            ':',
                                        ) as [string, 'asc' | 'desc'];
                                        setSortBy(s);
                                        setDirection(d);
                                        applyFilters({
                                            sort: s,
                                            direction: d,
                                            page: 1,
                                        });
                                    }}
                                    aria-label="Trier les fichiers"
                                    className="h-8 rounded-md border bg-background px-2 text-xs"
                                >
                                    <option value="created_at:desc">
                                        Plus récents
                                    </option>
                                    <option value="created_at:asc">
                                        Plus anciens
                                    </option>
                                    <option value="size:desc">
                                        Taille (Décroissant)
                                    </option>
                                    <option value="size:asc">
                                        Taille (Croissant)
                                    </option>
                                    <option value="original_name:asc">
                                        Nom (A → Z)
                                    </option>
                                </select>

                                <select
                                    value={perPage}
                                    onChange={(e) => {
                                        const nextPer = Number(e.target.value);
                                        setPerPage(nextPer);
                                        applyFilters({
                                            per_page: nextPer,
                                            page: 1,
                                        });
                                    }}
                                    aria-label="Fichiers par page"
                                    className="h-8 rounded-md border bg-background px-2 font-mono text-xs"
                                >
                                    <option value={12}>12 / page</option>
                                    <option value={24}>24 / page</option>
                                    <option value={48}>48 / page</option>
                                    <option value={96}>96 / page</option>
                                </select>
                            </form>

                            <div className="inline-flex rounded-lg bg-muted p-0.5">
                                <button
                                    type="button"
                                    onClick={() => setViewMode('table')}
                                    className={`rounded-md p-1.5 ${
                                        viewMode === 'table'
                                            ? 'bg-primary text-primary-foreground shadow-2xs'
                                            : 'text-muted-foreground hover:text-foreground'
                                    }`}
                                    title="Vue Liste Détaillée"
                                >
                                    <List className="size-3.5" />
                                </button>
                                <button
                                    type="button"
                                    onClick={() => setViewMode('grid')}
                                    className={`rounded-md p-1.5 ${
                                        viewMode === 'grid'
                                            ? 'bg-primary text-primary-foreground shadow-2xs'
                                            : 'text-muted-foreground hover:text-foreground'
                                    }`}
                                    title="Vue Grille Vignettes"
                                >
                                    <LayoutGrid className="size-3.5" />
                                </button>
                            </div>
                        </div>

                        {/* Files View */}
                        <div
                            className={`min-h-0 flex-1 overflow-y-auto ${
                                files.length > 0 && viewMode === 'table'
                                    ? 'overflow-x-auto px-4 pb-4'
                                    : 'p-4'
                            }`}
                        >
                            {files.length === 0 ? (
                                <div className="flex flex-col items-center justify-center py-16 text-center">
                                    <FolderOpen className="size-10 text-muted-foreground/50" />
                                    <p className="mt-3 text-sm font-semibold">
                                        Aucun fichier dans cette vue
                                    </p>
                                    <p className="mt-1 max-w-sm text-xs text-muted-foreground">
                                        Téléversez des fichiers depuis le bouton
                                        ci-dessus ou via{' '}
                                        <code className="font-mono">
                                            zb.storage.upload()
                                        </code>
                                        .
                                    </p>
                                </div>
                            ) : viewMode === 'table' ? (
                                <table className="w-full text-left text-xs">
                                    <thead className="sticky top-0 z-10 bg-card">
                                        <tr className="border-b text-[11px] text-muted-foreground uppercase">
                                            <th className="w-8 pt-3.5 pb-2.5">
                                                <button
                                                    type="button"
                                                    onClick={toggleSelectAll}
                                                    className="text-muted-foreground hover:text-foreground"
                                                >
                                                    {selectedIds.length ===
                                                        files.length &&
                                                    files.length > 0 ? (
                                                        <CheckSquare className="size-4 text-emerald-600" />
                                                    ) : (
                                                        <Square className="size-4" />
                                                    )}
                                                </button>
                                            </th>
                                            <th className="pt-3.5 pb-2.5">
                                                Fichier
                                            </th>
                                            <th className="pt-3.5 pb-2.5">
                                                Dossier
                                            </th>
                                            <th className="pt-3.5 pb-2.5">
                                                Type MIME
                                            </th>
                                            <th className="pt-3.5 pb-2.5">
                                                Taille
                                            </th>
                                            <th className="pt-3.5 pb-2.5">
                                                Créé le
                                            </th>
                                            <th className="pt-3.5 pb-2.5 text-right">
                                                Outils & Prévisualisation
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y">
                                        {files.map((file) => {
                                            const isChecked =
                                                selectedIds.includes(file.id);

                                            return (
                                                <tr
                                                    key={file.id}
                                                    className={`transition hover:bg-muted/40 ${
                                                        isChecked
                                                            ? 'bg-emerald-500/5'
                                                            : ''
                                                    }`}
                                                >
                                                    <td className="py-2.5">
                                                        <button
                                                            type="button"
                                                            onClick={() =>
                                                                toggleSelectFile(
                                                                    file.id,
                                                                )
                                                            }
                                                        >
                                                            {isChecked ? (
                                                                <CheckSquare className="size-4 text-emerald-600" />
                                                            ) : (
                                                                <Square className="size-4 text-muted-foreground" />
                                                            )}
                                                        </button>
                                                    </td>
                                                    <td className="py-2.5">
                                                        <button
                                                            type="button"
                                                            onClick={() =>
                                                                setPreviewFile(
                                                                    file,
                                                                )
                                                            }
                                                            className="flex items-center gap-2 font-medium hover:text-emerald-600 hover:underline"
                                                        >
                                                            {renderFileIcon(
                                                                file,
                                                            )}
                                                            <span className="max-w-[220px] truncate">
                                                                {
                                                                    file.original_name
                                                                }
                                                            </span>
                                                        </button>
                                                    </td>
                                                    <td className="py-2.5 font-mono text-muted-foreground">
                                                        {file.folder}
                                                    </td>
                                                    <td className="py-2.5">
                                                        <Badge
                                                            variant="outline"
                                                            className="font-mono text-[10px]"
                                                        >
                                                            {file.mime_type}
                                                        </Badge>
                                                    </td>
                                                    <td className="py-2.5 font-mono">
                                                        {formatBytes(file.size)}
                                                    </td>
                                                    <td
                                                        className="py-2.5 font-mono whitespace-nowrap text-muted-foreground"
                                                        title={formatDateLong(
                                                            file.created_at,
                                                        )}
                                                    >
                                                        <span className="inline-flex items-center gap-1">
                                                            <Calendar className="size-3 shrink-0 text-muted-foreground/70" />
                                                            {formatDateTime(
                                                                file.created_at,
                                                            )}
                                                        </span>
                                                    </td>
                                                    <td className="py-2.5 text-right">
                                                        <div className="inline-flex items-center gap-1">
                                                            <Button
                                                                type="button"
                                                                size="sm"
                                                                variant="outline"
                                                                className="h-7 px-2 text-xs"
                                                                onClick={() =>
                                                                    setPreviewFile(
                                                                        file,
                                                                    )
                                                                }
                                                            >
                                                                <Eye className="mr-1 size-3.5 text-emerald-600" />
                                                                Aperçu
                                                            </Button>
                                                            <Button
                                                                type="button"
                                                                size="sm"
                                                                variant="ghost"
                                                                className="h-7 px-2 text-xs"
                                                                onClick={() =>
                                                                    setDetailsFile(
                                                                        file,
                                                                    )
                                                                }
                                                                title="Détails du fichier"
                                                            >
                                                                <Info className="size-3.5 text-sky-600 dark:text-sky-400" />
                                                            </Button>
                                                            <Button
                                                                type="button"
                                                                size="sm"
                                                                variant="ghost"
                                                                className="h-7 px-2 text-xs"
                                                                onClick={() =>
                                                                    copyToClipboard(
                                                                        file.url,
                                                                    )
                                                                }
                                                                title="Copier l'URL publique"
                                                            >
                                                                {copiedValue ===
                                                                file.url ? (
                                                                    <Check className="size-3.5 text-emerald-600" />
                                                                ) : (
                                                                    <Copy className="size-3.5" />
                                                                )}
                                                            </Button>
                                                            <a
                                                                href={`${file.url}?download=1`}
                                                                download={
                                                                    file.original_name
                                                                }
                                                                className="inline-flex h-7 items-center rounded-md px-2 text-muted-foreground hover:bg-muted hover:text-foreground"
                                                                title="Télécharger"
                                                            >
                                                                <Download className="size-3.5" />
                                                            </a>
                                                            <button
                                                                type="button"
                                                                onClick={() =>
                                                                    setFileToDelete(
                                                                        file,
                                                                    )
                                                                }
                                                                className="inline-flex h-7 items-center rounded-md px-2 text-red-500 hover:bg-red-500/10"
                                                                title="Supprimer"
                                                            >
                                                                <Trash2 className="size-3.5" />
                                                            </button>
                                                        </div>
                                                    </td>
                                                </tr>
                                            );
                                        })}
                                    </tbody>
                                </table>
                            ) : (
                                <div className="grid gap-4 sm:grid-cols-2 md:grid-cols-3 xl:grid-cols-4">
                                    {files.map((file) => {
                                        const cat = getFileCategory(file);

                                        return (
                                            <div
                                                key={file.id}
                                                className="group flex flex-col justify-between overflow-hidden rounded-xl border bg-background transition hover:border-emerald-500/50"
                                            >
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        setPreviewFile(file)
                                                    }
                                                    className="relative flex h-32 w-full items-center justify-center overflow-hidden bg-muted/40"
                                                >
                                                    {cat === 'image' ? (
                                                        <img
                                                            src={buildGridThumbnailUrl(
                                                                file,
                                                            )}
                                                            alt={
                                                                file.original_name
                                                            }
                                                            loading="lazy"
                                                            decoding="async"
                                                            className="h-full w-full object-cover transition group-hover:scale-105"
                                                        />
                                                    ) : (
                                                        <div className="flex flex-col items-center gap-1.5 text-muted-foreground">
                                                            {renderFileIcon(
                                                                file,
                                                            )}
                                                            <span className="font-mono text-[10px] uppercase">
                                                                {file.original_name
                                                                    .split('.')
                                                                    .pop()}
                                                            </span>
                                                        </div>
                                                    )}
                                                </button>
                                                <div className="p-2.5 text-xs">
                                                    <div className="truncate font-semibold">
                                                        {file.original_name}
                                                    </div>
                                                    <div className="mt-0.5 flex items-center justify-between font-mono text-[10px] text-muted-foreground">
                                                        <span>
                                                            {file.folder}
                                                        </span>
                                                        <span>
                                                            {formatBytes(
                                                                file.size,
                                                            )}
                                                        </span>
                                                    </div>
                                                    <div
                                                        className="mt-1 flex items-center gap-1 font-mono text-[10px] text-muted-foreground/80"
                                                        title={formatDateLong(
                                                            file.created_at,
                                                        )}
                                                    >
                                                        <Calendar className="size-3 shrink-0" />
                                                        <span className="truncate">
                                                            {formatDateTime(
                                                                file.created_at,
                                                            )}
                                                        </span>
                                                    </div>
                                                    <div className="mt-2 flex items-center justify-between gap-1 border-t pt-2">
                                                        <div className="flex items-center gap-1">
                                                            <Button
                                                                type="button"
                                                                size="sm"
                                                                variant="outline"
                                                                className="h-6 px-2 text-[11px]"
                                                                onClick={() =>
                                                                    setPreviewFile(
                                                                        file,
                                                                    )
                                                                }
                                                            >
                                                                <Eye className="mr-1 size-3" />
                                                                Aperçu
                                                            </Button>
                                                            <Button
                                                                type="button"
                                                                size="sm"
                                                                variant="ghost"
                                                                className="h-6 px-1.5 text-[11px]"
                                                                onClick={() =>
                                                                    setDetailsFile(
                                                                        file,
                                                                    )
                                                                }
                                                                title="Détails du fichier"
                                                            >
                                                                <Info className="size-3.5 text-sky-600 dark:text-sky-400" />
                                                            </Button>
                                                        </div>
                                                        <button
                                                            type="button"
                                                            onClick={() =>
                                                                setFileToDelete(
                                                                    file,
                                                                )
                                                            }
                                                            className="text-red-500 hover:opacity-80"
                                                            title="Supprimer"
                                                        >
                                                            <Trash2 className="size-3.5" />
                                                        </button>
                                                    </div>
                                                </div>
                                            </div>
                                        );
                                    })}
                                </div>
                            )}
                        </div>

                        {/* Pagination Footer */}
                        <div className="flex shrink-0 items-center justify-between border-t bg-muted/30 px-4 py-2.5 text-xs text-muted-foreground">
                            <span>
                                Affichage de <strong>{files.length}</strong> sur{' '}
                                <strong>
                                    {totalFilesCount.toLocaleString()}
                                </strong>{' '}
                                fichier(s)
                            </span>
                            <div className="flex items-center gap-2">
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="outline"
                                    className="h-7 px-2 text-xs"
                                    disabled={
                                        !paginatedFiles ||
                                        paginatedFiles.page <= 1
                                    }
                                    onClick={() =>
                                        applyFilters({
                                            page:
                                                (paginatedFiles?.page ?? 1) - 1,
                                        })
                                    }
                                >
                                    <ChevronLeft className="mr-1 size-3.5" />
                                    Précédent
                                </Button>
                                <span className="font-mono text-xs">
                                    Page {paginatedFiles?.page ?? 1} /{' '}
                                    {paginatedFiles?.last_page ?? 1}
                                </span>
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="outline"
                                    className="h-7 px-2 text-xs"
                                    disabled={
                                        !paginatedFiles ||
                                        paginatedFiles.page >=
                                            paginatedFiles.last_page
                                    }
                                    onClick={() =>
                                        applyFilters({
                                            page:
                                                (paginatedFiles?.page ?? 1) + 1,
                                        })
                                    }
                                >
                                    Suivant
                                    <ChevronRight className="ml-1 size-3.5" />
                                </Button>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            {/* Modal : Téléverser un ou plusieurs fichiers */}
            <Dialog open={uploadModalOpen} onOpenChange={setUploadModalOpen}>
                <DialogContent className="sm:max-w-md">
                    <DialogHeader>
                        <DialogTitle>
                            Téléverser des Fichiers dans le Cloud
                        </DialogTitle>
                        <DialogDescription>
                            Sélectionnez un ou plusieurs fichiers et choisissez
                            le dossier logique de destination.
                        </DialogDescription>
                    </DialogHeader>
                    <form onSubmit={handleUploadFiles} className="space-y-4">
                        <div className="space-y-1.5">
                            <Label htmlFor="upload-folder">
                                Dossier logique
                            </Label>
                            <Input
                                id="upload-folder"
                                value={uploadForm.data.folder}
                                onChange={(e) =>
                                    uploadForm.setData('folder', e.target.value)
                                }
                                placeholder="/avatars, /documents, /assets..."
                                className="font-mono text-xs"
                            />
                        </div>
                        <div className="space-y-1.5">
                            <Label htmlFor="upload-files">
                                Fichiers (jusqu&apos;à{' '}
                                {storageQuota?.max_upload_mb ?? 100} Mo par
                                fichier)
                            </Label>
                            <Input
                                id="upload-files"
                                type="file"
                                multiple
                                onChange={(e) =>
                                    uploadForm.setData(
                                        'files',
                                        e.target.files
                                            ? Array.from(e.target.files)
                                            : [],
                                    )
                                }
                                required
                            />
                            {uploadForm.data.files.length > 0 && (
                                <p className="text-xs text-emerald-600">
                                    {uploadForm.data.files.length} fichier(s)
                                    prêt(s) à être téléversé(s).
                                </p>
                            )}
                            {uploadForm.errors.files && (
                                <p className="text-xs text-red-500">
                                    {uploadForm.errors.files}
                                </p>
                            )}
                        </div>
                        <DialogFooter>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => setUploadModalOpen(false)}
                            >
                                Annuler
                            </Button>
                            <Button
                                type="submit"
                                disabled={uploadForm.processing}
                            >
                                {uploadForm.processing
                                    ? 'Téléversement...'
                                    : 'Téléverser maintenant'}
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            {/* Modal : Prévisualisation Professionnelle Multimédia & Code */}
            <Dialog
                open={previewFile !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setPreviewFile(null);
                    }
                }}
            >
                <DialogContent className="max-w-[95vw] overflow-hidden sm:max-w-3xl">
                    {previewFile && (
                        <div className="min-w-0 space-y-4 overflow-hidden">
                            <DialogHeader className="min-w-0">
                                <DialogTitle className="flex min-w-0 items-center gap-2 text-base">
                                    <span className="shrink-0">
                                        {renderFileIcon(previewFile)}
                                    </span>
                                    <span className="truncate">
                                        {previewFile.original_name}
                                    </span>
                                </DialogTitle>
                                <DialogDescription className="truncate font-mono text-xs">
                                    {previewFile.folder} ·{' '}
                                    {previewFile.mime_type} ·{' '}
                                    {formatBytes(previewFile.size)} · Créé le{' '}
                                    {formatDateTime(previewFile.created_at)}
                                </DialogDescription>
                            </DialogHeader>

                            <div className="min-w-0 space-y-4 overflow-hidden">
                                {/* Format-specific Preview Container */}
                                {getFileCategory(previewFile) === 'image' && (
                                    <div className="space-y-3">
                                        <div className="flex flex-wrap items-center justify-between gap-2">
                                            <Button
                                                type="button"
                                                size="sm"
                                                variant={
                                                    imgOptOpen
                                                        ? 'default'
                                                        : 'outline'
                                                }
                                                className="h-7 text-xs"
                                                onClick={() =>
                                                    setImgOptOpen((v) => !v)
                                                }
                                            >
                                                <SlidersHorizontal className="mr-1.5 size-3.5" />
                                                Optimiser / Redimensionner
                                            </Button>
                                            <Button
                                                type="button"
                                                size="sm"
                                                variant="outline"
                                                className="h-7 text-xs"
                                                onClick={() =>
                                                    setImageZoomed(!imageZoomed)
                                                }
                                            >
                                                {imageZoomed ? (
                                                    <>
                                                        <ZoomOut className="mr-1 size-3.5" />
                                                        Ajuster (100%)
                                                    </>
                                                ) : (
                                                    <>
                                                        <ZoomIn className="mr-1 size-3.5" />
                                                        Zoomer (200%)
                                                    </>
                                                )}
                                            </Button>
                                        </div>
                                        <div className="flex max-h-96 w-full items-center justify-center overflow-auto rounded-xl border bg-zinc-900/5 p-4 dark:bg-zinc-900">
                                            <img
                                                src={
                                                    imgOptOpen
                                                        ? buildOptimizedImageUrl(
                                                              previewFile,
                                                          )
                                                        : previewFile.url
                                                }
                                                alt={previewFile.original_name}
                                                className={`rounded transition-transform ${
                                                    imageZoomed
                                                        ? 'scale-150'
                                                        : 'max-h-80 max-w-full object-contain'
                                                }`}
                                            />
                                        </div>

                                        {imgOptOpen && (
                                            <div className="space-y-3 rounded-xl border bg-muted/25 p-3.5 text-xs">
                                                <div className="flex flex-wrap items-center justify-between gap-2">
                                                    <span className="flex items-center gap-1.5 font-semibold">
                                                        <Sparkles className="size-3.5 text-emerald-500" />
                                                        Générateur d&apos;URL
                                                        optimisée (serveur)
                                                    </span>
                                                    <div className="flex flex-wrap gap-1">
                                                        <button
                                                            type="button"
                                                            onClick={() => {
                                                                setImgWidth(
                                                                    '300',
                                                                );
                                                                setImgHeight(
                                                                    '300',
                                                                );
                                                                setImgScale('');
                                                                setImgFit(
                                                                    'cover',
                                                                );
                                                                setImgQuality(
                                                                    '80',
                                                                );
                                                                setImgFormat(
                                                                    'webp',
                                                                );
                                                            }}
                                                            className="rounded-md bg-muted px-2 py-0.5 font-mono text-[10px] hover:bg-muted/80"
                                                        >
                                                            Avatar 300×300
                                                        </button>
                                                        <button
                                                            type="button"
                                                            onClick={() => {
                                                                setImgWidth(
                                                                    '800',
                                                                );
                                                                setImgHeight(
                                                                    '',
                                                                );
                                                                setImgScale('');
                                                                setImgFit(
                                                                    'inside',
                                                                );
                                                                setImgQuality(
                                                                    '80',
                                                                );
                                                                setImgFormat(
                                                                    'auto',
                                                                );
                                                            }}
                                                            className="rounded-md bg-muted px-2 py-0.5 font-mono text-[10px] hover:bg-muted/80"
                                                        >
                                                            Carte 800px
                                                        </button>
                                                        <button
                                                            type="button"
                                                            onClick={() => {
                                                                setImgWidth('');
                                                                setImgHeight(
                                                                    '',
                                                                );
                                                                setImgScale(
                                                                    '0.5',
                                                                );
                                                                setImgFit(
                                                                    'inside',
                                                                );
                                                                setImgQuality(
                                                                    '75',
                                                                );
                                                                setImgFormat(
                                                                    'webp',
                                                                );
                                                            }}
                                                            className="rounded-md bg-muted px-2 py-0.5 font-mono text-[10px] hover:bg-muted/80"
                                                        >
                                                            Échelle 50%
                                                        </button>
                                                    </div>
                                                </div>

                                                <div className="grid gap-2 sm:grid-cols-3 lg:grid-cols-6">
                                                    <div className="space-y-1">
                                                        <Label className="text-[10px] text-muted-foreground uppercase">
                                                            Largeur (w)
                                                        </Label>
                                                        <Input
                                                            type="number"
                                                            min={16}
                                                            max={
                                                                imageOptimization
                                                                    ?.settings
                                                                    .max_dimension ??
                                                                2048
                                                            }
                                                            placeholder="auto"
                                                            value={imgWidth}
                                                            onChange={(e) =>
                                                                setImgWidth(
                                                                    e.target
                                                                        .value,
                                                                )
                                                            }
                                                            className="h-7 font-mono text-xs"
                                                        />
                                                    </div>
                                                    <div className="space-y-1">
                                                        <Label className="text-[10px] text-muted-foreground uppercase">
                                                            Hauteur (h)
                                                        </Label>
                                                        <Input
                                                            type="number"
                                                            min={16}
                                                            max={
                                                                imageOptimization
                                                                    ?.settings
                                                                    .max_dimension ??
                                                                2048
                                                            }
                                                            placeholder="auto"
                                                            value={imgHeight}
                                                            onChange={(e) =>
                                                                setImgHeight(
                                                                    e.target
                                                                        .value,
                                                                )
                                                            }
                                                            className="h-7 font-mono text-xs"
                                                        />
                                                    </div>
                                                    <div className="space-y-1">
                                                        <Label className="text-[10px] text-muted-foreground uppercase">
                                                            Échelle
                                                        </Label>
                                                        <Input
                                                            type="number"
                                                            step="0.1"
                                                            min={0.1}
                                                            max={1}
                                                            placeholder="1.0"
                                                            value={imgScale}
                                                            onChange={(e) =>
                                                                setImgScale(
                                                                    e.target
                                                                        .value,
                                                                )
                                                            }
                                                            className="h-7 font-mono text-xs"
                                                        />
                                                    </div>
                                                    <div className="space-y-1">
                                                        <Label className="text-[10px] text-muted-foreground uppercase">
                                                            Recadrage
                                                        </Label>
                                                        <select
                                                            value={imgFit}
                                                            onChange={(e) =>
                                                                setImgFit(
                                                                    e.target
                                                                        .value as
                                                                        | 'inside'
                                                                        | 'cover'
                                                                        | 'contain'
                                                                        | 'fill',
                                                                )
                                                            }
                                                            className="h-7 w-full rounded-md border bg-background px-2 font-mono text-xs"
                                                        >
                                                            <option value="inside">
                                                                inside
                                                            </option>
                                                            <option value="cover">
                                                                cover
                                                            </option>
                                                            <option value="contain">
                                                                contain
                                                            </option>
                                                            <option value="fill">
                                                                fill
                                                            </option>
                                                        </select>
                                                    </div>
                                                    <div className="space-y-1">
                                                        <Label className="text-[10px] text-muted-foreground uppercase">
                                                            Qualité (q)
                                                        </Label>
                                                        <Input
                                                            type="number"
                                                            min={10}
                                                            max={95}
                                                            value={imgQuality}
                                                            onChange={(e) =>
                                                                setImgQuality(
                                                                    e.target
                                                                        .value,
                                                                )
                                                            }
                                                            className="h-7 font-mono text-xs"
                                                        />
                                                    </div>
                                                    <div className="space-y-1">
                                                        <Label className="text-[10px] text-muted-foreground uppercase">
                                                            Format
                                                        </Label>
                                                        <select
                                                            value={imgFormat}
                                                            onChange={(e) =>
                                                                setImgFormat(
                                                                    e.target
                                                                        .value as
                                                                        | 'auto'
                                                                        | 'webp'
                                                                        | 'jpeg'
                                                                        | 'png'
                                                                        | 'original',
                                                                )
                                                            }
                                                            className="h-7 w-full rounded-md border bg-background px-2 font-mono text-xs"
                                                        >
                                                            <option value="auto">
                                                                auto (WebP)
                                                            </option>
                                                            <option value="webp">
                                                                webp
                                                            </option>
                                                            <option value="jpeg">
                                                                jpeg
                                                            </option>
                                                            <option value="png">
                                                                png
                                                            </option>
                                                            <option value="original">
                                                                original
                                                            </option>
                                                        </select>
                                                    </div>
                                                </div>

                                                <div className="flex flex-wrap items-center justify-between gap-2 rounded-lg border bg-background px-2.5 py-2">
                                                    <code className="min-w-0 flex-1 truncate font-mono text-[11px] text-emerald-700 dark:text-emerald-400">
                                                        {buildOptimizedImageUrl(
                                                            previewFile,
                                                        )}
                                                    </code>
                                                    <div className="flex shrink-0 flex-wrap items-center gap-1.5">
                                                        <Button
                                                            type="button"
                                                            size="sm"
                                                            variant="outline"
                                                            className="h-6 px-2 text-[11px]"
                                                            onClick={() =>
                                                                copyToClipboard(
                                                                    buildOptimizedImageUrl(
                                                                        previewFile,
                                                                    ),
                                                                )
                                                            }
                                                        >
                                                            <Copy className="mr-1 size-3" />
                                                            URL
                                                        </Button>
                                                        <Button
                                                            type="button"
                                                            size="sm"
                                                            variant="outline"
                                                            className="h-6 px-2 text-[11px]"
                                                            onClick={() =>
                                                                copyToClipboard(
                                                                    buildSdkImageSnippet(
                                                                        previewFile,
                                                                    ),
                                                                )
                                                            }
                                                        >
                                                            <Copy className="mr-1 size-3" />
                                                            SDK
                                                        </Button>
                                                        <Button
                                                            asChild
                                                            size="sm"
                                                            className="h-6 px-2 text-[11px]"
                                                        >
                                                            <a
                                                                href={buildOptimizedImageUrl(
                                                                    previewFile,
                                                                    true,
                                                                )}
                                                                download
                                                            >
                                                                <Download className="mr-1 size-3" />
                                                                Télécharger
                                                            </a>
                                                        </Button>
                                                    </div>
                                                </div>
                                            </div>
                                        )}
                                    </div>
                                )}

                                {getFileCategory(previewFile) === 'pdf' && (
                                    <iframe
                                        src={previewFile.url}
                                        title={previewFile.original_name}
                                        className="h-96 w-full rounded-xl border"
                                    />
                                )}

                                {getFileCategory(previewFile) === 'video' && (
                                    <video
                                        src={previewFile.url}
                                        controls
                                        className="max-h-96 w-full rounded-xl border bg-black"
                                    />
                                )}

                                {getFileCategory(previewFile) === 'audio' && (
                                    <div className="rounded-xl border bg-muted/40 p-6">
                                        <audio
                                            src={previewFile.url}
                                            controls
                                            className="w-full"
                                        />
                                    </div>
                                )}

                                {getFileCategory(previewFile) === 'code' && (
                                    <div className="min-w-0 overflow-hidden">
                                        {previewLoading ? (
                                            <div className="rounded-xl border p-8 text-center text-xs text-muted-foreground">
                                                Chargement du contenu du
                                                fichier...
                                            </div>
                                        ) : previewTextContent !== null ? (
                                            <PrismCodeBlock
                                                code={
                                                    previewTextContent ||
                                                    '// Fichier vide'
                                                }
                                                language={
                                                    previewFile.original_name.endsWith(
                                                        '.json',
                                                    )
                                                        ? 'json'
                                                        : previewFile.original_name.endsWith(
                                                                '.php',
                                                            )
                                                          ? 'php'
                                                          : previewFile.original_name.endsWith(
                                                                  '.md',
                                                              )
                                                            ? 'markdown'
                                                            : 'typescript'
                                                }
                                                title={
                                                    previewFile.original_name
                                                }
                                                maxHeight="320px"
                                            />
                                        ) : (
                                            <div className="rounded-xl border bg-muted/30 p-6 text-center text-xs text-muted-foreground">
                                                Aperçu texte indisponible pour
                                                ce fichier (
                                                <code className="font-mono">
                                                    {previewFile.mime_type}
                                                </code>
                                                ). Vous pouvez l&apos;ouvrir ou
                                                le télécharger directement
                                                ci-dessous.
                                            </div>
                                        )}
                                    </div>
                                )}

                                {getFileCategory(previewFile) === 'other' && (
                                    <div className="rounded-xl border bg-muted/30 p-6 text-center text-xs text-muted-foreground">
                                        Ce format binaire (
                                        <code className="font-mono">
                                            {previewFile.mime_type}
                                        </code>
                                        , {formatBytes(previewFile.size)}) est
                                        prêt à être téléchargé via le bouton
                                        ci-dessous.
                                    </div>
                                )}

                                {/* URL & Metadata */}
                                <div className="flex flex-wrap items-center justify-between gap-2 rounded-lg border bg-muted/30 px-3 py-2.5 text-xs">
                                    <div className="min-w-0 flex-1 truncate font-mono text-[11px] text-muted-foreground">
                                        {previewFile.url}
                                    </div>
                                    <div className="flex flex-wrap items-center gap-1.5">
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant="outline"
                                            className="h-7 text-xs"
                                            onClick={() =>
                                                copyToClipboard(previewFile.url)
                                            }
                                        >
                                            <Copy className="mr-1 size-3" />
                                            {copiedValue === previewFile.url
                                                ? 'Copié !'
                                                : 'Copier URL'}
                                        </Button>
                                        <Button
                                            asChild
                                            size="sm"
                                            variant="outline"
                                            className="h-7 text-xs"
                                        >
                                            <a
                                                href={previewFile.url}
                                                target="_blank"
                                                rel="noreferrer"
                                            >
                                                <ExternalLink className="mr-1 size-3" />
                                                Ouvrir
                                            </a>
                                        </Button>
                                        <Button
                                            asChild
                                            size="sm"
                                            className="h-7 text-xs"
                                        >
                                            <a
                                                href={`${previewFile.url}?download=1`}
                                                download={
                                                    previewFile.original_name
                                                }
                                            >
                                                <Download className="mr-1 size-3" />
                                                Télécharger
                                            </a>
                                        </Button>
                                    </div>
                                </div>
                            </div>
                        </div>
                    )}
                </DialogContent>
            </Dialog>

            {/* Modal : Détails & Métadonnées complètes du fichier */}
            <Dialog
                open={detailsFile !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setDetailsFile(null);
                    }
                }}
            >
                <DialogContent className="sm:max-w-lg">
                    {detailsFile && (
                        <>
                            <DialogHeader>
                                <DialogTitle className="flex items-center gap-2 text-base">
                                    <Info className="size-4 shrink-0 text-sky-600 dark:text-sky-400" />
                                    <span className="truncate">
                                        Détails du fichier
                                    </span>
                                </DialogTitle>
                                <DialogDescription className="truncate font-mono text-xs">
                                    {detailsFile.original_name}
                                </DialogDescription>
                            </DialogHeader>

                            <div className="space-y-3 text-xs">
                                <div className="grid grid-cols-2 gap-3 rounded-lg border bg-muted/20 p-3">
                                    <div>
                                        <p className="text-[11px] font-medium text-muted-foreground">
                                            Catégorie
                                        </p>
                                        <p className="mt-0.5 flex items-center gap-1.5 font-medium">
                                            {renderFileIcon(detailsFile)}
                                            {getFileCategoryLabel(
                                                getFileCategory(detailsFile),
                                            )}
                                        </p>
                                    </div>
                                    <div>
                                        <p className="text-[11px] font-medium text-muted-foreground">
                                            Type MIME
                                        </p>
                                        <p className="mt-0.5 font-mono">
                                            {detailsFile.mime_type}
                                        </p>
                                    </div>
                                    <div>
                                        <p className="text-[11px] font-medium text-muted-foreground">
                                            Taille
                                        </p>
                                        <p className="mt-0.5 font-mono">
                                            {formatBytes(detailsFile.size)}{' '}
                                            <span className="text-muted-foreground">
                                                (
                                                {detailsFile.size.toLocaleString(
                                                    'fr-FR',
                                                )}{' '}
                                                octets)
                                            </span>
                                        </p>
                                    </div>
                                    <div>
                                        <p className="text-[11px] font-medium text-muted-foreground">
                                            Dossier logique
                                        </p>
                                        <p className="mt-0.5 font-mono">
                                            {detailsFile.folder}
                                        </p>
                                    </div>
                                    <div className="col-span-2">
                                        <p className="text-[11px] font-medium text-muted-foreground">
                                            Date de création
                                        </p>
                                        <p className="mt-0.5 flex items-center gap-1.5 font-medium">
                                            <Calendar className="size-3.5 text-emerald-600" />
                                            <span>
                                                {formatDateLong(
                                                    detailsFile.created_at,
                                                )}
                                            </span>
                                        </p>
                                    </div>
                                    <div>
                                        <p className="text-[11px] font-medium text-muted-foreground">
                                            Disque
                                        </p>
                                        <p className="mt-0.5 font-mono">
                                            {detailsFile.disk}
                                        </p>
                                    </div>
                                </div>

                                <div className="space-y-2">
                                    <div className="rounded-lg border p-2.5">
                                        <div className="flex items-center justify-between gap-2">
                                            <span className="text-[11px] font-medium text-muted-foreground">
                                                Identifiant (UUID)
                                            </span>
                                            <Button
                                                type="button"
                                                size="sm"
                                                variant="ghost"
                                                className="h-6 px-2 text-[11px]"
                                                onClick={() =>
                                                    copyToClipboard(
                                                        detailsFile.id,
                                                        'UUID du fichier copié',
                                                    )
                                                }
                                            >
                                                <Copy className="mr-1 size-3" />
                                                Copier
                                            </Button>
                                        </div>
                                        <p className="mt-1 font-mono text-[11px] break-all text-foreground">
                                            {detailsFile.id}
                                        </p>
                                    </div>

                                    <div className="rounded-lg border p-2.5">
                                        <div className="flex items-center justify-between gap-2">
                                            <span className="text-[11px] font-medium text-muted-foreground">
                                                Chemin interne
                                            </span>
                                            <Button
                                                type="button"
                                                size="sm"
                                                variant="ghost"
                                                className="h-6 px-2 text-[11px]"
                                                onClick={() =>
                                                    copyToClipboard(
                                                        detailsFile.path,
                                                        'Chemin du fichier copié',
                                                    )
                                                }
                                            >
                                                <Copy className="mr-1 size-3" />
                                                Copier
                                            </Button>
                                        </div>
                                        <p className="mt-1 font-mono text-[11px] break-all text-foreground">
                                            {detailsFile.path}
                                        </p>
                                    </div>

                                    <div className="rounded-lg border p-2.5">
                                        <div className="flex items-center justify-between gap-2">
                                            <span className="text-[11px] font-medium text-muted-foreground">
                                                URL publique
                                            </span>
                                            <Button
                                                type="button"
                                                size="sm"
                                                variant="ghost"
                                                className="h-6 px-2 text-[11px]"
                                                onClick={() =>
                                                    copyToClipboard(
                                                        detailsFile.url,
                                                        'URL publique copiée',
                                                    )
                                                }
                                            >
                                                <Copy className="mr-1 size-3" />
                                                Copier
                                            </Button>
                                        </div>
                                        <p className="mt-1 font-mono text-[11px] break-all text-muted-foreground">
                                            {detailsFile.url}
                                        </p>
                                    </div>
                                </div>
                            </div>

                            <DialogFooter className="flex flex-wrap gap-2">
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="outline"
                                    onClick={() => {
                                        const target = detailsFile;
                                        setDetailsFile(null);
                                        setPreviewFile(target);
                                    }}
                                >
                                    <Eye className="mr-1.5 size-3.5 text-emerald-600" />
                                    Aperçu
                                </Button>
                                <Button asChild size="sm" variant="outline">
                                    <a
                                        href={detailsFile.url}
                                        target="_blank"
                                        rel="noreferrer"
                                    >
                                        <ExternalLink className="mr-1.5 size-3.5" />
                                        Ouvrir
                                    </a>
                                </Button>
                                <Button asChild size="sm">
                                    <a
                                        href={`${detailsFile.url}?download=1`}
                                        download={detailsFile.original_name}
                                    >
                                        <Download className="mr-1.5 size-3.5" />
                                        Télécharger
                                    </a>
                                </Button>
                            </DialogFooter>
                        </>
                    )}
                </DialogContent>
            </Dialog>

            <ConfirmActionDialog
                open={fileToDelete !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setFileToDelete(null);
                    }
                }}
                variant="destructive"
                title={`Supprimer le fichier « ${fileToDelete?.original_name ?? ''} » ?`}
                description="Ce fichier sera définitivement effacé du disque de stockage isolé de l'application."
                warningNote={`Son URL publique (${fileToDelete?.path ?? ''}) cessera immédiatement de fonctionner.`}
                confirmLabel="Supprimer le fichier"
                onConfirm={() => {
                    if (!fileToDelete) {
                        return;
                    }
                    router.delete(
                        `/dashboard/apps/${app.id}/files/${fileToDelete.id}`,
                        { preserveScroll: true },
                    );
                }}
            />

            <ConfirmActionDialog
                open={confirmBulkDeleteOpen}
                onOpenChange={setConfirmBulkDeleteOpen}
                variant="destructive"
                title={`Supprimer les ${selectedIds.length} fichier(s) sélectionné(s) ?`}
                description="Tous les fichiers cochés seront définitivement supprimés de l'espace de stockage de l'application."
                confirmLabel={`Supprimer (${selectedIds.length})`}
                onConfirm={handleBulkDelete}
            />
        </>
    );
}
