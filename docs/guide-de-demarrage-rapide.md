# Guide de démarrage rapide

Ce guide vous accompagne pas à pas pour démarrer votre premier projet avec **Zenbase** : de la création de votre application dans le dashboard jusqu'à l'installation du SDK, des **Skills Agents IA**, du serveur **MCP** (*Model Context Protocol*) et des utilitaires et configurations indispensables avant la mise en production.

---

## 1. Création du projet

1. Connectez-vous à votre **Espace Développeur** (`/dashboard`) puis cliquez sur **Nouvelle Application**.
2. Saisissez un nom (et une description optionnelle), puis validez la création.
3. Zenbase provisionne immédiatement un environnement isolé dédié à votre projet :
   - **Base de données NoSQL isolée** (`app_<id>.sqlite` propulsée par SQLite JSON1).
   - **Passerelle API v1** dédiée (`/api/v1`) pour les modules `database`, `auth`, `storage`, `functions`, `realtime` et `push`.
   - **Stockage de fichiers isolé** (`tenants/<app_id>/`).
   - **Clés d'API générées automatiquement**, disponibles dans **Intégrations**.

### Récupérer vos identifiants

Ouvrez votre application puis allez dans **Intégrations** pour copier :
- **Endpoint API** : `https://votre-instance-zenbase.tld` (le préfixe `/api/v1` est géré automatiquement par les SDKs).
- **Clé publique (`zb_pub_...`)** : à utiliser dans vos applications frontend Web (React, Vue, Next.js, Vite) et mobiles (Flutter). Elle est soumise aux règles **CORS** et aux règles de sécurité DB (**RLS**).
- **Clé secrète (`zb_sec_...`)** : réservée exclusivement à vos serveurs backend sécurisés, scripts d'administration et intégrations serveur. **Ne l'exposez jamais côté client ni dans un dépôt Git.**

Créez un fichier `.env` dans votre projet client :

```dotenv
# Frontend Web (Vite / React / Vue) — Clé publique uniquement
VITE_ZENBASE_ENDPOINT="https://votre-instance-zenbase.tld"
VITE_ZENBASE_PUBLIC_KEY="zb_pub_votre_cle_publique"

# Backend Node.js / SSR uniquement — Ne jamais exposer côté navigateur
ZENBASE_ENDPOINT="https://votre-instance-zenbase.tld"
ZENBASE_SECRET_KEY="zb_sec_votre_cle_secrete"
```

---

## 2. Installation du SDK

Choisissez le SDK correspondant à votre stack. Toutes les méthodes retournent un format standardisé `{ data, error }` afin de simplifier la gestion d'erreurs.

### JavaScript / TypeScript / Node.js (`@hacp0012/zenbase-sdk`)

```bash
# Avec npm
npm install @hacp0012/zenbase-sdk

# Avec pnpm
pnpm add @hacp0012/zenbase-sdk
```

Initialisez le client dans un module partagé (ex. `src/lib/zenbase.ts`) :

```typescript
import { Zenbase } from '@hacp0012/zenbase-sdk';

export const zb = new Zenbase({
  endpoint: import.meta.env.VITE_ZENBASE_ENDPOINT,
  apiKey: import.meta.env.VITE_ZENBASE_PUBLIC_KEY, // zb_pub_...
});

// Exemple : créer et lire un document NoSQL
const { data: created, error } = await zb.collection('tasks').create({
  title: 'Connecter Zenbase',
  done: false,
});

if (!error) {
  const { data: tasks } = await zb
    .collection('tasks')
    .where('done', '==', false)
    .get();
  console.log('Tâches actives :', tasks);
}
```

### Dart / Flutter (`zenbase_sdk`)

Ajoutez le package dans `pubspec.yaml` puis installez-le :

```yaml
dependencies:
  zenbase_sdk: ^0.1.0
```

```bash
flutter pub get
```

Initialisez le client :

```dart
import 'package:zenbase_sdk/zenbase_sdk.dart';

final zb = Zenbase(
  ZenbaseConfig(
    endpoint: const String.fromEnvironment('ZENBASE_ENDPOINT'),
    apiKey: const String.fromEnvironment('ZENBASE_API_KEY'), // zb_pub_...
  ),
);
```

> Consultez les guides détaillés : [SDK JS/TS](../sdks/js-ts/docs/getting-started.md) · [SDK Dart/Flutter](../sdks/dart/docs/getting-started.md).

---

## 3. Installation des Skills

Les **Agent Skills Zenbase** fournissent directement à vos assistants IA (**Antigravity**, **Cursor**, **Claude Code**, **Codex**, **Windsurf**, **GitHub Copilot**) les conventions exactes du SDK, des Web Functions, des règles RLS, du Realtime/Push et du serveur MCP.

### Via la commande `npx` (méthode automatisée — recommandée)

Utilisez le CLI officiel `@hacp0012/zenbase-skills` avec `npx` pour installer les skills sans ajouter de dépendance locale ni créer de `node_modules/` dans vos projets (compatible JS/TS, Flutter/Dart, PHP, Python, Go) :

```bash
# Mode interactif (sélection guidée des agents et des skills)
npx -y @hacp0012/zenbase-skills

# Mode direct / automatisé (CI, scripts, onboarding rapide)
npx -y @hacp0012/zenbase-skills --all --agents antigravity,claude --yes

# Installer pour un autre agent (ex. Cursor) ou un répertoire personnalisé
npx -y @hacp0012/zenbase-skills --all --agents cursor --yes
```

> Consultez la documentation complète du CLI : [CLI `@hacp0012/zenbase-skills`](../sdks/skills-cli/README.md).

### Via le mode manuel (téléchargement et extraction de l'archive `.zip`)

Si vous préférez ne pas utiliser `npx` ou travaillez dans un environnement hors-ligne :

1. Ouvrez votre application dans le dashboard puis accédez à **AI → Skills**.
2. Téléchargez le bundle **`zenbase-skills.zip`** (ou chaque fichier `SKILL.md` individuellement).
3. Extrayez l'archive dans le répertoire skills de votre assistant IA à la racine de votre projet :

```bash
# Antigravity
mkdir -p .agents/skills
unzip zenbase-skills.zip -d .agents/skills

# Cursor
mkdir -p .cursor/skills
unzip zenbase-skills.zip -d .cursor/skills

# Claude Code
mkdir -p .claude/skills
unzip zenbase-skills.zip -d .claude/skills
```

| Assistant IA | Répertoire cible |
| :--- | :--- |
| **Antigravity** | `.agents/skills/` |
| **Cursor** | `.cursor/skills/` |
| **Claude Code** | `.claude/skills/` |
| **Windsurf** | `.windsurf/skills/` |
| **OpenAI Codex** | `.codex/skills/` |
| **GitHub Copilot** | `.github/skills/` |

---

## 4. Installation et configuration du serveur MCP

Zenbase embarque un **serveur MCP distant (Streamable HTTP)** natif par application : aucun binaire local n'est à installer pour connecter votre IDE ou agent IA (**Cursor**, **Claude Code**, **VS Code**, **Antigravity**, **Windsurf**).

### Étape A — Activer le serveur MCP dans Zenbase
1. Ouvrez votre application dans le dashboard, puis accédez à **AI → Serveur MCP**.
2. Activez l'option **Activer le serveur MCP** (désactivée par défaut par sécurité).
3. Choisissez le niveau de permissions :
   - **Lecture seule** (recommandé pour commencer) : inspection des collections, schémas, utilisateurs, fichiers, fonctions et logs sans risque de modification.
   - **Lecture / Écriture** : activez au besoin les capacités granulaires (`Web Functions`, `Auth`, `Storage`, `Realtime & Push`).
4. Enregistrez les paramètres.

### Étape B — Connecter votre client IA

Zenbase prend en charge deux modes d'authentification (les blocs prêts à copier avec l'URL exacte de votre application sont générés dans **AI → Serveur MCP**) :

1. **OAuth 2.1 (recommandé)** — Connexion interactive via le navigateur sans manipuler de clé secrète en clair :
   - Endpoint dédié à l'application : `https://votre-instance-zenbase.tld/mcp/<APP_ID>`
2. **Clé secrète (`zb_sec_...`)** — Pour les environnements CLI ou automatisés :
   - Endpoint global : `https://votre-instance-zenbase.tld/mcp`

#### Exemple Cursor (`.cursor/mcp.json`)

```json
{
  "mcpServers": {
    "zenbase-mon-app": {
      "url": "https://votre-instance-zenbase.tld/mcp",
      "headers": {
        "Authorization": "Bearer zb_sec_VOTRE_CLE_SECRETE"
      }
    }
  }
}
```

#### Exemple Claude Code (CLI)

```bash
claude mcp add --transport http zenbase-mon-app https://votre-instance-zenbase.tld/mcp \
  --header "Authorization: Bearer zb_sec_VOTRE_CLE_SECRETE"
```

#### Exemple VS Code (`.vscode/mcp.json`)

```json
{
  "servers": {
    "zenbase-mon-app": {
      "type": "http",
      "url": "https://votre-instance-zenbase.tld/mcp",
      "headers": {
        "Authorization": "Bearer zb_sec_VOTRE_CLE_SECRETE"
      }
    }
  }
}
```

#### Exemple Antigravity (`mcp_config.json`)

```json
{
  "mcpServers": {
    "zenbase-mon-app": {
      "serverUrl": "https://votre-instance-zenbase.tld/mcp",
      "headers": {
        "X-Zenbase-Api-Key": "zb_sec_VOTRE_CLE_SECRETE"
      }
    }
  }
}
```

> Pour le catalogue complet des Tools, Resources (`zenbase://...`) et Prompts guidés, consultez la documentation du [Serveur MCP](./mcp-server.md).

---

## 5. Autres utilitaires et configurations

En complément du SDK, des Skills et du serveur MCP, préparez les utilitaires de votre environnement et vérifiez ces réglages essentiels avant de tester depuis votre frontend ou de déployer en production :

### Dépendances et utilitaires par environnement
- **Projet Web / Node.js** :
  - **Node.js 18+** (recommandé : Node.js 20 ou 22 LTS) afin de disposer nativement de `fetch`, `FormData` et `WebSocket`.
  - **Variables d'environnement serveur** (pour scripts ou backends Node.js) : `npm install dotenv`.
  - **Autocomplétion des Web Functions** : téléchargez les stubs typés depuis **Web Functions → Éditeur (IDE)** :
    - `zenbase-functions.d.ts` pour les [Web Functions JavaScript](./web-functions-js.md) (à placer dans `types/` ou à la racine TypeScript).
    - `zenbase-stubs.php` pour les [Web Functions PHP](./web-functions-php.md) (déclaré comme stub IDE).
  - **Service Worker Web Push (optionnel)** : si vous utilisez les notifications navigateur VAPID, téléchargez `zenbase-sw.js` depuis **Realtime & Push → Push Notifications** et placez-le dans votre dossier public (`public/zenbase-sw.js`).
- **Projet Flutter / Mobile** :
  - **Flutter / Dart 3+** avec un adaptateur de persistance local (`flutter_secure_storage` ou `shared_preferences`) pour implémenter `ZenbaseTokenStorage` et conserver automatiquement la session utilisateur (`zb_token_...`) et le token Push (`zb_push_...`) entre deux lancements.

### Origines CORS (**Origines CORS**)
Toute requête navigateur utilisant la clé publique `zb_pub_...` exige que son domaine soit déclaré :
- En développement local : ajoutez par exemple `http://localhost:5173` ou `http://localhost:3000`.
- En production : ajoutez l'URL exacte de votre site (`https://app.votredomaine.com`) sans slash final.

### Règles de sécurité DB / RLS (**Base de données → Règles**)
- En développement, la politique par défaut peut rester ouverte pour prototyper rapidement.
- **Avant la mise en production**, basculez la politique par défaut sur **Prod (Fermé / `deny`)** et définissez des règles explicites sur chaque collection (`list`, `get`, `create`, `update`, `delete`).
- Validez chaque règle avec le **Simulateur intégré** (voir le [Guide des Règles de Base de Données](./database-rules.md)).

### Variables d'environnement serveur (**Web Functions → Variables d'Env**)
Stockez toutes vos clés tierces (Stripe, SMTP, API externes, secrets webhook) dans le coffre `.env` de l'application afin qu'elles soient accessibles uniquement dans vos Web Functions via `context.env.get(...)` (JS) ou `$context->env->get(...)` (PHP).

### Services temps réel et notifications (**Realtime & Push**)
Les modules **Realtime (WS / SSE)** et **Zenbase Push** sont désactivés par défaut sur chaque nouvelle application :
- Activez **Realtime** et sélectionnez les collections autorisées si vous utilisez `.subscribe()`, les salons **Presence** ou **Broadcast**.
- Activez **Zenbase Push** et générez les clés VAPID / récupérez la clé serveur dédiée `zb_push_key_...` si vous envoyez des notifications push (voir le [Guide Zenbase Push](./push-notifications.md)).

### Quotas et supervision (**Settings → Rate Limits** & **Logs**)
- Ajustez les limites de requêtes par minute (**API**, **Auth**, **Functions**, **MCP**) selon le trafic attendu de votre application.
- Surveillez les appels, latences et erreurs en direct depuis **Logs** et **Vue d'ensemble** (mode **Live**).

---

## Checklist rapide avant mise en production

- [ ] Origines **CORS** restreintes à vos domaines de production.
- [ ] Clé secrète (`zb_sec_...`) absente du code client et du dépôt Git.
- [ ] Politique **Règles DB (RLS)** passée en mode **Prod (Fermé)** avec règles validées au simulateur.
- [ ] Permissions **MCP** vérifiées (mode lecture seule ou accès restreint si activé).
- [ ] **Rate Limits** et variables `.env` de vos Web Functions configurés.
