<?php

namespace App\Modules\Storage\Images;

use App\Models\App;
use App\Models\AppFile;
use App\Modules\Storage\Images\Drivers\GdImageDriver;
use App\Modules\Storage\Images\Drivers\ImageDriverInterface;
use App\Modules\Storage\Images\Drivers\ImagickImageDriver;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;

class ImageTransformService
{
    /** @var array<int, string> */
    public const TRANSFORMABLE_MIME_TYPES = [
        'image/jpeg',
        'image/jpg',
        'image/png',
        'image/webp',
        'image/gif',
    ];

    private ?ImageDriverInterface $customDriver = null;

    public function __construct(
        private ImagickImageDriver $imagickDriver,
        private GdImageDriver $gdDriver,
    ) {}

    /**
     * Override the image driver (useful for unit/feature tests or future external Sharp/imgproxy drivers).
     */
    public function setDriver(?ImageDriverInterface $driver): void
    {
        $this->customDriver = $driver;
    }

    /**
     * Resolve the currently active image driver according to configuration and installed PHP extensions.
     */
    public function resolveDriver(): ?ImageDriverInterface
    {
        if ($this->customDriver !== null) {
            return $this->customDriver->isAvailable() ? $this->customDriver : null;
        }

        $configured = strtolower(trim((string) config('zenbase.images.driver', 'auto')));

        if ($configured === 'imagick') {
            return $this->imagickDriver->isAvailable() ? $this->imagickDriver : null;
        }

        if ($configured === 'gd') {
            return $this->gdDriver->isAvailable() ? $this->gdDriver : null;
        }

        if ($this->imagickDriver->isAvailable()) {
            return $this->imagickDriver;
        }

        if ($this->gdDriver->isAvailable()) {
            return $this->gdDriver;
        }

        return null;
    }

    /**
     * Report server image optimization capabilities for Dashboard, MCP, and diagnostics.
     *
     * @return array{
     *     enabled: bool,
     *     available: bool,
     *     driver: string|null,
     *     supports_webp: bool,
     *     max_dimension: int,
     *     max_source_pixels: int,
     *     default_quality: int,
     *     max_variants_per_file: int,
     *     rate_limit_per_minute: int
     * }
     */
    public function capabilities(): array
    {
        $enabled = (bool) config('zenbase.images.enabled', true);
        $driver = $enabled ? $this->resolveDriver() : null;

        return [
            'enabled' => $enabled,
            'available' => $driver !== null,
            'driver' => $driver?->name(),
            'supports_webp' => $driver !== null && $driver->supportsWebp(),
            'max_dimension' => (int) config('zenbase.images.max_dimension', 2048),
            'max_source_pixels' => (int) config('zenbase.images.max_source_pixels', 25_000_000),
            'default_quality' => (int) config('zenbase.images.default_quality', 80),
            'max_variants_per_file' => (int) config('zenbase.images.max_variants_per_file', 20),
            'rate_limit_per_minute' => (int) config('zenbase.images.rate_limit_per_minute', 60),
        ];
    }

    /**
     * Determine whether a MIME type represents a raster image eligible for transformation.
     */
    public function isTransformableMime(?string $mimeType): bool
    {
        if (! is_string($mimeType) || $mimeType === '') {
            return false;
        }

        return in_array(strtolower(trim($mimeType)), self::TRANSFORMABLE_MIME_TYPES, true);
    }

    /**
     * Resolve the concrete output format (`webp`, `jpeg`, `png`) from options, source MIME, Accept header, and driver.
     */
    public function resolveTargetFormat(
        ImageTransformOptions $options,
        ?string $sourceMime,
        string $acceptHeader,
        ImageDriverInterface $driver,
    ): string {
        $requested = $options->format;

        if ($requested === ImageTransformOptions::FORMAT_AUTO) {
            if ($driver->supportsWebp() && str_contains(strtolower($acceptHeader), 'image/webp')) {
                return ImageTransformOptions::FORMAT_WEBP;
            }

            return $this->mimeToFormat($sourceMime);
        }

        if ($requested === ImageTransformOptions::FORMAT_WEBP) {
            return $driver->supportsWebp()
                ? ImageTransformOptions::FORMAT_WEBP
                : $this->mimeToFormat($sourceMime);
        }

        if ($requested === ImageTransformOptions::FORMAT_JPEG || $requested === ImageTransformOptions::FORMAT_PNG) {
            return $requested;
        }

        return $this->mimeToFormat($sourceMime);
    }

    /**
     * Transform a stored `AppFile` with persistent per-app disk caching and anti-stampede locking.
     *
     * @return array{
     *     status: 'hit'|'miss'|'bypass-disabled'|'bypass-not-image'|'bypass-no-driver'|'bypass-limit'|'bypass-rate-limit'|'bypass-error',
     *     disk: string,
     *     path: string,
     *     mime_type: string,
     *     extension: string,
     *     etag: string,
     *     vary_accept: bool
     * }
     */
    public function transformOrFallback(
        AppFile $file,
        ImageTransformOptions $options,
        string $acceptHeader = '',
        ?string $clientIp = null,
    ): array {
        $sourceDisk = $file->disk ?: 'public';
        $sourceMime = $file->mime_type ?: 'application/octet-stream';
        $sourceExt = strtolower(pathinfo($file->original_name ?: $file->path, PATHINFO_EXTENSION)) ?: 'bin';

        if (! (bool) config('zenbase.images.enabled', true)) {
            return $this->bypassResult($file, 'bypass-disabled', $sourceDisk, $sourceMime, $sourceExt);
        }

        $app = $file->app;
        $appSettings = $app instanceof App ? $app->storageImageSettings() : App::defaultStorageImageSettings();

        if (! $appSettings['enabled']) {
            return $this->bypassResult($file, 'bypass-disabled', $sourceDisk, $sourceMime, $sourceExt);
        }

        if (! $this->isTransformableMime($sourceMime)) {
            return $this->bypassResult($file, 'bypass-not-image', $sourceDisk, $sourceMime, $sourceExt);
        }

        $driver = $this->resolveDriver();
        if ($driver === null) {
            return $this->bypassResult($file, 'bypass-no-driver', $sourceDisk, $sourceMime, $sourceExt);
        }

        $maxDimension = min(
            (int) config('zenbase.images.max_dimension', 2048),
            $appSettings['max_dimension'],
        );
        $maxSourcePixels = (int) config('zenbase.images.max_source_pixels', 25_000_000);
        $targetFormat = $this->resolveTargetFormat($options, $sourceMime, $acceptHeader, $driver);
        $ext = $this->formatToExtension($targetFormat);
        $targetMime = $this->formatToMime($targetFormat);
        $varyAccept = $options->format === ImageTransformOptions::FORMAT_AUTO;

        $cacheDiskName = $this->cacheDiskName();
        $cacheDisk = Storage::disk($cacheDiskName);
        $fileCacheDir = $this->fileCacheDirectory($file->app_id, $file->id);
        $variantHash = $options->cacheKey($targetFormat, $maxDimension);
        $cachedPath = "{$fileCacheDir}/{$variantHash}.{$ext}";
        $etag = '"'.sha1($file->id.':'.$variantHash.':'.$ext).'"';

        if ($this->hasCachedVariant($cacheDiskName, $cachedPath)) {
            return [
                'status' => 'hit',
                'disk' => $cacheDiskName,
                'path' => $cachedPath,
                'mime_type' => $targetMime,
                'extension' => $ext,
                'etag' => $etag,
                'vary_accept' => $varyAccept,
            ];
        }

        // Guard 1: Per-file cached variant ceiling (anti disk-exhaustion)
        $maxVariants = (int) config('zenbase.images.max_variants_per_file', 20);
        $existingVariants = $cacheDisk->exists($fileCacheDir)
            ? count($cacheDisk->files($fileCacheDir))
            : 0;

        if ($existingVariants >= $maxVariants) {
            return $this->bypassResult($file, 'bypass-limit', $sourceDisk, $sourceMime, $sourceExt);
        }

        // Guard 2: Rate limit cache-miss generations per IP
        $rateLimitKey = 'zenbase_img_gen:'.($clientIp ?: 'unknown');
        $rateLimitPerMin = (int) config('zenbase.images.rate_limit_per_minute', 60);

        if (RateLimiter::tooManyAttempts($rateLimitKey, $rateLimitPerMin)) {
            return $this->bypassResult($file, 'bypass-rate-limit', $sourceDisk, $sourceMime, $sourceExt);
        }

        RateLimiter::hit($rateLimitKey, 60);

        return $this->generateUnderLock(
            file: $file,
            options: $options,
            driver: $driver,
            targetFormat: $targetFormat,
            targetMime: $targetMime,
            ext: $ext,
            maxDimension: $maxDimension,
            maxSourcePixels: $maxSourcePixels,
            sourceDisk: $sourceDisk,
            sourceMime: $sourceMime,
            sourceExt: $sourceExt,
            cacheDiskName: $cacheDiskName,
            cachedPath: $cachedPath,
            variantHash: $variantHash,
            etag: $etag,
            varyAccept: $varyAccept,
        );
    }

    /**
     * Acquire a per-variant lock, re-check cache, transform image bytes, and persist to disk cache.
     *
     * @return array{
     *     status: 'hit'|'miss'|'bypass-disabled'|'bypass-error'|'bypass-limit'|'bypass-no-driver'|'bypass-not-image'|'bypass-rate-limit',
     *     disk: string,
     *     path: string,
     *     mime_type: string,
     *     extension: string,
     *     etag: string,
     *     vary_accept: bool
     * }
     */
    private function generateUnderLock(
        AppFile $file,
        ImageTransformOptions $options,
        ImageDriverInterface $driver,
        string $targetFormat,
        string $targetMime,
        string $ext,
        int $maxDimension,
        int $maxSourcePixels,
        string $sourceDisk,
        string $sourceMime,
        string $sourceExt,
        string $cacheDiskName,
        string $cachedPath,
        string $variantHash,
        string $etag,
        bool $varyAccept,
    ): array {
        $cacheDisk = Storage::disk($cacheDiskName);
        $lock = Cache::lock("zenbase:img:{$file->id}:{$variantHash}", 15);

        try {
            $lock->block(5);

            // Re-check cache after acquiring lock (another worker may have finished it)
            if ($cacheDisk->exists($cachedPath)) {
                return [
                    'status' => 'hit',
                    'disk' => $cacheDiskName,
                    'path' => $cachedPath,
                    'mime_type' => $targetMime,
                    'extension' => $ext,
                    'etag' => $etag,
                    'vary_accept' => $varyAccept,
                ];
            }

            $sourceBytes = Storage::disk($sourceDisk)->get($file->path);
            if (! is_string($sourceBytes) || $sourceBytes === '') {
                return $this->bypassResult($file, 'bypass-error', $sourceDisk, $sourceMime, $sourceExt);
            }

            $result = $driver->transform(
                $sourceBytes,
                $options,
                $targetFormat,
                $maxDimension,
                $maxSourcePixels,
            );

            $cacheDisk->put($cachedPath, $result['bytes']);

            return [
                'status' => 'miss',
                'disk' => $cacheDiskName,
                'path' => $cachedPath,
                'mime_type' => $result['mime_type'],
                'extension' => $ext,
                'etag' => $etag,
                'vary_accept' => $varyAccept,
            ];
        } catch (\Throwable $e) {
            Log::warning('Zenbase image transformation failed, serving original file.', [
                'file_id' => $file->id,
                'app_id' => $file->app_id,
                'error' => $e->getMessage(),
            ]);

            return $this->bypassResult($file, 'bypass-error', $sourceDisk, $sourceMime, $sourceExt);
        } finally {
            $lock->release();
        }
    }

    /**
     * Optionally optimize raw image bytes at upload time before persisting to tenant storage.
     * Returns null when optimization is skipped or unavailable (so caller stores the original unmodified).
     *
     * @return array{bytes: string, mime_type: string, extension: string, width: int, height: int}|null
     */
    public function optimizeUploadBytes(
        string $sourceBytes,
        ?string $sourceMime,
        ImageTransformOptions $options,
    ): ?array {
        if (! (bool) config('zenbase.images.enabled', true) || ! $this->isTransformableMime($sourceMime)) {
            return null;
        }

        $driver = $this->resolveDriver();
        if ($driver === null) {
            return null;
        }

        $maxDimension = (int) config('zenbase.images.max_dimension', 2048);
        $maxSourcePixels = (int) config('zenbase.images.max_source_pixels', 25_000_000);
        $targetFormat = $options->format === ImageTransformOptions::FORMAT_AUTO
            ? ($driver->supportsWebp() ? ImageTransformOptions::FORMAT_WEBP : $this->mimeToFormat($sourceMime))
            : $this->resolveTargetFormat($options, $sourceMime, '', $driver);

        try {
            $transformed = $driver->transform(
                $sourceBytes,
                $options,
                $targetFormat,
                $maxDimension,
                $maxSourcePixels,
            );

            return [
                'bytes' => $transformed['bytes'],
                'mime_type' => $transformed['mime_type'],
                'extension' => $this->formatToExtension($targetFormat),
                'width' => $transformed['width'],
                'height' => $transformed['height'],
            ];
        } catch (\Throwable $e) {
            Log::warning('Zenbase upload-time image optimization failed, keeping original file.', [
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Build a canonical transformed image URL for a stored file.
     */
    public function buildTransformedUrl(AppFile $file, ImageTransformOptions $options, bool $download = false): string
    {
        $query = $options->toQueryParams();
        if ($download) {
            $query['download'] = 1;
        }

        if ($query === []) {
            return $file->url;
        }

        return $file->url.'?'.http_build_query($query);
    }

    /**
     * Purge all cached image variants for a single file.
     */
    public function purgeFileCache(AppFile $file): void
    {
        $disk = Storage::disk($this->cacheDiskName());
        $dir = $this->fileCacheDirectory($file->app_id, $file->id);

        if ($disk->exists($dir)) {
            $disk->deleteDirectory($dir);
        }
    }

    /**
     * Purge all cached image variants for an entire application and return removed count & bytes.
     *
     * @return array{files_removed: int, bytes_freed: int}
     */
    public function purgeAppCache(App $app): array
    {
        $stats = $this->getAppCacheStats($app);
        $disk = Storage::disk($this->cacheDiskName());
        $dir = $this->appCacheDirectory($app->id);

        if ($disk->exists($dir)) {
            $disk->deleteDirectory($dir);
        }

        return [
            'files_removed' => $stats['variants_count'],
            'bytes_freed' => $stats['cache_bytes'],
        ];
    }

    /**
     * Inspect cached image variants count and disk footprint for an application.
     *
     * @return array{variants_count: int, cache_bytes: int}
     */
    public function getAppCacheStats(App $app): array
    {
        $disk = Storage::disk($this->cacheDiskName());
        $dir = $this->appCacheDirectory($app->id);

        if (! $disk->exists($dir)) {
            return [
                'variants_count' => 0,
                'cache_bytes' => 0,
            ];
        }

        $files = $disk->allFiles($dir);
        $bytes = 0;
        foreach ($files as $cachedFile) {
            $bytes += (int) $disk->size($cachedFile);
        }

        return [
            'variants_count' => count($files),
            'cache_bytes' => $bytes,
        ];
    }

    private function cacheDiskName(): string
    {
        return (string) config('zenbase.images.cache_disk', 'local');
    }

    private function hasCachedVariant(string $diskName, string $cachedPath): bool
    {
        return Storage::disk($diskName)->exists($cachedPath);
    }

    /**
     * Build a typed passthrough response pointing at the unmodified original file.
     *
     * @param  'bypass-disabled'|'bypass-error'|'bypass-limit'|'bypass-no-driver'|'bypass-not-image'|'bypass-rate-limit'  $status
     * @return array{
     *     status: 'bypass-disabled'|'bypass-error'|'bypass-limit'|'bypass-no-driver'|'bypass-not-image'|'bypass-rate-limit',
     *     disk: string,
     *     path: string,
     *     mime_type: string,
     *     extension: string,
     *     etag: string,
     *     vary_accept: bool
     * }
     */
    private function bypassResult(
        AppFile $file,
        string $status,
        string $sourceDisk,
        string $sourceMime,
        string $sourceExt,
    ): array {
        $timestamp = $file->updated_at !== null ? $file->updated_at->timestamp : 0;

        return [
            'status' => $status,
            'disk' => $sourceDisk,
            'path' => $file->path,
            'mime_type' => $sourceMime,
            'extension' => $sourceExt,
            'etag' => '"'.sha1($file->id.':'.$file->size.':'.$timestamp).'"',
            'vary_accept' => false,
        ];
    }

    private function appCacheDirectory(string $appId): string
    {
        $root = trim((string) config('zenbase.images.cache_dir', 'image-cache'), '/');

        return "{$root}/{$appId}";
    }

    private function fileCacheDirectory(string $appId, string $fileId): string
    {
        return $this->appCacheDirectory($appId)."/{$fileId}";
    }

    private function mimeToFormat(?string $mime): string
    {
        return match (strtolower(trim((string) $mime))) {
            'image/png' => ImageTransformOptions::FORMAT_PNG,
            'image/webp' => ImageTransformOptions::FORMAT_WEBP,
            default => ImageTransformOptions::FORMAT_JPEG,
        };
    }

    private function formatToExtension(string $format): string
    {
        return match ($format) {
            ImageTransformOptions::FORMAT_WEBP => 'webp',
            ImageTransformOptions::FORMAT_PNG => 'png',
            default => 'jpg',
        };
    }

    private function formatToMime(string $format): string
    {
        return match ($format) {
            ImageTransformOptions::FORMAT_WEBP => 'image/webp',
            ImageTransformOptions::FORMAT_PNG => 'image/png',
            default => 'image/jpeg',
        };
    }
}
