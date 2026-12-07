# Documentation Officielle de la Plateforme & des SDKs Zenbase

Bienvenue dans la documentation officielle de **Zenbase**, la plateforme Backend-as-a-Service (BaaS) modulaire propulsée par Laravel et SQLite JSON1.

L'architecture documentaire de Zenbase est organisée de manière décentralisée et modulaire :
- **`/docs`** : Contient la présentation générale de la plateforme et les concepts transversaux communs à tous les environnements.
- **`/sdks/<nom-du-sdk>/`** : Chaque SDK embarque sa propre documentation officielle (`README.md` et dossier `docs/`) au plus près de son code source pour garantir un versionnement et une publication npm/package autonomes.

---

## 🧭 Guides de la Plateforme

| Guide | Emplacement | Description |
| :--- | :--- | :--- |
| **Guide de démarrage rapide** | `docs/guide-de-demarrage-rapide.md` | [Guide de démarrage rapide](./guide-de-demarrage-rapide.md) — Création du projet, installation du SDK (JS/TS & Flutter), installation des Skills (`npx` et `.zip`), configuration du serveur MCP et utilitaires / réglages essentiels (CORS, RLS, `.env`, Realtime & Push). |
| **Règles de Sécurité DB (RLS)** | `docs/database-rules.md` | [Guide des Règles de Base de Données](./database-rules.md) — Pare-feu par collection et par document (`list`, `get`, `create`, `update`, `delete`), moteur AST sécurisé sans `eval()`, pushdown SQLite JSON1, 5 presets 1-clic et Simulateur Dashboard. |
| **Web Functions (JavaScript / Node.js)** | `docs/web-functions-js.md` | [Guide Web Functions JS & Stubs `.d.ts`](./web-functions-js.md) — Runtime par défaut sur `node:worker_threads`, `export default async function`, `Promise.all`, référence `event` / `context`, sandbox V8 et autocomplétion `zenbase-functions.d.ts`. |
| **Web Functions (PHP 8.5 Serverless)** | `docs/web-functions-php.md` | [Guide Web Functions PHP & Stubs `.php`](./web-functions-php.md) — Anatomie d'une closure PHP, référence `$event` / `$context`, sécurité du sandbox lexical et autocomplétion locale avec `zenbase-stubs.php`. |
| **Serveur MCP (Agents IA)** | `docs/mcp-server.md` | [Guide du Serveur MCP](./mcp-server.md) — Connexion Streamable HTTP (`POST /mcp`) pour Cursor, Claude Code, VS Code et Antigravity, permissions granulaires, catalogue des tools, resources et prompts guidés. |
| **Notifications Push (Zenbase Push)** | `docs/push-notifications.md` | [Guide complet Zenbase Push](./push-notifications.md) — Service push 100 % souverain façon FCM : clé serveur dédiée `zb_push_key_`, Web Push VAPID (`zenbase-sw.js`), Store & Forward WS/SSE, passerelle UnifiedPush et `$context->push`. |
| **Optimisation d'Images (Storage)** | `docs/image-optimization.md` | [Guide Optimisation d'Images Serveur](./image-optimization.md) — Compression, redimensionnement (`w`/`h`), mise à l'échelle (`scale`), recadrage (`fit`), négociation WebP (`format=auto`), cache disque immutable, compression à l'upload et helpers SDK (JS/TS & Flutter). |

---

## 📦 Catalogue des SDKs Officiels

| Langage / Plateforme | Package | Emplacement Monorepo | Statut | Documentation |
| :--- | :--- | :--- | :--- | :--- |
| **Node.js & Web (JS / TS)** | `@hacp0012/zenbase-sdk` | `sdks/js-ts/` | ✅ Disponible | [Présentation](sdks/js-ts/README.md) · [Démarrage](sdks/js-ts/docs/getting-started.md) · [Base de données](sdks/js-ts/docs/database.md) · [Auth](sdks/js-ts/docs/auth.md) · [Stockage](sdks/js-ts/docs/storage.md) · [Functions](sdks/js-ts/docs/functions.md) · [Push](sdks/js-ts/docs/push.md) · [Référence API](sdks/js-ts/docs/reference.md) |
| **Dart / Flutter** (Mobile, Desktop, Web & CLI) | `zenbase_sdk` | `sdks/dart/` | ✅ Disponible | [Présentation](sdks/dart/README.md) · [Démarrage](sdks/dart/docs/getting-started.md) · [Base de données](sdks/dart/docs/database.md) · [Auth](sdks/dart/docs/auth.md) · [Stockage](sdks/dart/docs/storage.md) · [Functions](sdks/dart/docs/functions.md) · [Push](sdks/dart/docs/push.md) · [Référence API](sdks/dart/docs/reference.md) |
| **Python** (Scripts, IA & Backends) | `zenbase-py` | `sdks/python/` | 🚧 Prévu | *À venir* |

---

## 🔑 Concepts Communs à Tous les SDKs

Peu importe le langage utilisé (JavaScript, TypeScript, Node.js, Dart ou Python), tous les SDKs Zenbase communiquent avec la passerelle universelle `/api/v1` du noyau Laravel et partagent les mêmes concepts fondamentaux :

### 1. Les Types de Clés d'API
Chaque application créée dans le **Dashboard Client** dispose de clés distinctes selon le contexte d'utilisation :
- **Clé Publique (`zb_pub_...`)** : Conçue pour être utilisée dans les applications clientes (navigateur Web, React, Vue, application mobile Flutter). Elle est soumise aux politiques **CORS** et aux règles de sécurité DB configurées pour l'application.
- **Clé Secrète / Service (`zb_sec_...`)** : Conçue exclusivement pour les environnements serveurs sécurisés (serveur Node.js, script Python, worker backend, serveur MCP). Elle contourne les restrictions CORS frontales et ne doit **jamais** être exposée publiquement.
- **Clé Serveur Push dédiée (`zb_push_key_...`)** : Conçue exclusivement pour l'envoi de [**Notifications Push**](./push-notifications.md) depuis un backend ou un package tiers sans accorder d'accès à la base de données ou à l'authentification.

### 2. Les 6 Modules Principaux
Chaque SDK expose une interface unifiée autour de 6 modules :
1. **`database` (ou `.collection()`)** : Base de données orientée documents NoSQL propulsée sous le capot par un fichier SQLite isolé par application et l'extension JSON1 (avec support optionnel des schémas de validation et des champs binaires `BLOB`).
2. **`auth`** : Authentification des utilisateurs finaux de l'application (stockés dans la table `auth_users` de la base SQLite de l'application) par **Email/Mot de passe** ou **Code OTP à 6 chiffres par e-mail**.
3. **`storage`** : Gestionnaire de fichiers isolé par application (`upload`, `list`, `delete`) avec prise en charge des dossiers logiques.
4. **`functions`** : Invocation des [**Web Functions JavaScript (Node.js)**](./web-functions-js.md) et [**Web Functions PHP**](./web-functions-php.md) exécutées dans le bac à sable isolé de l'application (avec stubs IDE `zenbase-functions.d.ts` et `zenbase-stubs.php`).
5. **`realtime`** : Abonnements temps réel **WebSocket & SSE** (mutations DB filtrées, salons **Presence** et diffusion **Broadcast**) isolés par application.
6. **`push`** : Service de [**Notifications Push 100 % Souverain**](./push-notifications.md) façon FCM (enregistrement d'appareil `zb_push_...`, Web Push VAPID, topics, Store & Forward hors-ligne, passerelle UnifiedPush et envoi serveur via `zb_push_key_...`).

### 3. Format Standardisé des Réponses
Toutes les méthodes des SDKs retournent une structure prévisible `{ data, error }` afin d'éviter les exceptions non gérées et de garantir un typage strict :

```json
{
  "data": { ... },
  "error": null
}
```
