import type { HttpClient } from '../core/http-client.js';
import type {
    ZenbaseBatchDeleteResult,
    ZenbaseImageTransformOptions,
    ZenbaseResponse,
    ZenbaseStorageUsage,
    ZenbaseStoredFile,
    ZenbaseUploadOptimizeOptions,
    ZenbaseUploadResult,
} from '../types/index.js';

export class StorageModule {
    constructor(private readonly http: HttpClient) {}

    /**
     * Upload un fichier vers l'espace de stockage isolé de l'application.
     * Compatible navigateur (`File`, `Blob`) et Node.js (`Buffer`, `Uint8Array`, `string`).
     * Passez `optimize: true` ou un objet d'options pour compresser/redimensionner une image côté serveur dès l'upload.
     */
    public async upload(
        path: string,
        file: Blob | File | Uint8Array | string,
        options: {
            folder?: string;
            filename?: string;
            mimeType?: string;
            optimize?: boolean | ZenbaseUploadOptimizeOptions;
        } = {},
    ): Promise<ZenbaseUploadResult> {
        const formData = new FormData();
        const inferredName = options.filename ?? (path.split('/').pop() || 'upload.bin');

        let blobToUpload: Blob;

        if (typeof Blob !== 'undefined' && file instanceof Blob) {
            blobToUpload = file;
        } else if (typeof file === 'string') {
            blobToUpload = new Blob([file], {
                type: options.mimeType ?? 'text/plain',
            });
        } else {
            blobToUpload = new Blob([file as unknown as BlobPart], {
                type: options.mimeType ?? 'application/octet-stream',
            });
        }

        formData.append('file', blobToUpload, inferredName);
        formData.append('path', path);

        if (options.folder) {
            formData.append('folder', options.folder);
        }

        if (options.optimize) {
            formData.append('optimize', '1');
            if (typeof options.optimize === 'object') {
                const opt = options.optimize;
                const targetWidth = opt.width ?? opt.maxWidth;
                const targetHeight = opt.height ?? opt.maxHeight;
                if (typeof targetWidth === 'number' && targetWidth > 0) {
                    formData.append('width', String(Math.round(targetWidth)));
                }
                if (typeof targetHeight === 'number' && targetHeight > 0) {
                    formData.append('height', String(Math.round(targetHeight)));
                }
                if (typeof opt.scale === 'number' && opt.scale > 0) {
                    formData.append('scale', String(opt.scale));
                }
                if (opt.fit) {
                    formData.append('fit', opt.fit);
                }
                if (typeof opt.quality === 'number') {
                    formData.append('quality', String(Math.round(opt.quality)));
                }
                if (opt.format) {
                    formData.append('format', opt.format);
                }
            }
        }

        const response = await this.http.uploadMultipart<ZenbaseStoredFile>(
            '/storage/upload',
            formData,
        );

        const stored = response.data;
        const publicUrl =
            (typeof response.url === 'string' ? response.url : null) ??
            (typeof response.fileUrl === 'string' ? response.fileUrl : null) ??
            stored?.url ??
            null;

        return {
            url: publicUrl,
            fileUrl: publicUrl,
            data: stored,
            error: response.error,
        };
    }

    /**
     * Liste les fichiers stockés pour l'application courante.
     */
    public async list(folder?: string): Promise<ZenbaseResponse<ZenbaseStoredFile[]>> {
        return this.http.request<ZenbaseStoredFile[]>('GET', '/storage/files', {
            query: folder ? { folder } : undefined,
        });
    }

    /**
     * Récupère l'utilisation actuelle du stockage et le quota maximal attribué au propriétaire du compte.
     */
    public async getUsage(): Promise<ZenbaseResponse<ZenbaseStorageUsage>> {
        return this.http.request<ZenbaseStorageUsage>('GET', '/storage/usage');
    }

    /**
     * Construit l'URL publique directe d'un fichier à partir de son UUID, son chemin tenant ou son URL.
     */
    public getPublicUrl(fileIdOrPath: string): string {
        if (/^https?:\/\//i.test(fileIdOrPath)) {
            return fileIdOrPath;
        }

        const clean = fileIdOrPath.replace(/^\/+/, '');
        const origin = this.http.getOriginUrl();

        if (clean.startsWith('storage/')) {
            return `${origin}/${clean}`;
        }

        if (clean.startsWith('tenants/')) {
            return `${origin}/storage/${clean}`;
        }

        return `${origin}/storage/files/${encodeURIComponent(clean)}`;
    }

    /**
     * Construit l'URL d'une image optimisée/redimensionnée/recadrée côté serveur Zenbase.
     * Utilisable directement dans `<img src={...} />` ou `background-image`.
     */
    public getImageUrl(
        fileIdOrPath: string,
        options: ZenbaseImageTransformOptions = {},
    ): string {
        const base = this.getPublicUrl(fileIdOrPath);
        const params = new URLSearchParams();

        if (typeof options.width === 'number' && options.width > 0) {
            params.set('w', String(Math.round(options.width)));
        }
        if (typeof options.height === 'number' && options.height > 0) {
            params.set('h', String(Math.round(options.height)));
        }
        if (typeof options.scale === 'number' && options.scale > 0 && options.scale < 1) {
            params.set('scale', String(Number(options.scale.toFixed(2))));
        }
        if (typeof options.dpr === 'number' && options.dpr > 1) {
            params.set('dpr', String(Number(options.dpr.toFixed(2))));
        }
        if (options.fit && options.fit !== 'inside') {
            params.set('fit', options.fit);
        }
        if (typeof options.quality === 'number') {
            params.set('q', String(Math.max(10, Math.min(95, Math.round(options.quality)))));
        }
        if (options.format && options.format !== 'original') {
            params.set('format', options.format);
        }
        if (options.download) {
            params.set('download', '1');
        }

        const qs = params.toString();
        if (!qs) {
            return base;
        }

        return base.includes('?') ? `${base}&${qs}` : `${base}?${qs}`;
    }

    /**
     * Génère un attribut HTML `srcSet` responsive prêt à l'emploi pour `<img srcSet={...} />`.
     */
    public getImageSrcSet(
        fileIdOrPath: string,
        widths: number[] = [320, 640, 960, 1280],
        options: Omit<ZenbaseImageTransformOptions, 'width' | 'scale' | 'download'> = {},
    ): string {
        const cleanWidths = Array.from(
            new Set(
                widths
                    .filter((w) => Number.isFinite(w) && w >= 16)
                    .map((w) => Math.round(w)),
            ),
        ).sort((a, b) => a - b);

        return cleanWidths
            .map((w) => `${this.getImageUrl(fileIdOrPath, { ...options, width: w })} ${w}w`)
            .join(', ');
    }

    /**
     * Télécharge une image déjà compressée / recadrée par le serveur sous forme de `Blob`.
     */
    public async downloadImage(
        fileIdOrPath: string,
        options: ZenbaseImageTransformOptions = {},
    ): Promise<ZenbaseResponse<Blob>> {
        return this.http.downloadBlob(
            this.getImageUrl(fileIdOrPath, { ...options, download: true }),
        );
    }

    /**
     * Construit l'URL de téléchargement forcé (`?download=1`) d'un fichier.
     */
    public getDownloadUrl(fileIdOrPath: string): string {
        const base = this.getPublicUrl(fileIdOrPath);

        return base.includes('?') ? `${base}&download=1` : `${base}?download=1`;
    }

    /**
     * Télécharge le contenu binaire d'un fichier sous forme de `Blob`.
     */
    public async download(fileIdOrPath: string): Promise<ZenbaseResponse<Blob>> {
        return this.http.downloadBlob(this.getDownloadUrl(fileIdOrPath));
    }

    /**
     * Supprime un fichier par son identifiant UUID ou son chemin.
     */
    public async delete(
        fileIdOrPath: string,
    ): Promise<ZenbaseResponse<{ deleted: boolean; file: string }>> {
        return this.http.request<{ deleted: boolean; file: string }>(
            'DELETE',
            `/storage/files/${encodeURIComponent(fileIdOrPath)}`,
        );
    }

    /**
     * Supprime plusieurs fichiers en parallèle et retourne le récapitulatif des succès et échecs.
     */
    public async deleteMany(
        fileIdsOrPaths: string[],
    ): Promise<ZenbaseResponse<ZenbaseBatchDeleteResult>> {
        const deleted: string[] = [];
        const failed: Array<{ file: string; error: string }> = [];

        await Promise.all(
            fileIdsOrPaths.map(async (item) => {
                const res = await this.delete(item);
                if (res.error) {
                    failed.push({ file: item, error: res.error });
                } else {
                    deleted.push(item);
                }
            }),
        );

        return {
            data: { deleted, failed },
            error: failed.length > 0 ? `${failed.length} fichier(s) n'ont pas pu être supprimés.` : null,
        };
    }
}
