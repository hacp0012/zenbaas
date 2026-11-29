# Plan d'implémentation — Zenbase Realtime (Node.js WebSocket + SSE)

## Goal Description

Ajouter un module **Realtime** complet et multi-tenant à **Zenbase**, offrant :

1. **DB Realtime** : diffusion temps réel des mutations (`record.created`, `record.updated`, `record.deleted`, `collection.deleted`) sur les collections NoSQL SQLite, en **WebSocket** et en **SSE**.
2. **Presence** : suivi temps réel des utilisateurs/clients connectés dans des salons (`presence:<room>`), avec `sync`, `join`, `update`, `leave` et nettoyage automatique sur déconnexion.
3. **Broadcast** : messagerie éphémère à faible latence (`broadcast:<room>`) client ↔ client (via WebSocket) et serveur → clients (via API REST ou Web Functions PHP `$context->realtime->broadcast(...)`).
4. **Isolation & Sécurité par application** : désactivé par défaut (même philosophie que le serveur MCP), configurable par application depuis le dashboard client (`/dashboard/apps/{app}/realtime`), avec tickets signés HMAC-SHA256 et transport interne Laravel → Node.js non bloquant via `defer()`.
5. **Déploiement VPS Node.js natif** : service autonome dans `realtime/` (Node.js 22+ / TypeScript / `ws`), pouvant tourner aussi bien sur le même VPS que Laravel que sur un VPS Node.js dédié séparé sans accès aux fichiers SQLite.

### Architecture globale

```mermaid
sequenceDiagram
    participant Client as Client (SDK JS/TS, Dart ou Dashboard)
    participant Laravel as Zenbase API (Laravel 13)
    participant Node as Serveur Realtime (Node.js VPS :6002)

    Client->>Laravel: POST /api/v1/realtime/token (X-Zenbase-Api-Key + optionnel zb_token_)
    Laravel->>Laravel: Vérifie API key, CORS, suspension, realtimeSettings()
    Laravel-->>Client: { token (HMAC JWT), ws_url, sse_url, expires_at }

    Client->>Node: WS /ws?token=... (ou GET /sse?token=...&channels=db:todos)
    Node->>Node: Vérifie signature HMAC, exp, Origin, quota max_connections
    Node-->>Client: connected { connection_id, app_id }

    Note over Laravel,Node: Mutation DB (API v1, Dashboard, MCP ou Web Function)
    Laravel->>Laravel: NoSqlDatabaseEngine::create/update/delete
    Laravel--)Node: defer() -> POST /internal/publish (signé HMAC-SHA256)
    Node->>Client: event db (filtré par app:{id}:db:{collection} + filtres optionnels)

    Note over Client,Node: Presence & Broadcast (100% géré en mémoire par Node.js)
    Client->>Node: presence.track / broadcast
    Node-->>Client: presence.sync|join|update|leave / broadcast
```

---

## User Review Required

> [!IMPORTANT]
> **Nouvelles dépendances à valider avant exécution** :
>
> - **Serveur autonome `realtime/`** (dossier isolé avec son propre `package.json`, n'affecte pas le `package.json` racine de Laravel) : `ws` (+ `@types/ws`, `typescript`, `tsx` en devDependencies). Aucun compilateur C++ natif requis (fonctionne identiquement sous Windows en dev et Linux sur VPS).
> - **SDK Dart (`sdks/dart/pubspec.yaml`)** : ajout de `web_socket_channel: ^3.0.1` (package officiel Dart permettant un support WebSocket unifié Flutter Web, iOS, Android, Desktop et Dart CLI).
> - **SDK JS/TS (`sdks/js-ts/package.json`)** : **0 nouvelle dépendance** (utilise `WebSocket` natif navigateur / Node 22+ et `fetch` streaming pour SSE, avec injection optionnelle d'une classe `WebSocket` custom dans `ZenbaseConfig` pour Node < 22).
> - **Laravel (`composer.json`)** : **0 nouvelle dépendance PHP** (signature HMAC-SHA256 et tokens compacts en PHP natif via `hash_hmac`, client HTTP natif `Illuminate\Support\Facades\Http`, `defer()` natif Laravel).

> [!WARNING]
> **Sémantique des événements DB avec `defer()`** :
> L'envoi Laravel → Node.js via `defer()` s'exécute juste après l'envoi de la réponse HTTP au client appelant, avec un timeout court (1,5 s par défaut) et capture silencieuse des erreurs réseau (log warning uniquement). Cela garantit qu'une indisponibilité temporaire du VPS Node.js **ne bloque ni ne fait jamais échouer** une requête CRUD sur Zenbase.

> [!NOTE]
> **Sécurité des données diffusées** :
>
> - Tous les canaux sont isolés côté serveur Node.js par préfixe forcé `app:{app_id}:` issu du ticket signé (impossible d'écouter une autre application).
> - Les champs binaires Zenbase (`__type: "blob"`) sont automatiquement expurgés de leur payload `data` Base64 avant publication temps réel (seules les métadonnées `mime_type`, `name`, `size`, `omitted: true` sont diffusées).

---

## Proposed Changes

### 1. Configuration Plateforme & Modèle `App` (Laravel)

#### [MODIFY] [zenbase.php](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/config/zenbase.php)

Ajouter la section `realtime` :

```php
'realtime' => [
    'enabled' => filter_var(env('ZENBASE_REALTIME_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
    'public_url' => rtrim((string) env('ZENBASE_REALTIME_PUBLIC_URL', 'http://localhost:6002'), '/'),
    'internal_url' => rtrim((string) env('ZENBASE_REALTIME_INTERNAL_URL', 'http://127.0.0.1:6002'), '/'),
    'secret' => (string) env('ZENBASE_REALTIME_SECRET', ''),
    'token_ttl_seconds' => max(30, (int) env('ZENBASE_REALTIME_TOKEN_TTL', 300)),
    'publish_timeout_ms' => max(200, (int) env('ZENBASE_REALTIME_PUBLISH_TIMEOUT_MS', 1500)),
    'default_max_connections' => max(1, (int) env('ZENBASE_REALTIME_DEFAULT_MAX_CONNECTIONS', 100)),
    'default_max_payload_kb' => max(1, (int) env('ZENBASE_REALTIME_DEFAULT_MAX_PAYLOAD_KB', 32)),
],
```

#### [MODIFY] [.env.example](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/.env.example)

Ajouter les variables documentées `ZENBASE_REALTIME_ENABLED`, `ZENBASE_REALTIME_PUBLIC_URL`, `ZENBASE_REALTIME_INTERNAL_URL`, `ZENBASE_REALTIME_SECRET`, `ZENBASE_REALTIME_TOKEN_TTL`.

#### [MODIFY] [App.php](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/app/Models/App.php)

Ajouter `defaultRealtimeSettings()` et `realtimeSettings()` sur le modèle exact de `mcpSettings()` (stockage dans `apps.settings['realtime']`, aucune migration SQL requise) :

```php
/**
 * @return array{
 *     enabled: bool,
 *     allow_db_events: bool,
 *     allow_presence: bool,
 *     allow_broadcast: bool,
 *     require_auth: bool,
 *     allowed_collections: array<int, string>,
 *     max_connections: int,
 *     max_payload_kb: int
 * }
 */
public function realtimeSettings(): array
```

Valeurs par défaut : `enabled: false`, `allow_db_events: true`, `allow_presence: true`, `allow_broadcast: true`, `require_auth: false`, `allowed_collections: []` (vide = toutes les collections), `max_connections: 100` (borné `[1, 10000]`), `max_payload_kb: 32` (borné `[1, 256]`).

#### [MODIFY] [ZenbaseServiceProvider.php](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/app/Providers/ZenbaseServiceProvider.php)

- Enregistrer les singletons `RealtimeTokenService` et `RealtimePublisherService`.
- Enregistrer le rate limiter `zenbase-realtime` (réutilisant le bucket `api_per_minute` ou un bucket dédié par IP/app).

---

### 2. Module Backend Laravel `app/Modules/Realtime/` & Hooks DB / Functions

#### [NEW] [RealtimeTokenService.php](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/app/Modules/Realtime/Services/RealtimeTokenService.php)

- Génère et vérifie des tokens compacts signés HMAC-SHA256 (`base64url(header).base64url(payload).base64url(sig)`).
- Claims embarqués : `iss: 'zenbase'`, `iat`, `exp`, `app_id`, `role` (`'public' | 'secret'`), `user` (`id`, `email`, `name` si `TenantUser` présent), `perms` (`db`, `presence`, `broadcast`, `allowed_collections`), `limits` (`max_connections`, `max_payload_bytes`), `origins` (liste des origines `AppCors` lorsque `role === 'public'`).
- Calcule automatiquement `ws_url` (`ws://` / `wss://` + `/ws`) et `sse_url` (`http://` / `https://` + `/sse`) à partir de `config('zenbase.realtime.public_url')`.

#### [NEW] [RealtimePublisherService.php](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/app/Modules/Realtime/Services/RealtimePublisherService.php)

- `isServerConfigured(): bool` : vérifie `enabled && secret !== '' && internal_url !== ''`.
- `publishDbEvent(App $app, string $event, string $collection, ?array $record = null, ?string $recordId = null): void` :
    - Court-circuite immédiatement si le serveur n'est pas configuré ou si `! $app->realtimeSettings()['enabled'] || ! $app->realtimeSettings()['allow_db_events']`.
    - Respecte `allowed_collections` si non vide.
    - Nettoie récursivement tout champ `__type === 'blob'` (retire `data`, ajoute `omitted: true`).
    - Planifie l'envoi HTTP `POST {internal_url}/internal/publish` via `defer()` (avec en-têtes `X-Zenbase-Timestamp` et `X-Zenbase-Signature: sha256=...`).
- `publishBroadcast(App $app, string $channel, string $event, array $payload): bool` :
    - Valide la taille du payload (`max_payload_kb`), l'identifiant du channel (`^[a-zA-Z0-9_.:-]{1,64}$`) et publie vers `/internal/publish`.
- `fetchAppStats(App $app): ?array` :
    - Interroge `GET {internal_url}/internal/stats?app_id={id}` (signé HMAC, timeout 1 s) pour le Dashboard. Retourne `null` proprement si le serveur Node.js est injoignable.

#### [NEW] [RealtimeApiController.php](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/app/Modules/Realtime/Http/Controllers/RealtimeApiController.php)

- `issueToken(Request $request): JsonResponse` → `POST /api/v1/realtime/token`
    - Vérifie config serveur (`503` si Realtime désactivé sur la plateforme), `$app->realtimeSettings()['enabled']` (`403` si désactivé sur l'app), `require_auth` (`401` si `role === 'public'` et aucun `current_tenant_user`).
    - Retourne l'enveloppe standard Zenbase `{ data: { token, ws_url, sse_url, expires_at, capabilities }, error: null }`.
- `broadcast(Request $request): JsonResponse` → `POST /api/v1/realtime/broadcast`
    - Valide `channel`, `event`, `payload`, vérifie `enabled`, `allow_broadcast`, `require_auth` et `max_payload_kb`, puis publie via `RealtimePublisherService`.

#### [MODIFY] [api.php](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/routes/api.php)

Ajouter le bloc `// Module Realtime (WebSocket / SSE Tickets & Server Broadcast)` dans le groupe `v1` (`zenbase.apikey`, `throttle:zenbase-realtime`) :

- `POST realtime/token` → `RealtimeApiController@issueToken` (`api.v1.realtime.token`)
- `POST realtime/broadcast` → `RealtimeApiController@broadcast` (`api.v1.realtime.broadcast`)

#### [MODIFY] [TenantManagerService.php](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/app/Services/TenantManagerService.php)

- Conserver `private ?App $currentApp = null;` lors de `connect(App $app)` (et le réinitialiser si `deleteDatabase($app)` concerne l'app courante).
- Exposer `public function currentApp(): ?App`.

#### [MODIFY] [NoSqlDatabaseEngine.php](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/app/Modules/Database/Engines/NoSqlDatabaseEngine.php)

- Injecter `?TenantManagerService $tenantManager = null` et `?RealtimePublisherService $realtimePublisher = null` (optionnels avec fallback `app()->make(...)` pour rétrocompatibilité totale avec les tests existants).
- Émettre les événements DB Realtime après réussite SQLite :
    - `create()` → `record.created`
    - `update()` → `record.updated`
    - `delete()` → `record.deleted` (avec `record_id`)
    - `deleteCollection()` → `collection.deleted`
- Tous les canaux d'écriture existants (API v1, Dashboard, MCP, Web Functions) bénéficient ainsi automatiquement du Realtime sans duplication.

#### [NEW] [FunctionRealtimeService.php](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/app/Modules/Functions/Services/FunctionRealtimeService.php)

- Exposé via `$context->realtime` dans les Web Functions PHP.
- Méthode `broadcast(string $channel, string $event, array $payload = []): bool` (garde-fou : max 10 broadcasts par invocation, vérification `enabled` + `allow_broadcast` + taille max payload).

#### [MODIFY] [ZenbaseFunctionContext.php](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/app/Modules/Functions/Services/ZenbaseFunctionContext.php) & [FunctionRunnerService.php](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/app/Modules/Functions/Services/FunctionRunnerService.php) & [zenbase-stubs.php](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/resources/stubs/zenbase-stubs.php)

- Ajouter `public FunctionRealtimeService $realtime;` au contexte des fonctions et documenter la classe `RealtimeContext` dans les stubs IntelliSense.

---

### 3. Serveur Autonome Node.js Realtime (`realtime/`)

Projet TypeScript autonome et léger, déployable tel quel sur un VPS Node.js (Linux/Docker/PM2/systemd) :

```
realtime/
├── package.json
├── tsconfig.json
├── .env.example
├── Dockerfile
├── deploy/
│   ├── Caddyfile.example
│   ├── nginx.conf.example
│   └── zenbase-realtime.service
├── src/
│   ├── index.ts              # Point d'entrée HTTP + WS + shutdown gracieux (SIGTERM/SIGINT)
│   ├── config.ts             # Validation env (PORT, HOST, ZENBASE_REALTIME_SECRET, etc.)
│   ├── auth/
│   │   └── token.ts          # Vérification HMAC-SHA256 tokens clients & requêtes /internal/*
│   ├── core/
│   │   ├── hub.ts            # Registre multi-tenant (connexions WS/SSE, rooms, quotas app)
│   │   ├── presence.ts       # État Presence par room app:{id}:presence:{room} + diff join/update/leave
│   │   ├── filters.ts        # Évaluation des filtres DB (=, !=, >, >=, <, <=, contains, in)
│   │   └── rate-limiter.ts   # Fenêtre glissante par connexion (messages/sec)
│   ├── transports/
│   │   ├── ws-handler.ts     # WebSocket /ws (heartbeat ping/pong 30s, subscribe, broadcast, presence)
│   │   ├── sse-handler.ts    # SSE /sse (X-Accel-Buffering: no, keepalive 25s, lecture db:* / broadcast:*)
│   │   └── internal-api.ts   # POST /internal/publish, GET /internal/stats, GET /health
│   └── types.ts              # Types stricts protocole client/serveur/interne
└── tests/
    └── realtime.test.ts      # Suite complète `node --test` (auth, isolation, DB, Presence, Broadcast, SSE, quotas)
```

#### Protocole WebSocket (`/ws?token=<signed_token>`)

- **Messages Client → Serveur** :
    - `{ "type": "subscribe", "channel": "db:messages", "record_id"?: "...", "filters"?: [{ "field": "room_id", "operator": "==", "value": "42" }] }`
    - `{ "type": "subscribe", "channel": "presence:room-42", "state"?: { "name": "Alice", "status": "online" } }`
    - `{ "type": "subscribe", "channel": "broadcast:room-42" }`
    - `{ "type": "unsubscribe", "channel": "..." }`
    - `{ "type": "presence.track", "channel": "presence:room-42", "state": { ... } }`
    - `{ "type": "presence.untrack", "channel": "presence:room-42" }`
    - `{ "type": "broadcast", "channel": "broadcast:room-42", "event": "typing", "payload": { ... }, "self"?: false }`
    - `{ "type": "ping" }`
- **Messages Serveur → Client** :
    - `connected`, `subscribed`, `unsubscribed`, `pong`, `error`
    - `db`: `{ "type": "db", "channel": "db:messages", "event": "record.created", "collection": "messages", "record_id": "...", "record": { ... }, "timestamp": "..." }`
    - `broadcast`: `{ "type": "broadcast", "channel": "broadcast:room-42", "event": "typing", "payload": { ... }, "sender": { "connection_id": "...", "user_id": "..." }, "timestamp": "..." }`
    - `presence.sync` / `presence.join` / `presence.update` / `presence.leave`

#### Endpoint SSE (`/sse?token=<signed_token>&channels=db:messages,db:notifications`)

- En-têtes : `Content-Type: text/event-stream`, `Cache-Control: no-cache, no-transform`, `Connection: keep-alive`, `X-Accel-Buffering: no`, + headers CORS dynamiques vérifiés contre les `origins` du token.
- Supporte l'écoute `db:<collection>` (avec filtre optionnel `record_id` via `db:<collection>:<record_id>`) et `broadcast:<room>` en lecture seule.
- Envoie `: keepalive\n\n` toutes les 25 secondes et des événements typés (`event: record.created\ndata: {...}\n\n`).

---

### 4. Dashboard Client (`/dashboard/apps/{app}/realtime`)

#### [NEW] [AppRealtimeController.php](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/app/Http/Controllers/Dashboard/AppRealtimeController.php)

Utilise `AuthorizesAppOwnership` (`$this->ensureAppOwnership($request, $app)` → `404` pour les non-propriétaires) :

- `update(Request $request, App $app): RedirectResponse` → `PUT /dashboard/apps/{app}/realtime` (met à jour `settings.realtime`).
- `issueInspectorToken(Request $request, App $app): JsonResponse` → `POST /dashboard/apps/{app}/realtime/token` (génère un ticket éphémère pour la console live intégrée au dashboard).
- `sendTestBroadcast(Request $request, App $app): JsonResponse` → `POST /dashboard/apps/{app}/realtime/broadcast` (envoie un événement Broadcast test depuis le dashboard).

#### [MODIFY] [ClientAppController.php](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/app/Http/Controllers/Dashboard/ClientAppController.php) & [web.php](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/routes/web.php)

- Ajouter `ClientAppController::realtime(Request $request, App $app): Response` rendant `client/apps/realtime` avec `app`, `realtimeSettings`, `realtimeServer` (`configured`, `online`, `public_url`, `ws_url`, `sse_url`, `stats`), et `collections`.
- Exposer `realtime_settings` dans la sérialisation d'`app` partagée avec le layout client (comme `mcp_settings`).
- Enregistrer les routes `dashboard.apps.realtime`, `dashboard.apps.realtime.update`, `dashboard.apps.realtime.token`, `dashboard.apps.realtime.broadcast`.

#### [MODIFY] [client-app-sidebar.tsx](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/resources/js/components/client-app-sidebar.tsx) & [auth.ts](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/resources/js/types/auth.ts)

- Ajouter le type `ZenbaseRealtimeSettings` et `ZenbaseRealtimeServerStatus` dans `resources/js/types/auth.ts`.
- Ajouter l'entrée de menu **Realtime** (`Radio` icon) dans la sidebar d'application avec badge `On` / `Off`.

#### [NEW] [realtime.tsx](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/resources/js/pages/client/apps/realtime.tsx)

Page Inertia v3 + React 19 + Wayfinder + shadcn/ui :

1. **Carte Statut Serveur & Métriques live** : état du serveur Node.js (En ligne / Hors ligne / Non configuré), connexions WS/SSE actives, salons actifs, membres Presence.
2. **Formulaire de configuration par app** (`useForm` + Wayfinder) : activer/désactiver Realtime, toggles DB Events / Presence / Broadcast / Authentification requise, sélection de la whitelist de collections, limites `max_connections` & `max_payload_kb`.
3. **Inspecteur Live (WebSocket / SSE)** : bouton Connexion/Déconnexion, abonnement rapide à `db:<collection>`, `presence:<room>`, `broadcast:<room>`, envoi de message Broadcast test, liste des membres Presence en direct, flux chronologique des événements JSON reçus.
4. **Exemples d'intégration** (`PrismCodeBlock`) : onglets JS/TS SDK, Dart/Flutter SDK, SSE natif, Web Function PHP.

---

### 5. SDK JavaScript / TypeScript (`sdks/js-ts/`)

#### [NEW] [realtime.ts](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/sdks/js-ts/src/modules/realtime.ts)

- `RealtimeModule` :
    - Gestion de connexion unique multiplexée WebSocket (`connect()`, `disconnect()`, `getStatus()`, `onStatusChange()`).
    - Obtention automatique et rafraîchissement du ticket via `POST /api/v1/realtime/token`, reconnexion avec backoff exponentiel et ré-abonnement automatique à tous les channels actifs.
    - API fluide par channel : `zb.realtime.channel('broadcast:chat')` / `zb.realtime.channel('presence:lobby')` / `zb.realtime.channel('db:messages')` avec `.onDb(...)`, `.onBroadcast(...)`, `.onPresence(...)`, `.track(...)`, `.untrack()`, `.send(...)`, `.subscribe()`, `.unsubscribe()`.
    - Support SSE dédié : `zb.realtime.subscribeSse(channels, callback)` (utilisant `EventSource` navigateur ou streaming `fetch` pour compatibilité universelle).
    - `zb.realtime.broadcast(channel, event, payload)` via REST (`/api/v1/realtime/broadcast`) pour les usages serveur sans socket persistante.

#### [MODIFY] [database.ts](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/sdks/js-ts/src/modules/database.ts), [index.ts](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/sdks/js-ts/src/index.ts), [types/index.ts](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/sdks/js-ts/src/types/index.ts)

- Ajouter `zb.realtime` sur `Zenbase` et option `webSocket?: typeof WebSocket` dans `ZenbaseConfig`.
- Ajouter `.subscribe(callback, options?)` sur `CollectionQueryBuilder` pour écouter directement une collection (en transmettant automatiquement les filtres `.where(...)` déjà chaînés !).

---

### 6. SDK Dart / Flutter (`sdks/dart/`)

#### [MODIFY] [pubspec.yaml](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/sdks/dart/pubspec.yaml)

Ajouter `web_socket_channel: ^3.0.1`.

#### [NEW] [realtime_models.dart](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/sdks/dart/lib/src/models/realtime_models.dart) & [realtime_module.dart](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/sdks/dart/lib/src/modules/realtime_module.dart)

- `RealtimeModule` :
    - Connexion WebSocket cross-platform (`WebSocketChannel.connect`), reconnexion exponentielle avec renouvellement de ticket, `Stream<RealtimeConnectionStatus> statusStream`.
    - `RealtimeChannel` : `dbStream`, `broadcastStream`, `presenceStream`, `track(state)`, `untrack()`, `send(event, payload)`, `subscribe()`, `unsubscribe()`.
    - Support SSE via `http.Client.send(http.Request('GET', uri))` streamé (`subscribeSse(...)`), compatible mobile, desktop et web.
    - `broadcast(channel, event, payload)` via REST.

#### [MODIFY] [database_module.dart](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/sdks/dart/lib/src/modules/database_module.dart), [zenbase_client.dart](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/sdks/dart/lib/src/zenbase_client.dart), [zenbase_sdk.dart](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/sdks/dart/lib/zenbase_sdk.dart)

- Exposer `zb.realtime`, ajouter `collection('...').subscribe(...)`, et fermer proprement la connexion temps réel dans `zb.dispose()`.

---

## Verification Plan

### Automated Tests

1. **Serveur Node.js Realtime (`realtime/`)** :

    ```powershell
    cd realtime
    npm install
    npm run typecheck
    npm test
    npm run build
    ```

    Couvre : vérification HMAC des tickets (valide, expiré, altéré, origine CORS refusée), isolation stricte entre `app_A` et `app_B`, publication `/internal/publish` → réception WS et SSE avec filtres, Presence (`sync`, `join`, `update`, `leave` + déconnexion brutale), Broadcast + limites de taille/rate-limit, quota `max_connections` et `/internal/stats`.

2. **Backend Laravel (Pest v5)** :
    - [NEW] `tests/Feature/RealtimeApiTest.php` (tickets, `403` app désactivée, `401` `require_auth`, `503` serveur non configuré, `POST /api/v1/realtime/broadcast`, isolation & validation).
    - [NEW] `tests/Feature/RealtimeDatabaseEventsTest.php` (hooks `create` / `update` / `delete` / `deleteCollection` sur `NoSqlDatabaseEngine`, signature HMAC envoyée, stripping des champs `blob`, whitelist `allowed_collections`, résilience si le serveur Realtime échoue).
    - [NEW] `tests/Feature/RealtimeWebFunctionTest.php` (`$context->realtime->broadcast(...)`, respect des permissions app et quota par invocation).
    - [NEW] `tests/Feature/DashboardRealtimeTest.php` (accès propriétaire vs `404` non-propriétaire, sauvegarde réglages, génération de ticket inspecteur, rendu Inertia).

    ```powershell
    php artisan test --compact tests/Feature/RealtimeApiTest.php tests/Feature/RealtimeDatabaseEventsTest.php tests/Feature/RealtimeWebFunctionTest.php tests/Feature/DashboardRealtimeTest.php
    ```

3. **Qualité PHP & Frontend Laravel** :

    ```powershell
    php artisan wayfinder:generate --with-form --no-interaction
    vendor/bin/pint --dirty --format agent
    vendor/bin/phpstan analyse app/Modules/Realtime app/Modules/Database app/Modules/Functions app/Http/Controllers/Dashboard app/Models/App.php app/Services/TenantManagerService.php app/Providers/ZenbaseServiceProvider.php
    npm run types:check
    npx vp check --fix resources/js/pages/client/apps/realtime.tsx resources/js/components/client-app-sidebar.tsx resources/js/types/auth.ts
    npm run build
    ```

4. **SDKs** :
    ```powershell
    cd sdks/js-ts && npm run typecheck && npm run build
    cd sdks/dart && dart pub get && dart analyze && dart test
    ```

### Manual Verification

1. Lancer Laravel (`composer dev`) et le serveur Realtime (`cd realtime && npm start`) avec le même `ZENBASE_REALTIME_SECRET` dans `.env` et `realtime/.env`.
2. Ouvrir `/dashboard/apps/{app}/realtime`, activer Realtime pour l'application et vérifier que le statut affiche **En ligne**.
3. Dans l'**Inspecteur Live** du dashboard :
    - Se connecter en **WebSocket**, s'abonner à `db:tasks`, puis créer/modifier/supprimer un document depuis `/dashboard/apps/{app}/database` (dans un autre onglet) et vérifier l'arrivée instantanée des événements `record.created` / `record.updated` / `record.deleted`.
    - Ouvrir un deuxième onglet sur `presence:lobby` et vérifier `presence.sync`, `presence.join`, `presence.update` puis `presence.leave` à la fermeture de l'onglet.
    - Envoyer un événement **Broadcast** et vérifier sa réception instantanée.
    - Tester la bascule sur le transport **SSE** dans l'inspecteur et vérifier la réception des événements DB.
