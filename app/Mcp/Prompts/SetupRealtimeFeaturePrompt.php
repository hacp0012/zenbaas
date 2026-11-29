<?php

namespace App\Mcp\Prompts;

use App\Mcp\Support\McpAppContext;
use App\Modules\Database\Engines\NoSqlDatabaseEngine;
use App\Services\TenantManagerService;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Prompt;
use Laravel\Mcp\Server\Prompts\Argument;

#[Name('setup-realtime-feature')]
#[Description('Guide the agent to wire Zenbase Realtime (Database subscriptions, Presence rooms, or ephemeral Broadcast) in JS/TS or Flutter/Dart using the app\'s real collections and Realtime policy.')]
class SetupRealtimeFeaturePrompt extends Prompt
{
    public function __construct(
        public McpAppContext $context,
        public TenantManagerService $tenantManager,
        public NoSqlDatabaseEngine $databaseEngine,
    ) {}

    /**
     * Handle the prompt request.
     */
    public function handle(Request $request): Response
    {
        $app = $this->context->app();
        $this->tenantManager->connect($app);

        $feature = strtolower(trim((string) $request->get('feature', 'db')));
        if (! in_array($feature, ['db', 'presence', 'broadcast'], true)) {
            $feature = 'db';
        }

        $collection = trim((string) $request->get('collection', ''));
        $framework = trim((string) $request->get('framework', 'React + TypeScript'));

        $settings = $app->realtimeSettings();
        $collections = array_map(
            static fn (array $item): string => (string) $item['name'],
            $this->databaseEngine->listCollections(),
        );
        $collectionsList = $collections !== [] ? implode(', ', $collections) : '(aucune collection créée)';
        $allowedList = $settings['allowed_collections'] !== []
            ? implode(', ', $settings['allowed_collections'])
            : '(toutes les collections autorisées)';

        $enabledStatus = $settings['enabled'] ? 'activé' : 'désactivé (pense à l\'activer dans le Dashboard > Realtime)';
        $authRequirement = $settings['require_auth']
            ? 'OUI — un JWT utilisateur (`zb.auth`) est requis pour obtenir un token Realtime'
            : 'NON — les clients authentifiés par clé publique (`zb_pub_...`) peuvent se connecter';

        $targetHint = $collection !== '' ? "`{$collection}`" : '(à préciser selon le besoin)';
        $endpointBase = url('/');

        return Response::text(<<<MARKDOWN
Implémente une fonctionnalité **Zenbase Realtime** (WebSocket avec fallback automatique SSE) pour l'application **{$app->name}**.

### Contexte réel de l'application
- **Endpoint Zenbase** : `{$endpointBase}`
- **Statut Realtime** : {$enabledStatus}
- **Authentification utilisateur requise** : {$authRequirement}
- **Capacités actives** : DB Events (`{$this->boolLabel($settings['allow_db_events'])}`), Presence (`{$this->boolLabel($settings['allow_presence'])}`), Broadcast (`{$this->boolLabel($settings['allow_broadcast'])}`)
- **Collections autorisées en Realtime** : {$allowedList}
- **Collections existantes** : {$collectionsList}
- **Fonctionnalité demandée** : `{$feature}` (`db` = mutations NoSQL, `presence` = utilisateurs en ligne, `broadcast` = événements éphémères)
- **Collection / canal cible** : {$targetHint}
- **Stack cible** : {$framework}

### Consignes d'implémentation
1. Appelle `get_realtime_status` pour vérifier que le serveur Realtime est configuré et en ligne, et consulte `zenbase://docs/sdk-reference` pour les signatures exactes.
2. Côté client (Web/React/Vue/Flutter), initialise le SDK avec la **clé publique (`zb_pub_...`)** via variable d'environnement — jamais `zb_sec_...`.
3. Selon le mode demandé :
   - `db` : utilise `zb.collection('<name>').subscribe(callback)` (JS/TS) ou `zb.collection('<name>').subscribe(...)` (Dart) et gère proprement `record.created`, `record.updated`, `record.deleted` et `collection.deleted` sans dupliquer l'état local.
   - `presence` : utilise `zb.realtime.channel('presence:<room>').track({ ... }).onPresenceSync(...)` et nettoie l'abonnement (`unsubscribe()`) au démontage.
   - `broadcast` : utilise `zb.realtime.channel('broadcast:<room>').onBroadcast('<event>', cb)` et `.sendBroadcast('<event>', payload)` (ou `\$context->realtime->broadcast(...)` côté Web Function PHP).
4. Gère systématiquement le cycle de vie (`unsubscribe()` au cleanup, reconnexion automatique après reprise réseau et resynchronisation initiale via `getAll()` / `paginate()`).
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
                name: 'feature',
                description: 'Realtime feature to implement: db, presence, or broadcast (default: db).',
                required: false,
            ),
            new Argument(
                name: 'collection',
                description: 'Target collection or room name (optional).',
                required: false,
            ),
            new Argument(
                name: 'framework',
                description: 'Target client stack (e.g. React + TypeScript, Flutter / Dart, Vue 3).',
                required: false,
            ),
        ];
    }

    private function boolLabel(bool $value): string
    {
        return $value ? 'activé' : 'désactivé';
    }
}
