# Plan d'Allègement et de Montée en Charge — Zenbase

Ce document formalise l'analyse d'architecture et la feuille de route en **3 paliers** pour rendre **Zenbase** plus léger, réduire la latence par requête HTTP et lui permettre d'encaisser des milliers d'utilisateurs et de connexions simultanées.

> **Contrainte d'architecture retenue :**
> La **base centrale reste en SQLite (`database/database.sqlite` en mode WAL)** — aucune migration vers MySQL ou PostgreSQL.
> L'objectif est de **supprimer les écritures et lectures répétitives sur SQLite** dans le chemin critique (*hot path*) de l'API grâce à **Redis** (cache + buffers d'écriture asynchrones + rate limiting), afin que SQLite ne reçoive plus que des écritures rares ou regroupées par lots (*batch transactions*).

---

## 1. Diagnostic du chemin critique actuel (API v1 / MCP / Push)

Aujourd'hui, avant même le coût de démarrage de Laravel, chaque appel HTTP vers `/api/v1/*` déclenche plusieurs opérations lourdes et synchrones :

1. **Vérification du schéma SQLite tenant à chaque requête**
   - `App\Services\TenantManagerService::connect()` exécute `DB::purge('tenant')` puis `ensureSchemaInitialized()`.
   - Cette méthode lance plus d'une douzaine de requêtes `hasTable()` / `hasColumn()` sur le fichier SQLite du tenant **à chaque requête HTTP**.
2. **Résolution d'application et CORS sans cache**
   - `DynamicCors`, `VerifyApiKey`, `AuthenticatePushSender` et `AuthenticateMcpApp` interrogent la table centrale `apps` (+ `users` + `app_cors`) à chaque appel.
3. **Incrémentation synchrone de `api_calls_count` sur SQLite central**
   - `VerifyApiKey`, `AuthenticatePushSender` et `AuthenticateMcpApp` exécutent `$app->increment('api_calls_count')` en synchrone sur chaque requête.
   - Sous forte concurrence, cet `UPDATE` permanent sur la base centrale SQLite crée une contention de verrous d'écriture.
4. **Journalisation synchrone (`AppLog`) + purge aléatoire + notification HTTP**
   - `RecordAppActivityLog::terminate()` appelle `AppLogService::record()`, qui exécute un `INSERT` synchrone dans `app_logs`, déclenche un `DELETE` de purge 1 fois sur 20 (`pruneForApp`), et appelle le service `DashboardRealtimeService` dans le cycle de la requête HTTP.
5. **Cache et Rate Limiter sur SQLite par défaut**
   - Si `CACHE_STORE=database` reste actif en production, chaque vérification de rate-limit (`throttle:zenbase-*`) et lecture de `PlatformSetting` ajoute encore des lectures/écritures dans la base centrale SQLite.

---

## 2. Feuille de route en 3 paliers

### Palier 1 — Alléger le *hot path* actuel avec Redis (Prioritaire — Gains x5 à x10)

Sans changer la structure globale du projet ni toucher à SQLite central :

1. **Schéma tenant versionné (`PRAGMA user_version`)**
   - Marquer chaque base SQLite tenant avec une constante de version de schéma (`PRAGMA user_version = N`) et mémoriser en mémoire/cache les bases déjà vérifiées.
   - Éviter le `DB::purge('tenant')` redondant lorsque la connexion `tenant` pointe déjà sur le même fichier SQLite.
   - Résultat : de **~14 requêtes de métadonnées par appel** à **0–1**.
2. **Cache des métadonnées d'application (Clés API, propriétaire, CORS)**
   - Créer un service dédié (`AppGatewayCacheService`) stockant des **tableaux simples** (compatibles avec `cache.serializable_classes = false` de Laravel 13) dans le store de cache (`redis` en prod, `array` en tests).
   - Mutualiser la résolution entre `DynamicCors`, `VerifyApiKey`, `AuthenticatePushSender` et `AuthenticateMcpApp`.
   - Invalidation automatique via les événements Eloquent sur `App`, `AppCors` et `User` (suspension, expiration, quotas, rotation de clés).
3. **Buffer Redis pour `AppLog` (journalisation asynchrone par lots)**
   - En mode `redis`, `AppLogService::record()` prépare et assainit l'entrée puis fait un simple `RPUSH` dans une liste Redis bornée (`zenbase:buffer:app_logs`), sans bloquer la réponse HTTP et sans verrouiller SQLite central.
   - Une commande Artisan (`zenbase:flush-buffers`, planifiée dans le scheduler et dotée d'un mode `--daemon` optionnel) dépile les entrées par paquets atomiques (ex. 250–500 logs) et les insère en **une seule transaction SQLite** (`AppLog::insert(...)`), puis lance `pruneForApp()` et la notification Dashboard Realtime **une seule fois par application touchée**.
   - Fallback transparent en écriture directe (`sync`) si le driver est configuré en `sync` ou si Redis est momentanément indisponible.
4. **Buffer Redis pour le compteur `api_calls_count`**
   - Remplacer `$app->increment('api_calls_count')` sur le chemin critique par un `HINCRBY` Redis (`zenbase:buffer:api_calls`) en $O(1)$.
   - La même commande `zenbase:flush-buffers` lit et réinitialise atomiquement les deltas Redis puis met à jour `apps.api_calls_count` en une seule transaction SQLite groupée.
5. **Configuration recommandée en production (SQLite central + Redis)**
   - Conserver `DB_CONNECTION=sqlite` (mode `WAL`, `synchronous=NORMAL`, `busy_timeout=5000`).
   - Passer `CACHE_STORE=redis` (qui accélère automatiquement le `RateLimiter`, `PlatformSetting` et le cache passerelle) et activer `ZENBASE_BUFFER_DRIVER=redis`.

---

### Palier 2 — Supprimer le coût de boot de Laravel : Laravel Octane (FrankenPHP / Swoole)

Une fois le Palier 1 en place, le principal coût restant par requête sera le boot de PHP-FPM/Laravel.

- **Objectif** : garder Laravel booté en RAM dans un pool de workers persistants via **Laravel Octane + FrankenPHP** (binaire Go unique) ou **Swoole**.
- **Points de vigilance spécifiques à Zenbase avant activation** :
  - Passer `TenantManagerService` de `singleton` à `scoped` dans `ZenbaseServiceProvider` (car il stocke `private ?App $currentApp = null`).
  - Purger/détacher proprement la connexion `tenant` en fin de requête (hook Octane `RequestTerminated`) afin d'éviter toute fuite inter-tenant et limiter le nombre de descripteurs de fichiers SQLite ouverts.
  - Vérifier que les caches statiques en mémoire (ex. `TenantManagerService`) restent bornés (LRU ou taille max).

---

### Palier 3 — Architecture Control Plane / Data Plane (Processus légers dédiés)

Pour passer à une échelle encore supérieure (dizaines de milliers de connexions simultanées, empreinte RAM minimale) sans tomber dans la complexité de 10 microservices :

| Couche | Responsabilités | Implémentation |
| :--- | :--- | :--- |
| **Control Plane** | Dashboard Inertia/React, comptes, gestion des apps/clés, facturation, documentation, OAuth MCP | **Laravel** (haute productivité métier, trafic modéré) |
| **Connexions & Compute** | WebSockets, SSE, Presence, Push, exécution des Web Functions JS | **Serveur léger autonome `realtime/`** (déjà en place en Node.js/TS, évolutif vers Bun/Go) |
| **Data Plane API** *(optionnel à terme)* | `/api/v1/collections/*`, `/api/v1/auth/*`, évaluation des règles NoSQL | Petit service compilé (**Go** ou **Node/Bun**) lisant directement `storage/app/tenants/app_{id}.sqlite` + cache Redis des apps |
| **Stockage / Médias** | Distribution de fichiers et variantes d'images | **Nginx / Caddy (`X-Accel-Redirect`)** ou stockage objet (S3/R2 avec URLs signées) |

---

## 3. Plan détaillé d'implémentation du Palier 1

### Fichiers à créer
- `app/Services/AppGatewayCacheService.php` : résolution cachée (tableaux simples sans sérialisation de classes) d'une `App` + statut `User` + origines `AppCors` par `public_key`, `secret_key` ou `push_key`, avec helpers d'invalidation ciblée.
- `app/Services/RedisWriteBufferService.php` : gestion des deux buffers Redis :
  - Liste Redis bornée pour les entrées `AppLog` (`pushAppLog`, `popAppLogsBatch`).
  - Hash Redis pour les compteurs `api_calls_count` (`incrementApiCalls`, `drainApiCallCounts`).
  - Exécution atomique (script Lua Redis pour pop/drain sans perte entre workers) + gestion propre des pannes Redis avec fallback.
- `app/Console/Commands/FlushZenbaseBuffersCommand.php` : commande `php artisan zenbase:flush-buffers` (`--batch=500`, `--max-batches=20`, `--daemon`, `--sleep=2`) qui vide les buffers Redis dans la base centrale SQLite en transactions groupées, exécute `pruneForApp()` par app touchée et notifie le dashboard.
- Tests Pest dédiés :
  - `tests/Feature/TenantSchemaCachingTest.php`
  - `tests/Feature/AppGatewayCacheTest.php`
  - `tests/Feature/RedisWriteBufferTest.php`

### Fichiers à modifier
- `config/zenbase.php` & `.env.example` : ajout de la section `performance` (`gateway_cache_ttl_seconds`, `buffer_driver` (`sync`|`redis`), `redis_connection`, `app_logs_buffer_key`, `app_logs_buffer_max_size`, `api_calls_buffer_key`, `flush_batch_size`).
- `app/Services/TenantManagerService.php` : ajout de `TENANT_SCHEMA_VERSION`, vérification via `PRAGMA user_version` + cache mémoire borné, évitement des `DB::purge('tenant')` inutiles quand la connexion courante est déjà sur le bon fichier SQLite.
- `app/Services/AppLogService.php` : utilisation du buffer Redis en mode `redis` (préparation + `pushAppLog`) avec fallback `sync`, et exposition d'une méthode `insertBatch()` utilisée par `zenbase:flush-buffers` pour l'insertion groupée en une seule transaction SQLite + `pruneForApp()` + notification Realtime dédupliquée.
- `app/Http/Middleware/DynamicCors.php`, `VerifyApiKey.php`, `AuthenticatePushSender.php`, `AuthenticateMcpApp.php` :
  - Utilisation de `AppGatewayCacheService` pour résoudre l'application, le propriétaire et les origines CORS sans requêter SQLite central.
  - Utilisation de `RedisWriteBufferService::recordApiCall($app)` au lieu de `$app->increment('api_calls_count')`.
- `app/Models/App.php`, `app/Models/AppCors.php`, `app/Models/User.php` : hooks `saved` / `deleted` pour invalider instantanément le cache passerelle dès qu'une clé, une règle CORS, un paramètre ou une suspension change.
- `app/Providers/ZenbaseServiceProvider.php` : enregistrement des nouveaux services (`AppGatewayCacheService`, `RedisWriteBufferService`).
- `routes/console.php` : planification de `zenbase:flush-buffers` toutes les minutes (`everyMinute()->withoutOverlapping()`).

### Vérifications prévues après implémentation
1. `vendor/bin/pint --dirty --format agent`
2. `vendor/bin/phpstan analyse` sur tous les fichiers créés/modifiés (niveau 7)
3. `php artisan test --compact` sur les nouveaux tests + les suites existantes (API v1, Auth, CORS, Logs, MCP, Push, Multi-tenancy) pour confirmer zéro régression.
