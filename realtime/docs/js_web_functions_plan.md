# Plan d'Implémentation — Web Functions JavaScript via Node.js `worker_threads`

## Goal Description

Ajouter le support natif des **Web Functions JavaScript (async/await)** dans Zenbase en réutilisant le serveur Node.js existant (`realtime/`) via le module natif **`node:worker_threads`**, tout en conservant le support des Web Functions PHP existantes derrière une architecture multi-runtime propre (`FunctionRuntimeInterface`) permettant un retrait futur de PHP sans rupture.

L'objectif est de garantir :

1. **Zéro impact sur la stabilité de Realtime (WebSocket/SSE)** : exécution hors de l'event loop principal dans des `worker_threads` bornés en mémoire (`resourceLimits`), en concurrence (sémaphore) et en temps CPU (`worker.terminate()` sur timeout strict).
2. **Parité fonctionnelle complète de `context`** (`database`, `storage`, `auth`, `env`, `mail`, `http`, `realtime`, `push`) en réutilisant directement `ZenbaseFunctionContext` côté Laravel (isolation SQLite, quotas Storage, anti-SSRF, rate limits Mail/HTTP/Push, logs unifiés).
3. **Zéro deadlock en développement local (`php artisan serve`) comme en production (PHP-FPM)** grâce à un protocole RPC **Suspend / Resume** initié uniquement par Laravel (aucun callback HTTP entrant de Node.js vers Laravel).
4. **Expérience développeur complète** : choix du runtime (`PHP 8.5` / `JavaScript`) dans l'éditeur Monaco, autocomplétion IntelliSense TypeScript (`zenbase-functions.d.ts`), import/export `.js`, support des outils MCP (`upsert_function`, `list_functions`, `get_function_code`, `invoke_function`).

---

## User Review Required

> [!IMPORTANT]
> **Protocole RPC Suspend/Resume (sans callback HTTP vers Laravel)**
> Dans `composer.json`, `composer run dev` utilise `php artisan serve` (monothread sous Windows). Si Node.js faisait des requêtes HTTP _entrantes_ vers Laravel pendant que Laravel attend la réponse de Node.js, cela provoquerait un **deadlock systématique**.
> Le plan utilise donc un protocole **Suspend / Resume** : Laravel appelle `/internal/functions/start`, reçoit immédiatement soit le résultat final (`completed`), soit un lot d'appels `context.*` (`rpc_batch`), les exécute en mémoire via `ZenbaseFunctionContext`, puis rappelle `/internal/functions/resume`. Cela fonctionne aussi bien sur `php artisan serve`, PHP-FPM, Octane et dans les tests Pest (`Http::fake()`), sans exposer aucune route RPC interne sur Laravel.

> [!WARNING]
> **Modèle de sécurité `worker_threads`**
> Comme discuté, `worker_threads` natif n'est pas un isolate V8 complet à lui seul. Ce plan applique une **défense en profondeur** à 4 couches :
>
> 1. **Validation statique** du code JS côté Laravel (à l'enregistrement) **et** côté Node.js (avant exécution) bloquant `require`, `import`, `process`, `globalThis`, `eval`, `Function`, `child_process`, `fs`, `worker_threads`, `constructor.constructor`, etc.
> 2. **Environnement isolé** : `new Worker(..., { env: {}, resourceLimits: { maxOldGenerationSizeMb: 64, maxYoungGenerationSizeMb: 16, stackSizeMb: 4 } })` — le worker ne reçoit **aucune variable d'environnement de l'hôte** (notamment pas `ZENBASE_REALTIME_SECRET`).
> 3. **Sandbox `vm.createContext`** à l'intérieur du worker avec un global minimal et figé (pas de `process`, `require`, `fetch`, `Buffer` non sûr ; seul `console` capturé + `event` + `context` + standards JS/JSON/URL/TextEncoder/crypto Web).
> 4. **Timeout matériel + limite de concurrence** : arrêt forcé `worker.terminate()` après `5000 ms` et plafond d'exécutions simultanées (ex. 4 workers max) afin de préserver les connexions WebSocket/SSE.

---

## Open Questions

> [!NOTE]
> Avant de lancer l'implémentation, confirmez si ces choix par défaut vous conviennent :
>
> 1. **Contrat de signature des Web Functions JS :**
>     ```js
>     export default async function (event, context) {
>         const name = event.payload?.name ?? "Zenbase";
>         const record = await context.database.collection("events").create({
>             greeting: `Bonjour, ${name} !`,
>             user_id: context.auth.id(),
>         });
>         return { status: 200, data: { ok: true, record } };
>     }
>     ```
>     _(Nous accepterons également `async function handler(event, context)` / `return async (event, context) => ...` en normalisant `export default` avant exécution dans le worker.)_
> 2. **Runtime par défaut à la création dans l'éditeur :** faut-il proposer **JavaScript** par défaut pour les nouvelles fonctions (en conservant PHP sélectionnable pour la rétrocompatibilité), ou garder **PHP** par défaut pour l'instant ?

---

## Architecture Globale

```mermaid
sequenceDiagram
    participant Client as SDK / Dashboard / MCP
    participant Laravel as Laravel (FunctionRunnerService)
    participant Node as Node.js Server (/internal/functions/*)
    participant Worker as node:worker_threads (env: {}, resourceLimits)

    Client->>Laravel: POST /api/v1/functions/{name}/invoke
    Laravel->>Laravel: Dispatch par runtime (php vs js) + validateCode()
    Laravel->>Laravel: Construit ZenbaseFunctionContext en mémoire (tenant SQLite connecté)
    Laravel->>Node: POST /internal/functions/start (HMAC-SHA256, code, event, env, auth)
    Node->>Worker: Lance Worker + vm.createContext(sandbox)
    alt Fonction pure (sans appel context.* async)
        Worker-->>Node: { type: "result", value, logs }
        Node-->>Laravel: { state: "completed", status, data, logs, duration_ms }
    else Fonction appelle await context.database / storage / http / mail / push / realtime
        Worker-->>Node: { type: "rpc_batch", calls: [{ id, module, method, args }] }
        Node-->>Laravel: { state: "rpc_batch", session_id, calls }
        Laravel->>Laravel: Exécute chaque appel sur ZenbaseFunctionContext (quotas, anti-SSRF, SQLite)
        Laravel->>Node: POST /internal/functions/resume (HMAC, session_id, results)
        Node->>Worker: Résout les Promises en attente
        Worker-->>Node: { type: "result", value, logs }
        Node-->>Laravel: { state: "completed", status, data, logs, duration_ms }
    end
    Laravel->>Laravel: Enregistre function_logs + app_logs unifiés
    Laravel-->>Client: JSON { data, error, meta: { duration_ms, status } }
```

---

## Proposed Changes

### 1. Base de données, Modèle & Configuration Laravel

#### [NEW] `database/migrations/2026_12_01_000001_add_runtime_to_app_functions_table.php`

- Ajoute une colonne `runtime` (`string(16)`, défaut `'php'`, indexée) à la table `app_functions` afin que toutes les fonctions existantes restent automatiquement en `'php'`.

#### [MODIFY] [AppFunction.php](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/app/Modules/Functions/Models/AppFunction.php)

- Ajoute les constantes `RUNTIME_PHP = 'php'` et `RUNTIME_JS = 'js'` (ou enum `FunctionRuntime` avec cases `Php = 'php'`, `Js = 'js'`).
- Ajoute `'runtime'` dans `#[Fillable([...])]` et dans la PHPDoc `@property string $runtime`.
- Ajoute un helper `isJavaScript(): bool` et `fileExtension(): string` (`'js'` vs `'php'`).

#### [MODIFY] [AppFunctionFactory.php](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/database/factories/AppFunctionFactory.php)

- Définit `'runtime' => AppFunction::RUNTIME_PHP` par défaut et ajoute un état factory `->javascript()` pour les tests Pest.

#### [MODIFY] [zenbase.php](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/config/zenbase.php)

- Ajoute une section `functions` découplée de `realtime` mais pointant par défaut sur la même instance Node.js :
    ```php
    'functions' => [
        'js_enabled' => filter_var(
            env('ZENBASE_JS_FUNCTIONS_ENABLED', env('ZENBASE_REALTIME_ENABLED', false)),
            FILTER_VALIDATE_BOOLEAN,
        ),
        'js_runner_url' => rtrim(
            (string) env('ZENBASE_JS_FUNCTIONS_URL', env('ZENBASE_REALTIME_INTERNAL_URL', 'http://127.0.0.1:6002')),
            '/',
        ),
        'js_runner_secret' => (string) env('ZENBASE_JS_FUNCTIONS_SECRET', env('ZENBASE_REALTIME_SECRET', '')),
        'js_timeout_ms' => max(500, min(15000, (int) env('ZENBASE_JS_FUNCTIONS_TIMEOUT_MS', 5000))),
        'js_max_rpc_rounds' => max(1, min(50, (int) env('ZENBASE_JS_FUNCTIONS_MAX_RPC_ROUNDS', 25))),
    ],
    ```
- Permettra plus tard de déplacer l'exécution JS vers un conteneur Node.js séparé en changeant simplement `ZENBASE_JS_FUNCTIONS_URL`.

---

### 2. Serveur Node.js (`realtime/`) — Moteur `worker_threads`

#### [MODIFY] [types.ts](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/realtime/src/types.ts) & [config.ts](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/realtime/src/config.ts)

- Ajoute dans `RealtimeServerConfig` les options de gouvernance des JS Web Functions :
    - `jsFunctionsEnabled: boolean` (`JS_FUNCTIONS_ENABLED`, défaut `true`)
    - `jsFunctionsMaxConcurrent: number` (`JS_FUNCTIONS_MAX_CONCURRENT`, défaut `4`)
    - `jsFunctionsDefaultTimeoutMs: number` (`JS_FUNCTIONS_TIMEOUT_MS`, défaut `5000`)
    - `jsFunctionsMaxMemoryMb: number` (`JS_FUNCTIONS_MAX_MEMORY_MB`, défaut `64`)
    - `jsFunctionsMaxCodeBytes: number` (`JS_FUNCTIONS_MAX_CODE_BYTES`, défaut `131072` = 128 Ko)
- Définit les interfaces TypeScript : `JsFunctionStartPayload`, `JsFunctionResumePayload`, `JsFunctionRpcCall`, `JsFunctionRpcResult`, `JsFunctionStepResponse`.

#### [NEW] `realtime/src/functions/validator.ts`

- Validateur statique côté Node.js (miroir exact du validateur PHP) avant le lancement du worker :
    - Vérifie que le code n'est pas vide et respecte `jsFunctionsMaxCodeBytes`.
    - Rejette les motifs dangereux hors chaînes/commentaires : `require(`, `import(`, `import ... from`, `process`, `child_process`, `worker_threads`, `globalThis`, `global.`, `__dirname`, `__filename`, `eval(`, `new Function`, `constructor.constructor`, `Reflect.construct`, `Proxy` sur constructeurs, `WebAssembly`.
    - Normalise `export default async function ...` / `export default (...) => ...` en expression retournant une fonction callable.

#### [NEW] `realtime/src/functions/worker-script.ts`

- Script dédié exécuté dans chaque `new Worker(workerUrl, { env: {}, resourceLimits })` :
    - Reçoit `{ code, event, env, auth }` via `parentPort`.
    - Construit le proxy `context` exposé au code utilisateur :
        - `context.env` (objet gelé `Object.freeze({ ...env })`).
        - `context.auth` (`check()`, `user()`, `id()`, `email()` — synchrones, zéro RPC).
        - `context.database` :
            - `collection(name)` → query builder local (`where`, `orderBy`, `limit`, `offset`) + méthodes async terminales (`get()`, `find(id)`, `create(data)`, `update(id, data)`, `delete(id)`).
            - `listCollections()`.
        - `context.storage` : `upload(path, contents, mimeType)`, `put(...)`, `list(folder?)`, `delete(idOrPath)`.
        - `context.mail` : `send(options)`, `queue(options)`.
        - `context.http` : builder local (`withHeaders`, `withToken`, `timeout`) + méthodes async (`get`, `post`, `put`, `patch`, `delete`, `request`).
        - `context.realtime` : `broadcast(channel, event, payload)`.
        - `context.push` : `send(options)`, `sendToToken(...)`, `sendToTopic(...)`, `sendToUser(...)`.
    - **Micro-batching RPC :** lorsqu'une ou plusieurs méthodes async `context.*` sont appelées dans le même tick (ex. `Promise.all([...])`), elles sont regroupées via `queueMicrotask` en un seul message `rpc_batch` envoyé à `parentPort`, puis mises en attente jusqu'à réception de `rpc_results`.
    - Capture `console.log` / `console.info` / `console.warn` / `console.error` (plafonné à 16 Ko) pour les renvoyer dans les logs d'exécution.
    - Exécute le code compilé dans un `vm.createContext(sandbox)` sans accès au contexte Node.js du worker.

#### [NEW] `realtime/src/functions/executor.ts`

- Classe `JsFunctionExecutor` gérant :
    - Un **compteur de concurrence** (refuse avec HTTP `429` si `activeWorkers >= jsFunctionsMaxConcurrent` pour protéger Realtime).
    - Une map `sessions: Map<string, ActiveSession>` indexée par `session_id` (UUID).
    - `start(payload)`: valide le code, lance le `Worker` avec `env: {}` et `resourceLimits`, démarre un timer strict de `timeoutMs` qui appelle `worker.terminate()` et nettoie la session si dépassé, attend le premier événement du worker (`rpc_batch` ou `result` ou `error`).
    - `resume(payload)`: vérifie la session, transmet les `results` au worker, attend le prochain événement (`rpc_batch` ou `result` ou `error`).
    - `close()`: termine proprement tous les workers en cours lors du `SIGTERM` / `SIGINT` du serveur.

#### [MODIFY] [internal-api.ts](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/realtime/src/transports/internal-api.ts) & [server.ts](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/realtime/src/server.ts)

- Instancie `JsFunctionExecutor` dans `createRealtimeServer` et appelle `executor.close()` dans `close()`.
- Ajoute deux endpoints internes authentifiés par `verifyInternalRequest` (HMAC-SHA256) :
    - `POST /internal/functions/start`
    - `POST /internal/functions/resume`
- Ajoute les métriques `js_functions: { enabled, active_workers, max_concurrent }` dans `/health`.

---

### 3. Backend Laravel — Multi-Runtime & Pont RPC `ZenbaseFunctionContext`

#### [NEW] `app/Modules/Functions/Contracts/FunctionRuntimeInterface.php`

- Interface claire pour découpler totalement les runtimes (facilitant un retrait futur de PHP) :

    ```php
    interface FunctionRuntimeInterface
    {
        public function runtime(): string;

        public function validateCode(string $code): void;

        /**
         * @param  array<string, mixed>  $event
         * @return array{status: int, data: mixed, stdout: string, error: string|null}
         */
        public function run(
            App $app,
            AppFunction $function,
            array $event,
            ZenbaseFunctionContext $context,
        ): array;
    }
    ```

#### [NEW] `app/Modules/Functions/Services/PhpFunctionRuntime.php`

- Extrait la logique PHP existante (`validateCode` par `token_get_all` + `compileClosure` + `eval` + `ob_start`) depuis `FunctionRunnerService` sans changer aucun comportement existant.

#### [NEW] `app/Modules/Functions/Services/FunctionContextRpcDispatcher.php`

- Exécute un appel RPC `{ module, method, args }` venant du worker JS directement sur l'instance `ZenbaseFunctionContext` déjà construite en mémoire :
    - `database` : `query` (reconstruit les filtres `where`, `orderBy`, `limit`, `offset` puis `->get()`), `find`, `create`, `update`, `delete`, `listCollections`.
    - `storage` : `upload`, `put`, `list`, `delete`.
    - `mail` : `send`, `queue`.
    - `http` : `request` (applique `withHeaders` / `timeout` puis appelle `$context->http->request(...)` — conserve 100 % la protection anti-SSRF et le compteur d'appels par invocation !).
    - `realtime` : `broadcast`.
    - `push` : `send`, `sendToToken`, `sendToTopic`, `sendToUser`.
- En cas d'exception métier ou quota dépassé (`InvalidArgumentException`, `RuntimeException`, `StorageQuotaExceededException`), retourne `{ call_id, ok: false, error: $e->getMessage() }` pour que la `Promise` correspondante soit rejetée proprement dans le code JS (permettant même un `try { ... } catch (err) {}` dans la Web Function JS !).

#### [NEW] `app/Modules/Functions/Services/JsFunctionRuntime.php`

- Implémente `FunctionRuntimeInterface` pour `'js'` :
    - `validateCode(string $code)`: validation statique rapide (code non vide, taille max, motifs interdits, présence d'une fonction / arrow function).
    - `run(...)`:
        1. Vérifie que `config('zenbase.functions.js_enabled')` et le secret sont configurés (sinon lève une erreur explicite indiquant que le runner Node.js est désactivé).
        2. Signe et envoie `POST {js_runner_url}/internal/functions/start` avec `code`, `event`, `env`, `auth` (`user()`), `timeout_ms`.
        3. Tant que `state === 'rpc_batch'` (plafonné à `js_max_rpc_rounds` tours), exécute le lot via `FunctionContextRpcDispatcher` et envoie `POST {js_runner_url}/internal/functions/resume`.
        4. Retourne `{ status, data, stdout, error }` normalisé.

#### [MODIFY] [FunctionRunnerService.php](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/app/Modules/Functions/Services/FunctionRunnerService.php) & [ZenbaseServiceProvider.php](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/app/Providers/ZenbaseServiceProvider.php)

- `FunctionRunnerService::validateCode(string $code, string $runtime = AppFunction::RUNTIME_PHP): void` délègue au runtime correspondant.
- `FunctionRunnerService::execute(...)` reste le point d'entrée unique (vérification `is_active`, connexion tenant `TenantManagerService::connect($app)`, fusion `env`, création de `ZenbaseFunctionContext`, mesure `duration_ms`, enregistrement `appendLog` et `recordUnifiedLog`).
- Enregistre `PhpFunctionRuntime`, `JsFunctionRuntime` et `FunctionContextRpcDispatcher` dans `ZenbaseServiceProvider`.

---

### 4. Contrôleurs Dashboard, API v1, Stubs & Outils MCP

#### [MODIFY] [AppFunctionController.php](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/app/Http/Controllers/Dashboard/AppFunctionController.php)

- `store()` & `update()` : acceptent `'runtime' => ['sometimes', 'string', 'in:php,js']` (défaut `'php'` si omis pour rétrocompatibilité), valident avec `$this->runner->validateCode($code, $runtime)`.
- `upload()` : accepte désormais les fichiers `.php` **et** `.js` (détection automatique du runtime selon l'extension `.js` / `.mjs` vs `.php`).
- `download()` : télécharge en `{name}.js` (`application/javascript`) si `runtime === 'js'`, ou `{name}.php` si `runtime === 'php'`.
- Ajoute `downloadJsStubs()` (`GET /dashboard/stubs/zenbase-functions.d.ts`) pour l'autocomplétion TypeScript/VS Code locale.

#### [MODIFY] [FunctionApiController.php](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/app/Modules/Functions/Http/Controllers/FunctionApiController.php)

- Expose `'runtime'` dans la réponse de `GET /api/v1/functions` (`['name', 'runtime', 'description', 'is_active', 'created_at', 'updated_at']`). L'endpoint `POST /api/v1/functions/{name}/invoke` reste **100 % inchangé** pour les SDKs.

#### [NEW] `resources/stubs/zenbase-functions.d.ts`

- Déclarations TypeScript complètes pour `ZenbaseEvent`, `ZenbaseContext` (`database`, `storage`, `auth`, `mail`, `http`, `realtime`, `push`, `env`) utilisées à la fois pour le téléchargement IDE local et injectées dans Monaco (`javascriptDefaults.addExtraLib`).

#### [MODIFY] Outils MCP & Resources (`app/Mcp/Tools/Functions/*`, `app/Mcp/Resources/*`)

- `UpsertFunctionTool.php` : ajoute le paramètre optionnel `runtime` (`'php' | 'js'`, défaut `'php'`), valide via `$this->runner->validateCode($code, $runtime)`.
- `ListFunctionsTool.php` & `GetFunctionCodeTool.php` : incluent le champ `runtime` dans les réponses JSON.
- `FunctionStubsResource.php` : expose ou référence les stubs JS `.d.ts` aux côtés des stubs PHP.

---

### 5. Frontend Dashboard (React 19 + Monaco + Wayfinder)

#### [MODIFY] `resources/js/types/auth.ts` (ou fichier définissant `ZenbaseFunction`)

- Ajoute `runtime?: 'php' | 'js'` sur `ZenbaseFunction`.

#### [MODIFY] [monaco-code-editor.tsx](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/resources/js/components/monaco-code-editor.tsx)

- Configure `monaco.languages.typescript.javascriptDefaults.addExtraLib(...)` avec les types `ZenbaseEvent`, `ZenbaseContext` et les clés `envKeys` dynamiques lorsque `language === 'javascript'`.

#### [MODIFY] [function-editor.tsx](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/resources/js/pages/client/apps/function-editor.tsx)

- Ajoute un **sélecteur de runtime** (`PHP 8.5` / `JavaScript (Node.js)`) à la création (et badge de runtime pour une fonction existante).
- Bascule automatiquement :
    - le langage Monaco (`'php'` ↔ `'javascript'`),
    - le template par défaut (`DEFAULT_PHP_FUNCTION_TEMPLATE` ↔ `DEFAULT_JS_FUNCTION_TEMPLATE`),
    - la barre de snippets rapides (`QUICK_PHP_SNIPPETS` ↔ `QUICK_JS_SNIPPETS` avec `await context.database...`, `await context.push...`, etc.),
    - l'extension du fichier téléchargé / importé (`.php` / `.js`).

#### [MODIFY] [functions.tsx](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/resources/js/pages/client/apps/functions.tsx) & [function-env.tsx](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/resources/js/pages/client/apps/function-env.tsx)

- Affiche un badge de runtime (`JS` / `PHP`) sur chaque ligne du tableau des fonctions.
- Permet l'import `.php` ou `.js` dans la modale d'upload.
- Propose les deux fichiers de stubs (`zenbase-stubs.php` et `zenbase-functions.d.ts`) dans le panneau latéral **Stubs IDE**.
- Affiche l'exemple d'accès `context.env` en PHP et en JavaScript dans le panneau latéral de `function-env.tsx`.

---

## Verification Plan

### Automated Tests

1. **Tests Node.js (`realtime/`) :**

    ```bash
    cd realtime && npm run typecheck && npm run build && npm test
    ```

    - Nouveau fichier `realtime/tests/functions.test.ts` couvrant :
        - Exécution d'une Web Function JS simple (retour `{ status, data }`, lecture `event.payload` / `context.env` / `context.auth`, capture `console.log`).
        - Exécution d'un cycle complet **Suspend / Resume** (`start` → `rpc_batch` → `resume` → `completed`), y compris `Promise.all([...])`.
        - Arrêt forcé sur boucle infinie (`while (true) {}`) via `worker.terminate()` sans bloquer le serveur `/health` ni les connexions WebSocket simultanées.
        - Rejet du code interdit par le validateur statique (`require`, `process`, `eval`, `fs`, `import`).
        - Vérification que `process.env` / `ZENBASE_REALTIME_SECRET` sont inaccessibles dans le worker (`env: {}`).
        - Rejet de signature HMAC invalide (`401`) et limite de concurrence (`429`).

2. **Tests Feature Laravel (Pest v5) :**

    ```bash
    php artisan test --compact tests/Feature/JsWebFunctionsTest.php tests/Feature/ZenbaseWebFunctionsContextTest.php tests/Feature/ZenbaseMcpServerTest.php
    ```

    - Nouveau fichier `tests/Feature/JsWebFunctionsTest.php` couvrant :
        - Création, édition, upload `.js`, téléchargement `.js` et invocation d'une fonction JS via Dashboard, API v1 et MCP (`upsert_function` avec `runtime: 'js'`).
        - Cycle RPC complet (mocké avec `Http::fake()`) vérifiant `context.database` (SQLite isolé), `context.storage` (quota), `context.mail` (rate limit), `context.http` (anti-SSRF), `context.realtime` et `context.push`.
        - Rétrocompatibilité totale des fonctions PHP existantes.
        - Isolation propriétaire (`404` sur app d'un autre utilisateur).

3. **Qualité de code, Analyse statique & Build :**
    ```bash
    php artisan wayfinder:generate --with-form --no-interaction
    vendor/bin/pint --dirty --format agent
    vendor/bin/phpstan analyse app/Modules/Functions app/Http/Controllers/Dashboard/AppFunctionController.php app/Mcp/Tools/Functions
    npm run types:check
    npx vp check --fix resources/js/components/monaco-code-editor.tsx resources/js/pages/client/apps/functions.tsx resources/js/pages/client/apps/function-editor.tsx resources/js/pages/client/apps/function-env.tsx
    npm run build
    ```

### Manual Verification

1. Démarrer Laravel (`composer run dev`) et le serveur Node.js (`cd realtime && npm run build && npm start`).
2. Dans le Dashboard Client → **Edge Functions** → **Déployer une fonction**, sélectionner le runtime **JavaScript (Node.js)**, vérifier l'autocomplétion Monaco sur `context.database.` / `context.env.` / `event.payload.`.
3. Tester une fonction JS qui écrit dans une collection SQLite et envoie un événement Realtime/Push via le panneau latéral **Tester & Logs**.
4. Tester une boucle infinie `while (true) {}` : vérifier que l'invocation retourne une erreur timeout propre en ~5 s tandis qu'une connexion Realtime WebSocket reste connectée sans coupure.
