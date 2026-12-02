<?php

namespace App\Modules\Functions\Services;

use App\Models\App;
use App\Models\AppFile;
use App\Modules\Storage\Images\ImageTransformOptions;
use App\Modules\Storage\Services\StorageManagerService;

class FunctionStorageService
{
    public function __construct(
        private App $app,
        private StorageManagerService $storageManager,
    ) {}

    /**
     * Store string content as a file in the application's storage.
     *
     * @return array{id: string, url: string, path: string, original_name: string, size: int}
     */
    public function upload(string $path, string $contents, string $mimeType = 'text/plain'): array
    {
        $file = $this->storageManager->putContent($this->app, $path, $contents, $mimeType);

        return [
            'id' => $file->id,
            'url' => $file->url,
            'path' => $file->path,
            'original_name' => $file->original_name,
            'size' => $file->size,
        ];
    }

    /**
     * Alias for `upload()`.
     *
     * @return array{id: string, url: string, path: string, original_name: string, size: int}
     */
    public function put(string $path, string $contents, string $mimeType = 'text/plain'): array
    {
        return $this->upload($path, $contents, $mimeType);
    }

    /**
     * List files in the application's storage.
     *
     * @return array<int, array<string, mixed>>
     */
    public function list(?string $folder = null): array
    {
        return $this->storageManager->list($this->app, $folder)->toArray();
    }

    /**
     * Delete a file by ID or path.
     */
    public function delete(string $fileIdOrPath): bool
    {
        return $this->storageManager->delete($this->app, $fileIdOrPath);
    }

    /**
     * Build a server-side optimized image URL for a stored file belonging to this application.
     *
     * @param  array{
     *     width?: int,
     *     w?: int,
     *     height?: int,
     *     h?: int,
     *     scale?: float,
     *     dpr?: float,
     *     fit?: 'inside'|'cover'|'contain'|'fill',
     *     quality?: int,
     *     q?: int,
     *     format?: 'auto'|'webp'|'jpeg'|'png'|'original',
     *     download?: bool
     * }  $options
     */
    public function getImageUrl(string $fileIdOrPath, array $options = []): string
    {
        $appSettings = $this->app->storageImageSettings();
        $transform = ImageTransformOptions::fromArray(
            $options,
            $appSettings['max_dimension'],
            $appSettings['default_quality'],
            $appSettings['default_format'],
        );
        $download = (bool) ($options['download'] ?? false);

        $file = $this->app->files()
            ->where(function ($query) use ($fileIdOrPath): void {
                $query->where('id', $fileIdOrPath)
                    ->orWhere('path', $fileIdOrPath)
                    ->orWhere('original_name', $fileIdOrPath);
            })
            ->first();

        if ($file instanceof AppFile) {
            return $this->storageManager->imageTransformer->buildTransformedUrl($file, $transform, $download);
        }

        $baseUrl = preg_match('/^https?:\/\//i', $fileIdOrPath) === 1
            ? $fileIdOrPath
            : url('/storage/files/'.rawurlencode(ltrim($fileIdOrPath, '/')));

        $query = $transform->toQueryParams();
        if ($download) {
            $query['download'] = 1;
        }

        if ($query === []) {
            return $baseUrl;
        }

        return str_contains($baseUrl, '?')
            ? $baseUrl.'&'.http_build_query($query)
            : $baseUrl.'?'.http_build_query($query);
    }
}
