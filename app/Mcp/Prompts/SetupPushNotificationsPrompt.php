<?php

namespace App\Mcp\Prompts;

use App\Mcp\Support\McpAppContext;
use App\Services\TenantManagerService;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Prompt;
use Laravel\Mcp\Server\Prompts\Argument;

#[Name('setup-push-notifications')]
#[Description('Guide the agent to integrate sovereign Zenbase Push notifications (Web/PWA VAPID + Service Worker, Flutter/Dart Store & Forward, backend sender with zb_push_key_, or UnifiedPush).')]
class SetupPushNotificationsPrompt extends Prompt
{
    public function __construct(
        public McpAppContext $context,
        public TenantManagerService $tenantManager,
    ) {}

    /**
     * Handle the prompt request.
     */
    public function handle(Request $request): Response
    {
        $app = $this->context->app();
        $this->tenantManager->connect($app);

        $platform = strtolower(trim((string) $request->get('platform', 'web')));
        if (! in_array($platform, ['web', 'flutter', 'backend', 'unifiedpush'], true)) {
            $platform = 'web';
        }

        $topic = trim((string) $request->get('topic', 'announcements'));
        $settings = $app->pushSettings();
        $devicesCount = (int) DB::connection('tenant')->table('push_devices')->count();
        $enabledStatus = $settings['enabled'] ? 'activé' : 'désactivé (pense à l\'activer dans le Dashboard > Push)';
        $vapidStatus = $settings['vapid_public_key'] !== null ? 'configurées' : 'non encore générées (Dashboard > Push > Générer les clés VAPID)';
        $authRequirement = $settings['require_auth_to_register']
            ? 'OUI — un JWT utilisateur (`zb.auth`) est requis lors de `registerDevice()`'
            : 'NON — l\'enregistrement d\'appareil fonctionne avec la clé publique `zb_pub_...`';

        $endpointBase = url('/');
        $unifiedPushTemplate = url("/api/v1/push/unifiedpush/{$app->id}/{device_token}");

        return Response::text(<<<MARKDOWN
Intègre le service souverain **Zenbase Push** (compatible FCM-like sans dépendance Google/Firebase) dans l'application **{$app->name}**.

### Contexte réel de l'application
- **Endpoint Zenbase** : `{$endpointBase}`
- **Statut Zenbase Push** : {$enabledStatus}
- **Clés VAPID (Web Push)** : {$vapidStatus}
- **Authentification requise à l'enregistrement** : {$authRequirement}
- **Appareils actuellement enregistrés** : {$devicesCount}
- **Template UnifiedPush** : `{$unifiedPushTemplate}`
- **Plateforme / cible demandée** : `{$platform}` (`web`, `flutter`, `backend`, `unifiedpush`)
- **Topic d'exemple** : `{$topic}`

### Règle critique de séparation des clés API
- **Côté client (navigateur / PWA / Flutter / mobile)** : utilise **uniquement** la clé publique `zb_pub_...` pour enregistrer l'appareil (`registerWebPush` / `registerDevice`), s'abonner aux topics (`subscribeTopics`) et accuser réception (`pending` / `ack`).
- **Côté serveur / backend tiers** : utilise la **clé dédiée Push (`zb_push_key_...`)** via `X-Zenbase-Push-Key` (ou `Authorization: Bearer zb_push_key_...`) sur `POST /api/v1/push/send` — elle ne donne aucun accès à la base NoSQL ni au Storage.
- **Dans une Web Function PHP Zenbase** : utilise directement `\$context->push->send(...)`, `sendToToken(...)`, `sendToTopic(...)` ou `sendToUser(...)` sans manipuler de clé manuellement.

### Consignes d'implémentation
1. Lis la ressource `zenbase://docs/push` pour les payloads exacts, le format `to` (`token`, `tokens`, `topic`, `user_id`, `all`) et le cycle Store & Forward (`seq` + `ack`).
2. Selon la cible `{$platform}` :
   - `web` : crée `public/zenbase-sw.js` (écoute `push` + `notificationclick`), appelle `zb.push.registerWebPush({ serviceWorkerUrl: '/zenbase-sw.js', deviceName })`, persiste le `token` (`zb_push_...`) en `localStorage`, et abonne l'appareil au topic `{$topic}`.
   - `flutter` : utilise `zenbase_sdk` (`zb.push.registerDevice(platform: 'android')`, `subscribeTopics(['{$topic}'])`, `startListening()` pour recevoir en live + rattraper `pending()` et envoyer `ack()` automatiquement), couplé à `flutter_local_notifications` pour les notifications natives.
   - `backend` : implémente un service d'envoi serveur (Node/PHP/Python ou Web Function `\$context->push`) utilisant `ZENBASE_PUSH_KEY` depuis `.env`, sans jamais l'exposer côté client.
   - `unifiedpush` : documente l'enregistrement `platform: 'unifiedpush'` et le POST webhook sur `{$unifiedPushTemplate}`.
3. Utilise `list_push_devices`, `list_push_topics` et `list_push_messages` pour diagnostiquer la livraison si besoin.
MARKDOWN);
    }

    /**
     * Get the prompt's arguments.
     *
     * @return array<int, Argument>
     */
    public function arguments(): array
    {
        return [
            new Argument(
                name: 'platform',
                description: 'Target integration: web, flutter, backend, or unifiedpush (default: web).',
                required: false,
            ),
            new Argument(
                name: 'topic',
                description: 'Example topic name to subscribe or target (default: announcements).',
                required: false,
            ),
        ];
    }
}
