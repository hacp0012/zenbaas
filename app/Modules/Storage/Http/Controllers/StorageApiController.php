<?php

namespace App\Modules\Storage\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\App;
use App\Modules\Storage\Exceptions\StorageQuotaExceededException;
use App\Modules\Storage\Images\ImageTransformOptions;
use App\Modules\Storage\Services\StorageManagerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StorageApiController extends Controller
{
    public function __construct(public StorageManagerService $storageManager) {}

    /**
     * List files stored in the current application.
     */
    public function index(Request $request): JsonResponse
    {
        /** @var App $app */
        $app = $request->attributes->get('current_app');
        $folder = $request->string('folder')->toString() ?: null;

        $files = $this->storageManager->list($app, $folder);

        return response()->json([
            'data' => $files,
            'error' => null,
        ]);
    }

    /**
     * Return storage usage and quota statistics for the current application and its owner.
     */
    public function usage(Request $request): JsonResponse
    {
        /** @var App $app */
        $app = $request->attributes->get('current_app');

        return response()->json([
            'data' => $this->storageManager->getStorageUsageSummary($app),
            'error' => null,
        ]);
    }

    /**
     * Upload a file to the current application's isolated storage.
     */
    public function upload(Request $request): JsonResponse
    {
        $maxUploadKb = $this->storageManager->maxUploadKilobytes();

        $request->validate([
            'file' => ['required', 'file', "max:{$maxUploadKb}"],
            'path' => ['nullable', 'string', 'max:255'],
            'folder' => ['nullable', 'string', 'max:255'],
            'optimize' => ['nullable', 'boolean'],
            'width' => ['nullable', 'integer', 'min:16', 'max:4096'],
            'max_width' => ['nullable', 'integer', 'min:16', 'max:4096'],
            'height' => ['nullable', 'integer', 'min:16', 'max:4096'],
            'max_height' => ['nullable', 'integer', 'min:16', 'max:4096'],
            'scale' => ['nullable', 'numeric', 'min:0.1', 'max:1'],
            'fit' => ['nullable', 'string', 'in:inside,cover,contain,fill,scale'],
            'quality' => ['nullable', 'integer', 'min:10', 'max:95'],
            'format' => ['nullable', 'string', 'in:auto,webp,jpeg,jpg,png,original'],
        ]);

        /** @var App $app */
        $app = $request->attributes->get('current_app');

        $optimizeOptions = null;
        if ($request->boolean('optimize')) {
            $appSettings = $app->storageImageSettings();
            $optimizeOptions = ImageTransformOptions::fromArray([
                'width' => $request->input('width', $request->input('max_width')),
                'height' => $request->input('height', $request->input('max_height')),
                'scale' => $request->input('scale'),
                'fit' => $request->input('fit', ImageTransformOptions::FIT_INSIDE),
                'quality' => $request->input('quality', $appSettings['default_quality']),
                'format' => $request->input('format', $appSettings['default_format']),
            ], $appSettings['max_dimension'], $appSettings['default_quality'], $appSettings['default_format']);
        }

        try {
            $appFile = $this->storageManager->upload(
                $app,
                $request->file('file'),
                $request->string('path')->toString() ?: null,
                $request->string('folder')->toString() ?: null,
                'public',
                $optimizeOptions,
            );
        } catch (StorageQuotaExceededException $e) {
            return response()->json([
                'url' => null,
                'fileUrl' => null,
                'data' => null,
                'error' => $e->getMessage(),
            ], 413);
        }

        return response()->json([
            'url' => $appFile->url,
            'fileUrl' => $appFile->url,
            'data' => [
                'id' => $appFile->id,
                'url' => $appFile->url,
                'fileUrl' => $appFile->url,
                'path' => $appFile->path,
                'folder' => $appFile->folder,
                'original_name' => $appFile->original_name,
                'size' => $appFile->size,
                'mime_type' => $appFile->mime_type,
                'created_at' => $appFile->created_at,
            ],
            'error' => null,
        ], 201);
    }

    /**
     * Delete a file from the current application's storage.
     */
    public function destroy(Request $request, string $file): JsonResponse
    {
        /** @var App $app */
        $app = $request->attributes->get('current_app');

        $deleted = $this->storageManager->delete($app, $file);

        if (! $deleted) {
            return response()->json([
                'data' => null,
                'error' => 'Fichier introuvable.',
            ], 404);
        }

        return response()->json([
            'data' => ['deleted' => true, 'file' => $file],
            'error' => null,
        ]);
    }
}
