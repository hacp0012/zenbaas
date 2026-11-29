# Plan d'Implémentation — Règles de Sécurité de Base de Données (Collection Security Rules)

## Objectif

Introduire un système complet de **règles de sécurité déclaratives par collection** (équivalent moderne et lisible de _Firebase Security Rules_ / _Supabase Row-Level Security_) dans **Zenbase**, afin de sécuriser l'accès direct depuis les clients Web/Mobile utilisant la clé publique (`zb_pub_...`) tout en conservant la simplicité NoSQL JSON1 de Zenbase.

Le périmètre couvre :

1. Un **moteur d'évaluation sécurisé sans `eval()`** (lexer + parser récursif descendant + AST borné) avec **pushdown SQLite JSON1** pour `list`, `count` et `paginate`.
2. **5 presets prêts à l'emploi** (Lecture publique, Authentifié, Propriétaire RLS, Public lecture / Propriétaire écriture, Serveur uniquement) + expressions personnalisées par opération (`list`, `get`, `create`, `update`, `delete`).
3. **Protection des opérations structurelles (DDL)** (`POST/DELETE /collections`, `PUT /schema`, `GET/PUT /rules`) sur la clé publique `zb_pub_...`.
4. **Intégration Zenbase Realtime** pour empêcher les abonnements `db:<collection>` aux collections interdites en lecture.
5. **Interface Dashboard + Simulateur interactif** directement dans l'explorateur de base de données (`database.tsx`).
6. **Intégration Serveur MCP & Agent Skills** (lecture/édition des règles, audit sécurité enrichi dans `zenbase://app/security`, prompt guidé).
7. **Documentation officielle complète** ([docs/database-rules.md](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/docs/database-rules.md)) référencée dans `/docs` et `zenbase://docs/database-rules`.

---

## Points soumis à votre validation (User Review Required)

> [!IMPORTANT]
> **1. Politique par défaut pour les collections sans règles (`rules === null`) — Rétrocompatibilité**
>
> - Pour ne casser aucune application existante ni aucun test existant utilisant `zb_pub_...` sans règles définies, chaque application disposera d'un réglage **`database.default_rules_policy`** (`'open'` ou `'deny'`), initialisé à **`'open'`** par défaut.
> - En mode **`'open'`** (Dev / rétrocompatible), une collection sans règles explicites reste accessible comme aujourd'hui (mais est signalée en alerte dans l'UI et dans `zenbase://app/security`).
> - En mode **`'deny'`** (Production stricte — recommandé), toute collection sans règles explicites refuse les requêtes `zb_pub_...` avec `403 Forbidden`.
> - Souhaitez-vous conserver `'open'` comme défaut initial (zéro rupture), ou passer les nouvelles applications à `'deny'` par défaut ?

> [!WARNING]
> **2. Blocage des opérations DDL avec la clé publique (`zb_pub_...`)**
>
> - Les routes structurelles `POST /api/v1/collections`, `PUT /api/v1/collections/{collection}/schema`, `GET/PUT /api/v1/collections/{collection}/rules` et `DELETE /api/v1/collections/{collection}` exigeront désormais **`zb_sec_...`** (renverront `403 Forbidden` avec `zb_pub_...`).
> - Les opérations CRUD sur les documents (`records`) restent autorisées avec `zb_pub_...` sous contrôle des règles de la collection. Les tests existants utilisent déjà `zb_sec_...` pour la création de collection via API.

> [!NOTE]
> **3. Bypass Administrateur**
>
> - Comme sur Supabase (`service_role`) et Firebase Admin SDK, les requêtes utilisant **`zb_sec_...`**, le **Dashboard**, le **Serveur MCP** et **`$context->database`** dans les Web Functions PHP contournent toujours les règles de sécurité.

---

## Architecture globale

```mermaid
flowchart TD
    Client["Client Web / Mobile (zb_pub_ + optionnel zb_token_)"] --> MW["VerifyApiKey + DynamicCors"]
    Server["Backend / Web Function / MCP (zb_sec_)"] --> MW
    MW --> CheckRole{"Clé secrète zb_sec_ ?"}
    CheckRole -- "Oui (Admin Bypass)" --> Engine["NoSqlDatabaseEngine (SQLite JSON1)"]
    CheckRole -- "Non (zb_pub_)" --> DDL{"Opération DDL ?"}
    DDL -- "Oui (create/delete collection, schema, rules)" --> Deny403["403 Forbidden"]
    DDL -- "Non (list, get, create, update, delete)" --> RulesSvc["CollectionRulesService"]
    RulesSvc --> Parser["RuleExpressionParser (AST borné, sans eval)"]
    Parser --> OpType{"Type d'opération"}
    OpType -- "list / count / paginate" --> SqlPushdown["RuleEvaluator::toSqlWhere() -> WHERE json_extract(...)"]
    OpType -- "get / create / update / delete" --> MemEval["RuleEvaluator::evaluate(ctx: auth, doc, input, changed)"]
    SqlPushdown --> Engine
    MemEval -- "Autorisé" --> Engine
    MemEval -- "Refusé" --> Deny403
```

---

## Changements proposés

### 1. Moteur de Règles & Stockage SQLite Tenant

#### [MODIFY] [TenantManagerService.php](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/app/Services/TenantManagerService.php)

- Dans `ensureSchemaInitialized()`, ajouter la colonne nullable `rules` (`$table->json('rules')->nullable()`) à la table `collections` (création initiale et migration douce via `hasColumn('collections', 'rules')` pour tous les fichiers SQLite existants).

#### [NEW] `app/Modules/Database/Rules/RuleContext.php`

- Value Object immutable transportant le contexte d'évaluation :
    - `?array $auth` (`id`, `email`, `name`, `auth_method`, `is_blocked` — `null` si anonyme)
    - `?array $doc` (document existant normalisé : champs top-level `id`, `created_at`, `updated_at` + payload JSON)
    - `?array $input` (payload entrant pour `create` ou payload fusionné effectif pour `update`)
    - `array<int, string> $changed` (liste des clés modifiées sur `update`, ex. `!('role' in changed)`)

#### [NEW] `app/Modules/Database/Rules/RuleExpressionParser.php`

- Lexer + Parser récursif descendant strict (**zéro `eval()`**, **zéro appel de fonction PHP**) :
    - Limites anti-DoS : longueur max `512` caractères, `128` tokens max, profondeur AST max `12`.
    - Opérateurs logiques : `||`, `&&`, `!`, parenthèses `(...)`.
    - Opérateurs de comparaison : `==`, `!=`, `>`, `>=`, `<`, `<=`, `in`, `contains`.
    - Littéraux : `true`, `false`, `null`, entiers/flottants, chaînes `'...'` / `"..."`, tableaux littéraux `['draft', 'published']`.
    - Racines autorisées : `auth`, `doc`, `input`, `changed` (chemins imbriqués `doc.meta.team_id` validés par regex `[a-zA-Z0-9_]+`).
    - Lève `InvalidArgumentException` avec un message français clair en cas d'erreur de syntaxe ou de variable interdite (ex. `input.*` utilisé dans une règle `list`).

#### [NEW] `app/Modules/Database/Rules/RuleEvaluator.php`

- **`evaluate(array $ast, RuleContext $context): bool`** : évalue l'AST en mémoire pour `get`, `create`, `update`, `delete` et le simulateur.
- **`evaluateCollectionGate(array $ast, RuleContext $context): 'allow' | 'deny' | 'filter'`** :
    - Détecte si la règle `list` est déjà constamment `false` (ex. `false`, ou `auth != null && ...` pour un utilisateur anonyme) → renvoie `'deny'` (`403 Forbidden`).
    - Détecte si la règle est constamment `true` (ex. `true`, ou `auth != null` pour un utilisateur connecté) → renvoie `'allow'` (aucun filtre SQL supplémentaire).
    - Sinon → renvoie `'filter'` et produit un `Closure(Builder): void` via **`toSqlWhere(array $ast, RuleContext $context)`** traduisant l'AST en clauses paramétrées SQLite JSON1 (`json_extract(data, '$.user_id') = ?`, `id = ?`, `AND`, `OR`, `NOT`, `IN (...)`, `LIKE`) + un aperçu lisible `sql_preview` pour le simulateur.

#### [NEW] `app/Modules/Database/Rules/CollectionRulesService.php`

- Normalisation et validation de l'objet `rules` :
    ```php
    [
        'preset' => 'owner_only', // ou 'custom'
        'list' => 'auth != null && doc.user_id == auth.id',
        'get' => 'auth != null && doc.user_id == auth.id',
        'create' => 'auth != null && input.user_id == auth.id',
        'update' => 'auth != null && doc.user_id == auth.id && input.user_id == doc.user_id',
        'delete' => 'auth != null && doc.user_id == auth.id',
    ]
    ```
- Définition des **5 presets officiels** (`PRESETS`) :
    1. `public_read_server_write` — Public lecture seule (`list/get: true`, écriture `false`)
    2. `authenticated_full` — Utilisateurs authentifiés (`auth != null`)
    3. `owner_only` — Propriétaire uniquement (`doc.user_id == auth.id`)
    4. `public_read_owner_write` — Lecture publique / écriture propriétaire
    5. `server_only` — Serveur uniquement (`false` partout pour `zb_pub_`)
- Méthodes d'autorisation appelées par `DatabaseApiController` :
    - `authorizeList(App $app, string $collection, ?TenantUser $user): ?Closure` (retourne `null` si tout est autorisé, un `Closure` SQLite JSON1 à appliquer à `query`/`count`/`paginate`, ou lève `RuleAccessDeniedException` -> `403`).
    - `authorizeRecordAction(App $app, string $collection, string $operation, ?TenantUser $user, ?array $doc = null, ?array $input = null, array $changed = []): void` (lève `RuleAccessDeniedException` -> `403`).
    - `simulate(...)` : exécute une simulation complète pour le Dashboard sans toucher aux données.

#### [MODIFY] [NoSqlDatabaseEngine.php](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/app/Modules/Database/Engines/NoSqlDatabaseEngine.php)

- Exposer `rules` dans `listCollections()`, ajouter `getCollectionRules(string $name): ?array` et `updateCollectionRules(string $name, ?array $rules): ?array`.
- Ajouter un paramètre optionnel `?Closure $ruleConstraint = null` aux méthodes `query()`, `count()` et `paginate()` pour injecter proprement le `WHERE` généré par le pushdown SQLite JSON1 (dans un groupe `$query->where($ruleConstraint)` afin d'éviter toute fuite de priorité `OR` avec les filtres utilisateur !).

---

### 2. Modèle App, API REST `/api/v1` & Politique par défaut

#### [MODIFY] [App.php](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/app/Models/App.php)

- Ajouter `defaultDatabaseSettings()` et `databaseSettings()` retournant :
    ```php
    ['default_rules_policy' => 'open' | 'deny']
    ```

#### [MODIFY] [routes/api.php](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/routes/api.php)

- Ajouter les routes :
    - `GET /api/v1/collections/{collection}/rules` → `DatabaseApiController@showCollectionRules`
    - `PUT /api/v1/collections/{collection}/rules` → `DatabaseApiController@updateCollectionRules`

#### [MODIFY] [DatabaseApiController.php](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/app/Modules/Database/Http/Controllers/DatabaseApiController.php)

- Injecter `CollectionRulesService`.
- **DDL** (`storeCollection`, `updateCollectionSchema`, `destroyCollection`, `showCollectionRules`, `updateCollectionRules`) : refuser avec `403` si `api_key_role !== 'secret'`.
- **Lecture** (`indexRecords`, `countRecords`, `paginateRecords`) : pour `public`, appeler `authorizeList()` et passer le `$ruleConstraint` à `$this->engine->query/count/paginate()`.
- **Document unique (`showRecord`)** : charger le document (`404` s'il n'existe pas), puis évaluer `get` (`403` si refusé).
- **Création (`storeRecord`)** : évaluer `create` avec `$input` avant insertion (`403` si refusé).
- **Mise à jour (`updateRecord`)** :
    - Si le document existe : calculer le payload fusionné et `$changed`, évaluer `update` avant écriture (`403` si refusé).
    - Si le document n'existe pas et `_upsert=true` : évaluer `create` avant insertion (`403` si refusé).
- **Suppression (`destroyRecord`)** : charger le document (`404` s'il n'existe pas), évaluer `delete` avant suppression (`403` si refusé).

---

### 3. Intégration Zenbase Realtime

#### [MODIFY] [RealtimeTokenService.php](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/app/Modules/Realtime/Services/RealtimeTokenService.php)

- Lors de l'émission d'un ticket pour un client `public`, inspecter les collections existantes et calculer les collections dont la règle `list` est explicitement refusée (`'deny'`) pour cet utilisateur (`denied_collections`), et les inclure dans `perms.denied_collections` du JWT Realtime.

#### [MODIFY] `realtime/src/` (vérification de souscription `db:<collection>`)

- Dans la vérification d'abonnement `db:<collection>` du serveur Node.js, bloquer l'abonnement si la collection figure dans `claims.perms.denied_collections` (en plus de `allowed_collections`).

---

### 4. Dashboard Explorer UI & Simulateur de Règles

#### [MODIFY] [routes/web.php](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/routes/web.php)

- Ajouter sous `dashboard.apps.*` :
    - `PUT /dashboard/apps/{app}/database/policy` → `AppDatabaseController@updateRulesPolicy`
    - `PUT /dashboard/apps/{app}/collections/{collection}/rules` → `AppDatabaseController@updateCollectionRules`
    - `POST /dashboard/apps/{app}/collections/{collection}/rules/simulate` → `AppDatabaseController@simulateCollectionRules` (retourne JSON `{ allowed, rule, reason, sql_preview }`)

#### [MODIFY] [AppDatabaseController.php](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/app/Http/Controllers/Dashboard/AppDatabaseController.php)

- Implémenter `updateRulesPolicy()`, `updateCollectionRules()` et `simulateCollectionRules()` avec vérification systématique `ensureAppOwnership()`.

#### [MODIFY] [ClientAppController.php](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/app/Http/Controllers/Dashboard/ClientAppController.php)

- Dans `database()`, transmettre également :
    - `databaseSettings` (`$app->databaseSettings()`)
    - `rulePresets` (`CollectionRulesService::presetCatalog()`)
    - `sampleTenantUsers` (jusqu'à 25 `TenantUser` `id, email, name` pour le sélecteur du Simulateur)

#### [MODIFY] [auth.ts](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/resources/js/types/auth.ts)

- Ajouter `ZenbaseCollectionRules`, `ZenbaseRulePreset`, `ZenbaseDatabaseSettings` et ajouter `rules?: ZenbaseCollectionRules | null` sur `ZenbaseCollectionInfo`.

#### [MODIFY] [database.tsx](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/resources/js/pages/client/apps/database.tsx)

- Ajouter dans la barre d'en-tête :
    - Un sélecteur compact de **Politique par défaut** (`Ouvert (Dev)` / `Fermé (Prod)`).
    - Un bouton **« Règles de sécurité »** (icône bouclier + badge indiquant le preset actif ou `Non protégée`).
- Ajouter un indicateur visuel discret dans la liste des collections (bouclier vert si protégée, alerte ambre si sans règles en mode `open`).
- Ajouter une **Modale « Règles de sécurité »** à 2 onglets :
    - **Onglet Éditeur** : choix d'un preset en 1 clic, 5 champs `list / get / create / update / delete`, aide-mémoire des variables (`auth.id`, `doc.*`, `input.*`, `changed`), bouton « Réinitialiser ».
    - **Onglet Simulateur** : sélection de l'opération, utilisateur simulé (Anonyme ou un `TenantUser` réel), JSON `doc` et `input`, bouton « Tester la règle » affichant le verdict (`AUTORISÉ` / `REFUSÉ`), la raison et la clause SQLite JSON1 générée.

---

### 5. Serveur MCP & Agent Skills

#### [NEW] `app/Mcp/Tools/Database/GetCollectionRulesTool.php`

- `#[Name('get_collection_rules')]`, `#[IsReadOnly]` : retourne les règles de sécurité actives d'une collection et la politique par défaut de l'app.

#### [NEW] `app/Mcp/Tools/Database/UpdateCollectionRulesTool.php`

- `#[Name('update_collection_rules')]`, `#[IsIdempotent]`, `shouldRegister(): bool => $this->context->canWriteDatabase()` : applique un preset ou des expressions personnalisées, ou supprime les règles (`null`).

#### [NEW] `app/Mcp/Resources/SecurityRulesDocsResource.php`

- `#[Name('database_rules_docs')]`, `#[Uri('zenbase://docs/database-rules')]`, `#[MimeType('text/markdown')]` : sert `docs/database-rules.md`.

#### [NEW] `app/Mcp/Prompts/DesignSecurityRulesPrompt.php`

- `#[Name('design-security-rules')]` : inspecte le schéma réel d'une collection et guide l'agent IA pour rédiger des règles de sécurité adaptées.

#### [MODIFY] [AppSecurityResource.php](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/app/Mcp/Resources/AppSecurityResource.php) & [ZenbaseAppServer.php](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/app/Mcp/Servers/ZenbaseAppServer.php)

- Ajouter dans `zenbase://app/security` : `database.default_rules_policy`, `database.protected_collections_count`, `database.unprotected_collections`.
- Enregistrer les 2 tools, la ressource et le prompt dans `ZenbaseAppServer` + catalogues Dashboard MCP.

#### [MODIFY] [resources/skills/zenbase-sdk-integration/SKILL.md](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/resources/skills/zenbase-sdk-integration/SKILL.md) & [resources/skills/zenbase-mcp-workflow/SKILL.md](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/resources/skills/zenbase-mcp-workflow/SKILL.md)

- Documenter les règles de sécurité, le comportement `403` sur `zb_pub_`, les outils `get_collection_rules` / `update_collection_rules` et `zenbase://docs/database-rules`.

---

### 6. Documentation Officielle (intégrée dans `/docs`)

#### [NEW] `docs/database-rules.md`

- Documentation complète en français (auto-découverte par [DocsController.php](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/app/Http/Controllers/DocsController.php) sous **Plateforme**) incluant :
    1. Introduction : pourquoi les règles de sécurité (clé publique vs secrète, limites du CORS seul).
    2. Modèle d'exécution & Bypass Admin (`zb_sec_`, Web Functions, Dashboard, MCP).
    3. Politique par défaut (`open` vs `deny`) & protection DDL.
    4. Syntaxe complète des expressions : opérateurs, types, variables (`auth`, `doc`, `input`, `changed`), exemples de pièges à éviter.
    5. Les 5 presets prêts à l'emploi et des recettes concrètes (E-commerce, Blog brouillons/publiés, SaaS multi-équipes, Champs immuables `!('role' in changed)`).
    6. Filtrage automatique SQLite JSON1 sur `list`, `count`, `paginate` + exemples SDK JS/TS et Dart/Flutter.
    7. Interaction avec Zenbase Realtime (`db:<collection>`).
    8. Gestion via Dashboard (Simulateur), API REST (`/rules`) et Serveur MCP.

#### [MODIFY] [docs/README.md](file:///D:/CODES/CCLOUD/OWNERS/ZENBAAS/zenbaas/docs/README.md)

- Ajouter l'entrée **Règles de sécurité de la base de données** dans le tableau **Guides de la Plateforme** (et mettre à jour les compteurs MCP).

---

## Plan de Vérification

### Tests Automatisés

1. **Nouveau fichier de tests unitaires `tests/Unit/RuleExpressionEngineTest.php`** :
    - Parsing valide (précédence `||` / `&&` / `!`, parenthèses, `in`, `contains`, chemins imbriqués `doc.meta.owner`).
    - Rejet des syntaxes invalides, tentatives d'injection, variables inconnues, dépassement de profondeur/longueur.
    - Évaluation en mémoire (`auth`, `doc`, `input`, `changed`) et génération SQLite JSON1.
2. **Nouveau fichier de tests feature `tests/Feature/DatabaseSecurityRulesTest.php`** :
    - Presets et règles custom sur `list`, `count`, `paginate` (vérifier que `total` et `items` ne retournent **que** les documents de l'utilisateur authentifié, même avec des filtres `where` et `search` combinés).
    - Enforcement sur `get`, `create`, `update`, `update?_upsert=true`, `delete` (`403` si non autorisé, `404` si inexistant).
    - Protection des champs immuables via `!('role' in changed)`.
    - Bypass total avec `zb_sec_...` et blocage DDL (`POST/DELETE /collections`, `PUT /schema`, `GET/PUT /rules`) avec `zb_pub_...`.
    - Politique par défaut `open` vs `deny`.
    - Routes Dashboard (`updateRulesPolicy`, `updateCollectionRules`, `simulateCollectionRules`) avec vérification stricte d'ownership (`404` pour un autre utilisateur).
    - Intégration Realtime (`denied_collections` dans le ticket JWT) & Intégration MCP (`get_collection_rules`, `update_collection_rules`, `zenbase://app/security`, `zenbase://docs/database-rules`, `design-security-rules`).
    - Route `/docs?doc=docs/database-rules.md` renvoie `200 OK` avec le contenu rendu.
3. **Commandes de validation** :
    - `php artisan test --compact tests/Unit/RuleExpressionEngineTest.php tests/Feature/DatabaseSecurityRulesTest.php tests/Feature/ZenbaseSdkApiGatewayTest.php tests/Feature/ZenbaseMcpServerTest.php tests/Feature/RealtimeApiTest.php`
    - `npm --prefix realtime test` & `npm --prefix realtime run build`
    - `vendor/bin/phpstan analyse` (0 erreur sur tous les fichiers ajoutés/modifiés)
    - `vendor/bin/pint --dirty --format agent`
    - `npm run types:check`, `npx vp check --fix`, `npm run build`

### Vérification Manuelle

1. Ouvrir **Dashboard > Base de données**, sélectionner une collection, cliquer sur **« Règles de sécurité »**, appliquer le preset **Propriétaire uniquement**, sauvegarder et tester dans l'onglet **Simulateur** (Anonyme → `REFUSÉ`, Utilisateur propriétaire → `AUTORISÉ` avec aperçu SQLite JSON1).
2. Basculer la politique par défaut sur **Fermé (Prod)** et vérifier qu'une collection sans règles répond `403` avec `zb_pub_...`.
3. Ouvrir `/docs` et vérifier l'affichage et la coloration syntaxique du nouveau guide **Règles de sécurité de la base de données**.
