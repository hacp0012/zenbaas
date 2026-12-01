<?php

namespace App\Modules\Functions\Services;

use App\Models\App;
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
}
