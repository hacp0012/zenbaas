# Plan d'implémentation — Zenbase Push (Service Push 100 % souverain façon FCM)

## Goal Description

Construire **Zenbase Push**, un module de notifications push **100 % autonome et souverain** (zéro dépendance à Google Firebase/FCM ni à aucun SaaS tiers), doté d'une ergonomie développeur inspirée de FCM pour être facilement consommé par des applications clientes et des packages tiers :

1. **Clé serveur Push dédiée (`zb_push_key_...`) par application** : totalement isolée de `zb_sec_...` (donne uniquement le droit d'envoyer des notifications, aucun accès à la base NoSQL, à l'auth ou au stockage), régénérable indépendamment dans le dashboard.
2. **Tokens d'appareils souverains (`zb_push_...`) & Topics** : enregistrement unique par appareil, abonnement à des topics (`orders`, `news`, etc.), ciblage par `token`, `tokens`, `topic`, `user_id` ou `all`.
3. **Double transport souverain + Store & Forward** :
    - **Web / PWA (Chrome, Firefox, Edge, Safari, PWA iOS 16.4+)** : **Web Push VAPID** (RFC 8030/8291/8292) avec paires de clés ECDSA P-256 générées automatiquement par Zenbase et envoyées de manière asynchrone par le serveur Node.js `realtime/` — **fonctionne même navigateur fermé, zéro compte externe**.
    - **Desktop, Android (service persistant) & IoT** : canal dédié `push:<device_token>` sur le serveur Node.js WebSocket/SSE existant + **file persistante Store & Forward** dans la SQLite du tenant (`push_messages` avec `seq` croissant, TTL et accusé de réception `ack` pour rejouer automatiquement tout message manqué hors-ligne).
    - **Passerelle compatible UnifiedPush** : endpoint standard `GET/POST /api/v1/push/up/{deviceToken}` permettant à n'importe quelle app ou package Android **UnifiedPush** d'utiliser Zenbase comme distributeur push.
4. **Écosystème complet** : Dashboard `/dashboard/apps/{app}/push` (façon Firebase Console avec téléchargement de `zenbase-sw.js` prêt à l'emploi), Web Functions `$context->push`, SDK JS/TS (`zb.push`) et SDK Dart/Flutter (`zb.push`).

### Architecture & Flux de livraison

```mermaid
sequenceDiagram
    participant Device as Appareil (Web/PWA, Flutter, Desktop, UnifiedPush)
    participant Laravel as Zenbase API (Laravel 13)
    participant Node as Serveur Realtime/Push (Node.js VPS :6002)
    participant Backend as Backend / Package tiers / Web Function

    Device->>Laravel: POST /api/v1/push/register (X-Zenbase-Api-Key: zb_pub_...)
    Laravel-->>Device: { token: "zb_push_...", device_id, vapid_public_key }
    Device->>Laravel: POST /api/v1/push/topics/subscribe { token, topic: "orders" }

    Note over Backend,Laravel: Envoi via clé dédiée zb_push_key_... (ou $context->push)
    Backend->>Laravel: POST /api/v1/push/send (X-Zenbase-Push-Key: zb_push_key_...)
    Laravel->>Laravel: Persiste dans SQLite tenant (push_messages avec seq + ttl)
    Laravel->>Node: POST /internal/push/deliver (HMAC-SHA256)

    alt Appareil Web / PWA (VAPID)
        Node->>Device: Web Push chiffré RFC 8291 (Service Worker zenbase-sw.js)
    else Appareil WS / SSE / UnifiedPush en ligne
        Node->>Device: push { id, seq, notification, data } sur app:{id}:push:{token}
    else Appareil hors-ligne
        Note over Device,Laravel: Reste "queued" jusqu'au TTL ; rejoué automatiquement à la reconnexion via GET /api/v1/push/pending?since_seq=...
    end
```

---

## User Review Required

> [!IMPORTANT]
> **Nouvelle dépendance à approuver** :
>
> - **Serveur autonome `realtime/package.json`** : ajout de `web-push` (`^3.6.7`) et `@types/web-push` (`^3.6.4`) pour le chiffrement RFC 8291 et la signature VAPID RFC 8292 vers les endpoints push des navigateurs. C'est un package pur JavaScript (aucune compilation C++ requise).
> - **Laravel (`composer.json`), SDK JS/TS et SDK Dart** : **0 nouvelle dépendance** (la génération des clés VAPID ECDSA P-256 utilise l'extension PHP `openssl` déjà présente ; le chiffrement de la clé privée VAPID en base utilise `Illuminate\Support\Facades\Crypt`).

> [!IMPORTANT]
> **Nouvelle migration base centrale** :
> Ajout d'une colonne indexée nullable unique `push_key` (`string`, `zb_push_key_...`) sur la table `apps` (`database/migrations/2026_11_29_000002_add_push_key_to_apps_table.php`) afin de résoudre l'application cible en O(1) lors d'un appel `POST /api/v1/push/send` authentifié uniquement par `X-Zenbase-Push-Key`.

> [!NOTE]
> **Isolation de sécurité sur les canaux Push** :
>
> - `zb_push_key_...` ne donne **aucun accès** aux routes `/api/v1/collections/*`, `/api/v1/auth/*`, `/api/v1/storage/*`, `/api/v1/functions/*` ou `/mcp` — elle est strictement scopée à l'envoi de notifications.
> - Côté WebSocket/SSE, un appareil client ne peut s'abonner qu'à son **propre** canal `push:<device_token>` (validé via le claim `push_device_token` embarqué dans son ticket Realtime signé). Un appareil A ne peut jamais écouter les notifications d'un appareil B.
> - La clé privée VAPID est stockée chiffrée (`Crypt::encryptString`) dans `apps.settings.push.vapid_private_key_encrypted` et n'est jamais exposée aux API publiques ni au frontend Dashboard.

---

## Proposed Changes

### 1. Base Centrale, Modèle `App` & Tables Tenant SQLite

#### [NEW] [2026_11_29_000002_add_push_key_to_apps_table.php](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/database/migrations/2026_11_29_000002_add_push_key_to_apps_table.php)

Ajoute `string('push_key')->nullable()->unique()->after('secret_key')` sur `apps`.

#### [MODIFY] [App.php](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/app/Models/App.php) & [AppFactory.php](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/database/factories/AppFactory.php)

- Ajouter `push_key` dans `#[Fillable(...)]`, `App::generatePushKey()` (`'zb_push_key_'.Str::random(40)`), génération automatique dans `booted()`, et helper `$app->ensurePushKey(): string` (backfill transparent pour les apps existantes).
- Ajouter `App::defaultPushSettings()`, `App::pushSettings()` et `$app->vapidPrivateKey(): ?string` :
    - `enabled` (false par défaut)
    - `require_auth_to_register` (false par défaut)
    - `allow_secret_key_send` (true par défaut)
    - `allow_public_key_send` (false par défaut)
    - `allow_web_push` (true)
    - `allow_ws_push` (true)
    - `allow_unifiedpush` (true)
    - `default_ttl_seconds` (86400, borné `[60, 2419200]`)
    - `max_devices` (10000, borné `[1, 100000]`)
    - `vapid_subject` (`mailto:push@zenbase.local`)
    - `vapid_public_key` (`?string`)

#### [MODIFY] [TenantManagerService.php](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/app/Services/TenantManagerService.php)

Ajouter 3 tables isolées dans `ensureSchemaInitialized()` :

- `push_devices` (`id`, `token` unique `zb_push_...`, `user_id` nullable indexé, `platform`, `device_name`, `subscription_json`, `metadata`, `last_seq_acked`, `last_seen_at`, `created_at`, `updated_at`)
- `push_topics` (`id`, `device_id`, `topic`, `created_at`, index unique `['device_id', 'topic']`)
- `push_messages` (`id`, `seq` indexé, `batch_id`, `device_id`, `device_token`, `title`, `body`, `icon`, `click_action`, `data`, `priority`, `status`, `transport_used`, `error_message`, `expires_at`, `delivered_at`, `acked_at`, `created_at`)

---

### 2. Module Laravel `app/Modules/Push/` & Sécurité

#### [NEW] [VapidKeyGenerator.php](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/app/Modules/Push/Services/VapidKeyGenerator.php)

- Génère une paire de clés ECDSA `prime256v1` au format **VAPID RFC 8292** (`public_key`: 65 octets `0x04||X||Y` en Base64URL, `private_key`: 32 octets `d` en Base64URL) en PHP OpenSSL pur (zéro package Composer).
- Méthode `ensureVapidKeysForApp(App $app, bool $forceRegenerate = false): array{public_key: string, private_key: string}` stockant la clé privée chiffrée via `Crypt::encryptString()`.

#### [NEW] [PushService.php](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/app/Modules/Push/Services/PushService.php)

Service métier central (multi-tenant strict sur connexion `tenant`) :

- `registerDevice(App $app, array $input, ?TenantUser $user = null): array` : crée ou met à jour un `push_device` avec un token `zb_push_...` (vérifie le quota `max_devices`).
- `unregisterDevice(string $token): bool`
- `subscribeTopics(string $token, array $topics): array` / `unsubscribeTopics(string $token, array $topics): array`
- `getPendingMessages(string $token, int $sinceSeq = 0, int $limit = 50): array` : retourne les messages non expirés (`expires_at > now()`) et non acquittés (`status IN ('queued', 'delivered')` et `seq > sinceSeq`), met à jour `last_seen_at`.
- `acknowledgeMessages(string $token, array $messageIds = [], ?int $upToSeq = null): int` : marque `acked`, renseigne `acked_at` et met à jour `last_seq_acked`.
- `send(App $app, array $payload): array` :
    - Cibles supportées : `to.token`, `to.tokens` (max 500), `to.topic`, `to.user_id`, ou `to.all: true`.
    - Insère les `push_messages` en SQLite avec `seq` monotone et `expires_at = now() + ttl`.
    - Appelle `POST {internal_url}/internal/push/deliver` (signé HMAC-SHA256) sur le serveur Node.js :
        - Marque `delivered` les messages livrés instantanément sur WS/SSE ou acceptés par Web Push VAPID.
        - Supprime automatiquement les appareils Web Push retournés en `404/410 Gone` (abonnement navigateur révoqué).
        - Conserve en `queued` les messages pour appareils WS/SSE hors-ligne (Store & Forward).
- `deliverUnifiedPush(string $deviceToken, string $rawBody, string $contentType): array` : trouve l'app + appareil correspondant au token `zb_push_...` pour la passerelle UnifiedPush, persiste le message et pousse en live via Node.js.
- `pruneExpiredMessages(): int` : nettoyage des messages expirés.

#### [NEW] [AuthenticatePushSender.php](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/app/Http/Middleware/AuthenticatePushSender.php)

Middleware `zenbase.pushsender` enregistré dans [bootstrap/app.php](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/bootstrap/app.php) :

- Vérifie `X-Zenbase-Push-Key` / `Bearer zb_push_key_...` → résout l'`App` directement via `push_key` (rôle `'push_key'`).
- À défaut, vérifie `X-Zenbase-Api-Key` / `Bearer zb_sec_...` (si `allow_secret_key_send`) ou `zb_pub_...` (si `allow_public_key_send`).
- Bloque propriétaire suspendu (`403`), incrémente `api_calls_count`, connecte le tenant SQLite (`TenantManagerService::connect($app)`).

#### [NEW] [PushApiController.php](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/app/Modules/Push/Http/Controllers/PushApiController.php) & [MODIFY] [api.php](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/routes/api.php)

Routes API v1 :

- Sous `zenbase.apikey` + `throttle:zenbase-push` :
    - `GET    /api/v1/push/config`
    - `POST   /api/v1/push/register`
    - `DELETE /api/v1/push/devices/{token}`
    - `POST   /api/v1/push/topics/subscribe`
    - `POST   /api/v1/push/topics/unsubscribe`
    - `GET    /api/v1/push/pending`
    - `POST   /api/v1/push/ack`
- Sous `zenbase.pushsender` + `throttle:zenbase-push` :
    - `POST   /api/v1/push/send`
- Passerelle UnifiedPush (sous `zenbase.cors` + `throttle:zenbase-push`, authentifiée par le token cryptographique `zb_push_...` dans l'URL conformément à la spec UnifiedPush) :
    - `GET    /api/v1/push/up/{app}/{deviceToken}` → `{"unifiedpush":{"version":1}}`
    - `POST   /api/v1/push/up/{app}/{deviceToken}` → persiste + livre en temps réel sur `push:<deviceToken>`

#### [MODIFY] [RealtimeTokenService.php](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/app/Modules/Realtime/Services/RealtimeTokenService.php) & [RealtimeApiController.php](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/app/Modules/Realtime/Http/Controllers/RealtimeApiController.php)

- Accepter optionnellement `push_token` (`zb_push_...`) dans `POST /api/v1/realtime/token` (vérifié dans `push_devices` du tenant courant) pour embarquer `perms.push: true` et `push_device_token` dans le ticket signé HMAC — autorisant l'appareil à écouter exclusivement son propre canal `push:<device_token>` même si les autres capacités Realtime (DB/Presence/Broadcast) sont désactivées.

#### [NEW] [FunctionPushService.php](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/app/Modules/Functions/Services/FunctionPushService.php) & [MODIFY] [ZenbaseFunctionContext.php](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/app/Modules/Functions/Services/ZenbaseFunctionContext.php), [FunctionRunnerService.php](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/app/Modules/Functions/Services/FunctionRunnerService.php), [zenbase-stubs.php](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/resources/stubs/zenbase-stubs.php)

- Exposer `$context->push->send(...)`, `sendToToken(...)`, `sendToTopic(...)`, `sendToUser(...)` (limite 10 appels par exécution).

---

### 3. Extension du Serveur Node.js (`realtime/`)

#### [MODIFY] [realtime/package.json](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/realtime/package.json)

Ajouter `web-push` (`^3.6.7`) et `@types/web-push` (`^3.6.4`).

#### [NEW] [web-push-sender.ts](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/realtime/src/push/web-push-sender.ts)

- Utilise `web-push` avec les clés VAPID de l'application passées par Laravel dans le payload signé HMAC de `/internal/push/deliver`.
- Exécute les envois Web Push en parallèle (concurrence bornée à 20), distingue les succès (`201`), les abonnements révoqués (`404` / `410` → retournés dans `gone_tokens` pour purge automatique en base) et les erreurs temporaires.

#### [MODIFY] [types.ts](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/realtime/src/types.ts), [token.ts](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/realtime/src/auth/token.ts), [hub.ts](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/realtime/src/core/hub.ts), [ws-handler.ts](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/realtime/src/transports/ws-handler.ts), [internal-api.ts](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/realtime/src/transports/internal-api.ts)

- Ajouter le type de canal `'push'` (`push:<device_token>` → interne `app:{app_id}:push:{device_token}`) accessible en **WebSocket** et en **SSE**.
- Isolation stricte : un client ne peut s'abonner à `push:<token>` que si `claims.perms.push === true` ET (`claims.role === 'secret'` OU `claims.push_device_token === token`).
- Ajouter l'endpoint interne signé HMAC `POST /internal/push/deliver` qui :
    1. Tente la livraison temps réel sur `app:{app_id}:push:{device_token}` pour chaque cible WS/SSE/Android/Desktop/UnifiedPush (`delivered_live_ids` vs `offline_ids`).
    2. Déclenche l'envoi Web Push VAPID pour chaque cible `web` (`webpush_sent_ids`, `gone_tokens`, `failed`).
    3. Retourne le bilan structuré à Laravel pour mise à jour immédiate des statuts dans `push_messages`.

---

### 4. Dashboard Client (`/dashboard/apps/{app}/push`)

#### [NEW] [AppPushController.php](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/app/Http/Controllers/Dashboard/AppPushController.php)

Protégé par `AuthorizesAppOwnership` (`ensureAppOwnership` → `404`) :

- `update(Request, App)` → `PUT /dashboard/apps/{app}/push` (active/désactive Push, génère automatiquement les clés VAPID à la première activation, enregistre les réglages).
- `regeneratePushKey(Request, App)` → `POST /dashboard/apps/{app}/push/regenerate-key`
- `regenerateVapidKeys(Request, App)` → `POST /dashboard/apps/{app}/push/regenerate-vapid`
- `downloadServiceWorker(Request, App)` → `GET /dashboard/apps/{app}/push/service-worker.js` (sert un `zenbase-sw.js` prêt à déposer dans `public/`).
- `sendTestNotification(Request, App)` → `POST /dashboard/apps/{app}/push/test-send`
- `destroyDevice(Request, App, string $deviceId)` → `DELETE /dashboard/apps/{app}/push/devices/{deviceId}`

#### [MODIFY] [ClientAppController.php](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/app/Http/Controllers/Dashboard/ClientAppController.php), [web.php](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/routes/web.php), [client-app-sidebar.tsx](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/resources/js/components/client-app-sidebar.tsx), [auth.ts](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/resources/js/types/auth.ts)

- Ajouter l'onglet **Push Notifications** (`Bell` icon + badge `On` / `Off`) dans la sidebar de l'application.
- Exposer `push_settings` et `push_key` dans le contexte applicatif.

#### [NEW] [push.tsx](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/resources/js/pages/client/apps/push.tsx)

Page Inertia v3 + React 19 + Wayfinder :

1. **KPIs** : Appareils enregistrés, Topics actifs, Messages livrés / en attente, Statut serveur Node.js.
2. **Identifiants Push** : Clé serveur dédiée (`zb_push_key_...` masquée + copier + régénérer), Clé publique VAPID (+ copier + régénérer) et téléchargement direct de `zenbase-sw.js`.
3. **Configuration** : Activation, transports (Web Push VAPID, WS/SSE, UnifiedPush), autorisations d'envoi (`zb_sec_`, `zb_pub_`), `require_auth_to_register`, TTL par défaut et quota d'appareils.
4. **Console d'envoi test** (façon Firebase Console : cibler `token`, `topic`, `user_id` ou `all`, titre, corps, icône, `click_action`, `data` JSON).
5. **Appareils, Topics & Historique des livraisons** : gestion/révocation d'appareils + log des derniers envois avec statuts (`queued` / `delivered` / `acked` / `failed`).
6. **Snippets prêts à l'emploi** : JS/TS SDK, Service Worker `zenbase-sw.js`, Dart/Flutter SDK, API HTTP externe (`zb_push_key_...`), Web Function PHP et UnifiedPush.

---

### 5. SDKs JS/TS & Dart/Flutter (Intégration façon FCM)

#### [NEW] [push.ts](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/sdks/js-ts/src/modules/push.ts) & [MODIFY] [index.ts](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/sdks/js-ts/src/index.ts), [types/index.ts](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/sdks/js-ts/src/types/index.ts), [http-client.ts](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/sdks/js-ts/src/core/http-client.ts)

- Ajouter `pushKey?: string` optionnel dans `ZenbaseConfig` (permet aux packages/backends tiers d'initialiser `new Zenbase({ endpoint, pushKey: 'zb_push_key_...' })` sans clé API générale !).
- `zb.push` :
    - `getConfig()`
    - `getToken({ transport?: 'auto' | 'web' | 'ws' | 'sse', serviceWorkerPath?: '/zenbase-sw.js', deviceName?, metadata? })`
    - `subscribeToTopic(topic)` / `unsubscribeFromTopic(topic)`
    - `onMessage(callback)` (écoute `push:<token>` via `zb.realtime`, rejoue automatiquement les messages manqués via `/push/pending?since_seq=...` et envoie `ack` !)
    - `getPendingMessages(sinceSeq?)` / `ack(messageIds)`
    - `send(options)` (utilisant `pushKey` ou `apiKey`)
    - `unregister()`

#### [NEW] [push_models.dart](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/sdks/dart/lib/src/models/push_models.dart), [push_module.dart](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/sdks/dart/lib/src/modules/push_module.dart) & [MODIFY] [zenbase_config.dart](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/sdks/dart/lib/src/core/zenbase_config.dart), [http_client.dart](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/sdks/dart/lib/src/core/http_client.dart), [zenbase_client.dart](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/sdks/dart/lib/src/zenbase_client.dart), [zenbase_sdk.dart](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/sdks/dart/lib/zenbase_sdk.dart)

- Ajouter `pushKey` optionnel sur `ZenbaseConfig`.
- `zb.push` (miroir de `FirebaseMessaging`) :
    - `getToken({ deviceName, platform, unifiedPushEndpoint, metadata })` (persiste le token `zb_push_...` dans `tokenStorage` pour stabilité entre redémarrages)
    - `subscribeToTopic(topic)` / `unsubscribeFromTopic(topic)`
    - `onMessage` (`Stream<ZenbasePushMessage>`) + démarrage de l'écoute WS/SSE avec replay automatique Store & Forward et `ack`
    - `send(...)`, `getPendingMessages()`, `ack(...)`, `unregister()`

---

## Verification Plan

### Automated Tests

1. **Serveur Node.js (`realtime/`)** :
    - Ajouter `realtime/tests/push.test.ts` vérifiant : isolation stricte `push:<token>` (Device A ne peut pas écouter Device B), livraison live WS & SSE via `/internal/push/deliver`, reporting `offline_ids` quand déconnecté, et validation du module `web-push-sender` (mock `sendNotification` pour succès + `410 Gone`).
    ```powershell
    npm --prefix realtime run typecheck
    npm --prefix realtime test
    npm --prefix realtime run build
    ```
2. **Laravel Pest Feature Tests** :
    - [NEW] `tests/Feature/PushApiTest.php` : génération VAPID, `POST /api/v1/push/register`, topics, `POST /api/v1/push/send` avec clé dédiée `zb_push_key_...` (et vérification que `zb_push_key_...` est rejetée sur `/api/v1/collections`), règles `allow_secret_key_send` / `allow_public_key_send`, purge des appareils `410 Gone`, passerelle UnifiedPush (`GET` discovery + `POST` delivery).
    - [NEW] `tests/Feature/PushStoreAndForwardTest.php` : livraison offline (`queued`), récupération via `GET /api/v1/push/pending?since_seq=...`, acquittement `POST /api/v1/push/ack`, expiration TTL, et ticket Realtime scopé `push_device_token`.
    - [NEW] `tests/Feature/PushWebFunctionTest.php` : `$context->push->sendToUser(...)` et `sendToTopic(...)` + limite par invocation.
    - [NEW] `tests/Feature/DashboardPushTest.php` : propriétaire vs `404` intrus, sauvegarde settings + auto-génération VAPID, rotation `zb_push_key_`, téléchargement `zenbase-sw.js`, envoi test.
    ```powershell
    php artisan test --compact tests/Feature/PushApiTest.php tests/Feature/PushStoreAndForwardTest.php tests/Feature/PushWebFunctionTest.php tests/Feature/DashboardPushTest.php
    ```
3. **Qualité PHP, Frontend & SDKs** :
    ```powershell
    php artisan wayfinder:generate --with-form --no-interaction
    vendor/bin/pint --dirty --format agent
    vendor/bin/phpstan analyse app/Modules/Push app/Modules/Realtime app/Modules/Functions app/Http/Middleware/AuthenticatePushSender.php app/Http/Controllers/Dashboard/AppPushController.php app/Http/Controllers/Dashboard/ClientAppController.php app/Models/App.php app/Services/TenantManagerService.php app/Providers/ZenbaseServiceProvider.php
    npm run types:check
    npx vp check --fix resources/js/pages/client/apps/push.tsx resources/js/components/client-app-sidebar.tsx resources/js/types/auth.ts
    npm run build
    npm --prefix sdks/js-ts run typecheck && npm --prefix sdks/js-ts run build
    dart analyze sdks/dart && (cd sdks/dart && dart test)
    ```

### Manual Verification

1. Ouvrir `/dashboard/apps/{app}/push`, activer **Zenbase Push** : vérifier la génération automatique de la clé serveur `zb_push_key_...` et de la paire VAPID, puis télécharger `zenbase-sw.js`.
2. Enregistrer un appareil depuis un navigateur (Web Push) ou via l'SDK JS/TS en mode WS, s'abonner au topic `orders`, puis envoyer une notification depuis la **Console d'envoi test** du dashboard.
3. Tester le mode **Store & Forward** : couper le client WS, envoyer 2 notifications via `curl` avec `X-Zenbase-Push-Key: zb_push_key_...`, reconnecter le client et vérifier le replay immédiat + le passage du statut de `queued` à `acked` dans l'historique du dashboard.
