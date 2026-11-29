<?php

namespace App\Mcp\Resources;

use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\MimeType;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Uri;
use Laravel\Mcp\Server\Resource;

#[Name('database_rules_docs')]
#[Description('Complete official guide for Zenbase Database Security Rules (Collection RLS): expression syntax, variables (auth/doc/input/changed), SQLite JSON1 pushdown, 5 presets, and Realtime interaction.')]
#[Uri('zenbase://docs/database-rules')]
#[MimeType('text/markdown')]
class SecurityRulesDocsResource extends Resource
{
    /**
     * Handle the resource request.
     */
    public function handle(Request $request): Response
    {
        $path = base_path('docs/database-rules.md');

        if (! file_exists($path)) {
            return Response::error('Documentation docs/database-rules.md introuvable.');
        }

        return Response::text((string) file_get_contents($path));
    }
}
