<?php

namespace App\Mcp\Resources;

use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\MimeType;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Uri;
use Laravel\Mcp\Server\Resource;

#[Name('push_docs')]
#[Description('Complete official guide for Zenbase Push (sovereign FCM-like push notifications): zb_push_key_ separation, Web Push VAPID & Service Worker, Flutter/Dart, Store & Forward, Topics, UnifiedPush, and Web Functions $context->push.')]
#[Uri('zenbase://docs/push')]
#[MimeType('text/markdown')]
class PushDocsResource extends Resource
{
    /**
     * Handle the resource request.
     */
    public function handle(Request $request): Response
    {
        $path = base_path('docs/push-notifications.md');

        if (! file_exists($path)) {
            return Response::error('Documentation docs/push-notifications.md introuvable.');
        }

        return Response::text((string) file_get_contents($path));
    }
}
