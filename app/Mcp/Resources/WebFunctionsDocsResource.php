<?php

namespace App\Mcp\Resources;

use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\MimeType;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Uri;
use Laravel\Mcp\Server\Resource;

#[Name('web_functions_docs')]
#[Description('Complete official guide for Zenbase Serverless Web Functions (JavaScript Node.js worker_threads & PHP 8.5): event/context API, custom HTTP responses, sandbox restrictions, limits, and examples.')]
#[Uri('zenbase://docs/web-functions')]
#[MimeType('text/markdown')]
class WebFunctionsDocsResource extends Resource
{
    /**
     * Handle the resource request.
     */
    public function handle(Request $request): Response
    {
        $paths = [
            base_path('docs/web-functions-js.md'),
            base_path('docs/web-functions-php.md'),
        ];

        $sections = [];
        foreach ($paths as $path) {
            if (file_exists($path)) {
                $sections[] = trim((string) file_get_contents($path));
            }
        }

        if ($sections === []) {
            return Response::error('Documentation Web Functions introuvable (docs/web-functions-js.md & docs/web-functions-php.md).');
        }

        return Response::text(implode("\n\n---\n\n", $sections));
    }
}
