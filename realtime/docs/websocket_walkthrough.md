# Walkthrough — Zenbase Realtime (Node.js WebSocket & SSE)

L'ensemble du système **Zenbase Realtime** (DB Realtime, Presence, Broadcast, WebSocket + SSE) a été implémenté et vérifié de bout en bout.

---

## Changements réalisés

### 1. Configuration Plateforme & Modèle `App`

- [zenbase.php](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/config/zenbase.php) & [.env.example](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/.env.example) : ajout de `ZENBASE_REALTIME_ENABLED`, `ZENBASE_REALTIME_PUBLIC_URL`, `ZENBASE_REALTIME_INTERNAL_URL`, `ZENBASE_REALTIME_SECRET`, `ZENBASE_REALTIME_TOKEN_TTL` et `ZENBASE_REALTIME_PUBLISH_TIMEOUT_MS`.
- [App.php](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/app/Models/App.php) : ajout de `defaultRealtimeSettings()` et `realtimeSettings()` (désactivé par défaut, configurable par application : `allow_db_events`, `allow_presence`, `allow_broadcast`, `require_auth`, `allowed_collections`, `max_connections`, `max_payload_kb`).
- [TenantManagerService.php](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/app/Services/TenantManagerService.php) : exposition de `currentApp()` lors de `connect($app)` et nettoyage lors de `deleteDatabase($app)`.
- [ZenbaseServiceProvider.php](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/app/Providers/ZenbaseServiceProvider.php) : enregistrement des singletons `RealtimeTokenService` / `RealtimePublisherService` et du rate limiter `zenbase-realtime`.

### 2. Module Laravel Realtime, Hooks DB & Web Functions

- [RealtimeTokenService.php](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/app/Modules/Realtime/Services/RealtimeTokenService.php) : génération et vérification de tickets compacts signés **HMAC-SHA256** (`app_id`, `role`, `user`, `perms`, `limits`, `origins`, `ws_url`, `sse_url`).
- [RealtimePublisherService.php](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/app/Modules/Realtime/Services/RealtimePublisherService.php) : publication non bloquante via `defer()` vers `/internal/publish` (signé `X-Zenbase-Timestamp` + `X-Zenbase-Signature`), purge automatique des payloads binaires `data` sur les champs `__type: "blob"`, et interrogation des métriques live `/internal/stats`.
- [RealtimeApiController.php](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/app/Modules/Realtime/Http/Controllers/RealtimeApiController.php) & [api.php](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/routes/api.php) :
    - `POST /api/v1/realtime/token`
    - `POST /api/v1/realtime/broadcast`
- [NoSqlDatabaseEngine.php](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/app/Modules/Database/Engines/NoSqlDatabaseEngine.php) : émission automatique des événements `record.created`, `record.updated`, `record.deleted` et `collection.deleted` pour toutes les mutations (API v1, Dashboard, MCP, Web Functions).
- [FunctionRealtimeService.php](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/app/Modules/Functions/Services/FunctionRealtimeService.php), [ZenbaseFunctionContext.php](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/app/Modules/Functions/Services/ZenbaseFunctionContext.php), [FunctionRunnerService.php](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/app/Modules/Functions/Services/FunctionRunnerService.php) & [zenbase-stubs.php](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/resources/stubs/zenbase-stubs.php) : exposition de `$context->realtime->broadcast($channel, $event, $payload)` avec quota par exécution et autocomplétion IDE.

### 3. Serveur Node.js Autonome (`realtime/`)

- Service TypeScript/Node.js autonome prêt pour déploiement sur VPS :
    - [server.ts](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/realtime/src/server.ts), [index.ts](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/realtime/src/index.ts), [token.ts](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/realtime/src/auth/token.ts)
    - [hub.ts](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/realtime/src/core/hub.ts), [presence.ts](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/realtime/src/core/presence.ts), [filters.ts](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/realtime/src/core/filters.ts), [rate-limiter.ts](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/realtime/src/core/rate-limiter.ts)
    - [ws-handler.ts](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/realtime/src/transports/ws-handler.ts) (`/ws`), [sse-handler.ts](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/realtime/src/transports/sse-handler.ts) (`/sse`), [internal-api.ts](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/realtime/src/transports/internal-api.ts) (`/internal/publish`, `/internal/stats`, `/health`)
    - Modèles de déploiement VPS : [Dockerfile](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/realtime/Dockerfile), [Caddyfile.example](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/realtime/deploy/Caddyfile.example), [nginx.conf.example](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/realtime/deploy/nginx.conf.example), [zenbase-realtime.service](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/realtime/deploy/zenbase-realtime.service).

### 4. Dashboard Client (`/dashboard/apps/{app}/realtime`)

- [AppRealtimeController.php](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/app/Http/Controllers/Dashboard/AppRealtimeController.php), [ClientAppController.php](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/app/Http/Controllers/Dashboard/ClientAppController.php), [web.php](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/routes/web.php)
- [realtime.tsx](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/resources/js/pages/client/apps/realtime.tsx), [client-app-sidebar.tsx](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/resources/js/components/client-app-sidebar.tsx), [auth.ts](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/resources/js/types/auth.ts)
- Inclut : statut/métriques live du serveur Node.js, formulaire de configuration par application, **Inspecteur Live WebSocket & SSE** (abonnement, Presence en direct, test Broadcast client/serveur, journal JSON) et snippets JS/TS, Dart/Flutter, SSE et Web Functions.

### 5. SDKs JS/TS & Dart/Flutter

- **JS/TS (`sdks/js-ts/`)** : [realtime.ts](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/sdks/js-ts/src/modules/realtime.ts), [database.ts](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/sdks/js-ts/src/modules/database.ts) (`collection(...).where(...).subscribe(...)`), [types/index.ts](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/sdks/js-ts/src/types/index.ts), [index.ts](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/sdks/js-ts/src/index.ts).
- **Dart/Flutter (`sdks/dart/`)** : [realtime_models.dart](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/sdks/dart/lib/src/models/realtime_models.dart), [realtime_module.dart](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/sdks/dart/lib/src/modules/realtime_module.dart), [database_module.dart](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/sdks/dart/lib/src/modules/database_module.dart), [zenbase_client.dart](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/sdks/dart/lib/src/zenbase_client.dart), [zenbase_sdk.dart](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/sdks/dart/lib/zenbase_sdk.dart), [pubspec.yaml](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/sdks/dart/pubspec.yaml).

---

## Résultats de validation

| Vérification                         | Commande                                                                                                                                                                                      | Résultat                                                                                                           |
| :----------------------------------- | :-------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | :----------------------------------------------------------------------------------------------------------------- |
| **Serveur Node.js (tests)**          | `npm --prefix realtime test`                                                                                                                                                                  | **6/6 passés** (health, auth/CORS, isolation + filtres DB, Presence, Broadcast + limites, SSE + `/internal/stats`) |
| **Serveur Node.js (build)**          | `npm --prefix realtime run build`                                                                                                                                                             | **OK** (`dist/` compilé sans erreur)                                                                               |
| **Laravel Feature Tests (Pest)**     | `php artisan test --compact tests/Feature/RealtimeApiTest.php tests/Feature/RealtimeDatabaseEventsTest.php tests/Feature/RealtimeWebFunctionTest.php tests/Feature/DashboardRealtimeTest.php` | **11/11 passés** (73 assertions)                                                                                   |
| **PHP Formatting (Pint)**            | `vendor/bin/pint --dirty --format agent`                                                                                                                                                      | **Passé**                                                                                                          |
| **PHP Static Analysis (PHPStan L7)** | `vendor/bin/phpstan analyse ...`                                                                                                                                                              | **0 erreur** dans tous les fichiers Realtime / Functions / Dashboard / App / Services ajoutés ou modifiés          |
| **Wayfinder**                        | `php artisan wayfinder:generate --with-form --no-interaction`                                                                                                                                 | **OK**                                                                                                             |
| **Frontend TypeScript & Lint**       | `npm run types:check` & `npx vp check --fix ...`                                                                                                                                              | **0 erreur, 0 warning**                                                                                            |
| **Frontend Vite Build**              | `npm run build`                                                                                                                                                                               | **OK** (`realtime-BbWw6tFN.js` inclus au manifest)                                                                 |
| **SDK JS/TS**                        | `npm --prefix sdks/js-ts run typecheck && npm --prefix sdks/js-ts run build`                                                                                                                  | **OK**                                                                                                             |
| **SDK Dart/Flutter**                 | `dart pub --directory=sdks/dart get && dart analyze sdks/dart && dart test`                                                                                                                   | **0 issue** d'analyse, **9/9 tests passés**                                                                        |

---

## Démarrage rapide (Local ou VPS Node.js)

1. Configurer le même secret partagé dans `.env` (Laravel) et `realtime/.env` :
    ```env
    ZENBASE_REALTIME_ENABLED=true
    ZENBASE_REALTIME_PUBLIC_URL=http://localhost:6002
    ZENBASE_REALTIME_INTERNAL_URL=http://127.0.0.1:6002
    ZENBASE_REALTIME_SECRET=votre-secret-aleatoire-fort
    ```
2. Démarrer le serveur Realtime Node.js :
    ```bash
    cd realtime
    npm run build
    npm start
    ```
3. Ouvrir `/dashboard/apps/{app}/realtime`, activer Realtime pour votre application, puis utiliser l'**Inspecteur Live** pour tester WebSocket, SSE, Presence et Broadcast.

## Pour tester immédiatement en local ou déployer sur VPS Node.js

1. Renseigne le même ZENBASE_REALTIME_SECRET dans .env (ZENBASE_REALTIME_ENABLED=true) et dans realtime/.env (copié depuis realtime/.env.example).
2. Lance le serveur Node.js avec `npm --prefix realtime start` (ou déploie le dossier realtime/ sur ton VPS avec le realtime/Dockerfile, realtime/deploy/Caddyfile.example ou realtime/deploy/zenbase-realtime.service).
3. Ouvre l'onglet Realtime (WS / SSE) d'une application dans le dashboard, active le module et teste en direct via l'Inspecteur Live.
