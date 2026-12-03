<?php

namespace App\Http\Controllers\Dashboard;

use App\Concerns\AuthorizesAppOwnership;
use App\Http\Controllers\Controller;
use App\Models\App;
use App\Models\AppFile;
use App\Modules\Storage\Exceptions\StorageQuotaExceededException;
use App\Modules\Storage\Images\ImageTransformOptions;
use App\Modules\Storage\Images\ImageTransformService;
use App\Modules\Storage\Services\StorageManagerService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class AppStorageController extends Controller
{
    use AuthorizesAppOwnership;

    public function __construct(
        public StorageManagerService $storageManager,
        public ImageTransformService $imageTransformer,
    ) {}

    /**
     * Serve or download a stored application file (with optional on-demand image transformation & caching).
     */
    public function serve(Request $request, AppFile $file): SymfonyResponse
    {
        $disk = Storage::disk($file->disk ?: 'public');

        if (! $disk->exists($file->path)) {
            abort(404, 'Fichier introuvable sur le disque de stockage.');
        }

        $mimeType = $file->mime_type ?: 'application/octet-stream';
        $filename = $file->original_name ?: basename($file->path);

        if (ImageTransformOptions::hasTransformQuery($request)) {
            $app = $file->app;
            $appSettings = $app instanceof App ? $app->storageImageSettings() : App::defaultStorageImageSettings();
            $options = ImageTransformOptions::fromRequest(
                $request,
                $appSettings['max_dimension'],
                $appSettings['default_quality'],
                $appSettings['default_format'],
            );

            $transformed = $this->imageTransformer->transformOrFallback(
                $file,
                $options,
                (string) $request->header('Accept', ''),
                $request->ip(),
            );

            $isCachedHitOrMiss = in_array($transformed['status'], ['hit', 'miss'], true);
            $headers = [
                'Content-Type' => $transformed['mime_type'],
                'Cache-Control' => $isCachedHitOrMiss
                    ? 'public, max-age=31536000, immutable'
                    : 'public, max-age=3600',
                'ETag' => $transformed['etag'],
                'X-Zenbase-Image-Transform' => $transformed['status'],
            ];

            if ($transformed['vary_accept']) {
                $headers['Vary'] = 'Accept';
            }

            $ifNoneMatch = trim((string) $request->header('If-None-Match', ''));
            if ($ifNoneMatch !== '' && $ifNoneMatch === $transformed['etag']) {
                return response('', 304, $headers);
            }

            $downloadName = $filename;
            if ($isCachedHitOrMiss) {
                $baseName = pathinfo($filename, PATHINFO_FILENAME) ?: 'image';
                $downloadName = "{$baseName}.{$transformed['extension']}";
            }

            $targetDisk = Storage::disk($transformed['disk']);

            if ($request->boolean('download')) {
                return $targetDisk->download($transformed['path'], $downloadName, $headers);
            }

            return $targetDisk->response($transformed['path'], $downloadName, $headers);
        }

        if ($request->boolean('download')) {
            return $disk->download($file->path, $filename, [
                'Content-Type' => $mimeType,
            ]);
        }

        return $disk->response($file->path, $filename, [
            'Content-Type' => $mimeType,
            'Cache-Control' => 'public, max-age=3600',
        ]);
    }

    /**
     * Fallback handler for direct `/storage/tenants/{path}` URLs (also supports image transform query params).
     */
    public function serveByTenantPath(Request $request, string $path): SymfonyResponse
    {
        $cleanPath = 'tenants/'.ltrim(str_replace(['\\', '..'], ['/', ''], $path), '/');
        $disk = Storage::disk('public');

        if (! $disk->exists($cleanPath)) {
            abort(404, 'Fichier introuvable.');
        }

        if (ImageTransformOptions::hasTransformQuery($request)) {
            $appFile = AppFile::query()->where('path', $cleanPath)->first();
            if ($appFile instanceof AppFile) {
                return $this->serve($request, $appFile);
            }
        }

        if ($request->boolean('download')) {
            return $disk->download($cleanPath, basename($cleanPath));
        }

        return $disk->response($cleanPath);
    }

    /**
     * Upload one or more files into the application's isolated storage directory from the Dashboard.
     */
    public function store(Request $request, App $app): RedirectResponse
    {
        $this->ensureAppOwnership($request, $app);

        $maxUploadKb = $this->storageManager->maxUploadKilobytes();

        $validated = $request->validate([
            'file' => ['nullable', 'file', "max:{$maxUploadKb}"],
            'files' => ['nullable', 'array'],
            'files.*' => ['file', "max:{$maxUploadKb}"],
            'folder' => ['nullable', 'string', 'max:120'],
            'path' => ['nullable', 'string', 'max:255'],
        ]);

        $folder = $validated['folder'] ?? '/';
        $customPath = $validated['path'] ?? null;
        $uploadedCount = 0;

        try {
            if ($request->hasFile('files')) {
                $rawUploadedFiles = $request->file('files');
                $uploadedFiles = is_array($rawUploadedFiles)
                    ? $rawUploadedFiles
                    : ($rawUploadedFiles !== null ? [$rawUploadedFiles] : []);
                $totalIncomingBytes = 0;
                foreach ($uploadedFiles as $uploadedFile) {
                    $totalIncomingBytes += (int) $uploadedFile->getSize();
                }

                $this->storageManager->ensureStorageQuotaAvailable($app, $totalIncomingBytes);

                foreach ($uploadedFiles as $uploadedFile) {
                    $this->storageManager->upload($app, $uploadedFile, null, $folder);
                    $uploadedCount++;
                }
            } elseif ($request->hasFile('file')) {
                $this->storageManager->upload($app, $request->file('file'), $customPath, $folder);
                $uploadedCount = 1;
            } else {
                return back()->withErrors(['file' => 'Veuillez sélectionner au moins un fichier à téléverser.']);
            }
        } catch (StorageQuotaExceededException $e) {
            return back()
                ->withErrors([
                    'file' => $e->getMessage(),
                    'files' => $e->getMessage(),
                ])
                ->with('error', $e->getMessage());
        }

        return back()->with(
            'success',
            $uploadedCount > 1
                ? "{$uploadedCount} fichiers téléversés dans le stockage de l'application."
                : "Fichier téléversé dans le stockage de l'application."
        );
    }

    /**
     * Delete a single stored file belonging to the application.
     */
    public function destroy(Request $request, App $app, AppFile $file): RedirectResponse
    {
        $this->ensureAppOwnership($request, $app);

        if ($file->app_id !== $app->id) {
            abort(404);
        }

        $this->storageManager->delete($app, $file->id);

        return back()->with('success', 'Fichier supprimé.');
    }

    /**
     * Delete multiple selected files at once from the application's storage.
     */
    public function destroyBatch(Request $request, App $app): RedirectResponse
    {
        $this->ensureAppOwnership($request, $app);

        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['required', 'string'],
        ]);

        $deleted = 0;
        foreach ($validated['ids'] as $fileId) {
            if ($this->storageManager->delete($app, (string) $fileId)) {
                $deleted++;
            }
        }

        return back()->with('success', "{$deleted} fichier(s) supprimé(s) du stockage.");
    }

    /**
     * Purge all cached image transformation variants for the given application.
     */
    public function purgeImageCache(Request $request, App $app): RedirectResponse
    {
        $this->ensureAppOwnership($request, $app);

        $result = $this->imageTransformer->purgeAppCache($app);
        $freed = $this->storageManager->formatBytes($result['bytes_freed']);

        return back()->with(
            'success',
            $result['files_removed'] > 0
                ? "Cache d'images vidé : {$result['files_removed']} variante(s) supprimée(s) ({$freed} libérés)."
                : "Le cache d'images de cette application est déjà vide."
        );
    }
}
