<?php

namespace App\Mcp\Resources;

use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\MimeType;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Uri;
use Laravel\Mcp\Server\Resource;

#[Name('function_js_stubs')]
#[Description('Official JavaScript/TypeScript IDE definitions (zenbase-functions.d.ts) documenting the async event and context APIs available inside Zenbase JavaScript (Node.js worker_threads) Web Functions.')]
#[Uri('zenbase://docs/function-js-stubs')]
#[MimeType('text/typescript')]
class FunctionJsStubsResource extends Resource
{
    /**
     * Handle the resource request.
     */
    public function handle(Request $request): Response
    {
        $path = resource_path('stubs/zenbase-functions.d.ts');

        if (! file_exists($path)) {
            return Response::error('Fichier zenbase-functions.d.ts introuvable.');
        }

        return Response::text((string) file_get_contents($path));
    }
}
