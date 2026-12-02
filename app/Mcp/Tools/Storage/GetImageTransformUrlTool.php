<?php

namespace App\Mcp\Tools\Storage;

use App\Mcp\Support\McpAppContext;
use App\Models\AppFile;
use App\Modules\Storage\Images\ImageTransformOptions;
use App\Modules\Storage\Images\ImageTransformService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('get_image_transform_url')]
#[Description('Build a server-side optimized/resized/cropped image URL for a stored file in this application, along with active image driver capabilities and JS/Flutter SDK snippets.')]
#[IsReadOnly]
class GetImageTransformUrlTool extends Tool
{
    public function __construct(
        public McpAppContext $context,
        public ImageTransformService $imageTransformer,
    ) {}

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $validated = $request->validate([
            'file' => ['required', 'string', 'max:255'],
            'width' => ['nullable', 'integer', 'min:16', 'max:4096'],
            'height' => ['nullable', 'integer', 'min:16', 'max:4096'],
            'scale' => ['nullable', 'numeric', 'min:0.1', 'max:1'],
            'dpr' => ['nullable', 'numeric', 'min:1', 'max:3'],
            'fit' => ['nullable', 'string', 'in:inside,cover,contain,fill,scale'],
            'quality' => ['nullable', 'integer', 'min:10', 'max:95'],
            'format' => ['nullable', 'string', 'in:auto,webp,jpeg,jpg,png,original'],
            'download' => ['nullable', 'boolean'],
        ]);

        $app = $this->context->app();
        $lookup = trim((string) $validated['file']);

        $file = $app->files()
            ->where(function ($query) use ($lookup): void {
                $query->where('id', $lookup)
                    ->orWhere('path', $lookup)
                    ->orWhere('original_name', $lookup);
            })
            ->first();

        if (! $file instanceof AppFile) {
            return Response::error("Fichier introuvable dans le stockage de l'application : [{$lookup}].");
        }

        $appSettings = $app->storageImageSettings();
        $options = ImageTransformOptions::fromArray(
            $validated,
            $appSettings['max_dimension'],
            $appSettings['default_quality'],
            $appSettings['default_format'],
        );
        $download = (bool) ($validated['download'] ?? false);
        $transformedUrl = $this->imageTransformer->buildTransformedUrl($file, $options, $download);
        $isImage = $this->imageTransformer->isTransformableMime($file->mime_type);

        $jsOptions = array_filter([
            'width' => $options->width,
            'height' => $options->height,
            'scale' => $options->scale,
            'dpr' => $options->dpr > 1.0 ? $options->dpr : null,
            'fit' => $options->fit !== ImageTransformOptions::FIT_INSIDE ? $options->fit : null,
            'quality' => $options->quality,
            'format' => $options->format !== ImageTransformOptions::FORMAT_ORIGINAL ? $options->format : null,
            'download' => $download ? true : null,
        ], static fn (mixed $v): bool => $v !== null);

        return Response::text(json_encode([
            'file' => [
                'id' => $file->id,
                'original_name' => $file->original_name,
                'path' => $file->path,
                'mime_type' => $file->mime_type,
                'size' => $file->size,
                'is_transformable_image' => $isImage,
                'original_url' => $file->url,
            ],
            'transformed_url' => $isImage ? $transformedUrl : $file->url,
            'options_applied' => $options->toQueryParams(),
            'capabilities' => $this->imageTransformer->capabilities(),
            'sdk_snippets' => [
                'js_ts' => sprintf(
                    "const url = zb.storage.getImageUrl('%s', %s);",
                    $file->id,
                    json_encode($jsOptions, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                ),
                'dart_flutter' => sprintf(
                    "final url = zb.storage.getImageUrl('%s', width: %s, height: %s, quality: %d, format: ZenbaseImageFormat.%s);",
                    $file->id,
                    $options->width !== null ? (string) $options->width : 'null',
                    $options->height !== null ? (string) $options->height : 'null',
                    $options->quality,
                    $options->format,
                ),
            ],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    /**
     * Get the tool's input schema.
     *
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'file' => $schema->string()
                ->description('Stored file UUID, tenant path, or original filename.')
                ->required(),
            'width' => $schema->integer()
                ->description('Target width in pixels (16-2048).')
                ->min(16)
                ->max(4096),
            'height' => $schema->integer()
                ->description('Target height in pixels (16-2048).')
                ->min(16)
                ->max(4096),
            'scale' => $schema->number()
                ->description('Relative scale factor (0.1 to 1.0, e.g. 0.5 for 50% of original resolution).'),
            'dpr' => $schema->number()
                ->description('Device pixel ratio multiplier (1.0 to 3.0).'),
            'fit' => $schema->string()
                ->description('Resize/crop mode: inside (default), cover, contain, or fill.')
                ->enum(['inside', 'cover', 'contain', 'fill']),
            'quality' => $schema->integer()
                ->description('Compression quality (10-95, default: 80).')
                ->min(10)
                ->max(95),
            'format' => $schema->string()
                ->description('Output format: auto (negotiates WebP), webp, jpeg, png, or original.')
                ->enum(['auto', 'webp', 'jpeg', 'png', 'original']),
            'download' => $schema->boolean()
                ->description('When true, appends download=1 to force attachment download.'),
        ];
    }
}
