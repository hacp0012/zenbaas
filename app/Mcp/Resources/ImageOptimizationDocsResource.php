<?php

namespace App\Mcp\Resources;

use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\MimeType;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Uri;
use Laravel\Mcp\Server\Resource;

#[Name('image_optimization_docs')]
#[Description('Official guide for Zenbase server-side Image Optimization & Transformations: query parameters (w, h, scale, dpr, fit, q, format), upload-time compression, persistent disk cache, JS/TS & Flutter SDK helpers, Web Functions, and server drivers (Imagick / GD).')]
#[Uri('zenbase://docs/image-optimization')]
#[MimeType('text/markdown')]
class ImageOptimizationDocsResource extends Resource
{
    /**
     * Handle the resource request.
     */
    public function handle(Request $request): Response
    {
        $path = base_path('docs/image-optimization.md');

        if (! file_exists($path)) {
            return Response::error('Documentation docs/image-optimization.md introuvable.');
        }

        return Response::text((string) file_get_contents($path));
    }
}
