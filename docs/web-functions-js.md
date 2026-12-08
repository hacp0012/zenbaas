# Web Functions JavaScript (Node.js `worker_threads`)

Les **Web Functions JavaScript** (`runtime: "js"`, sélectionnées **par défaut** lors de la création d'une nouvelle fonction dans le Dashboard) vous permettent d'exécuter du code métier JavaScript moderne (`async/await`) dans un thread V8 isolé (`node:worker_threads`) sur le serveur Node.js Zenbase (`realtime/`).

Chaque fonction dispose d'un accès asynchrone sécurisé à la **base de données NoSQL SQLite**, au **stockage de fichiers**, au **contexte d'authentification utilisateur**, aux **variables d'environnement secrètes**, aux **e-mails transactionnels**, au **client HTTPS anti-SSRF**, à **Zenbase Realtime** et à **Zenbase Push**.

> Vous maintenez ou préférez une fonction PHP ? Consultez le guide dédié [Web Functions PHP (PHP 8.5 Serverless)](./web-functions-php.md).
> Pour invoquer vos fonctions depuis vos frontends ou backends, consultez le guide [Web Functions du SDK JS/TS](../sdks/js-ts/docs/functions.md) ou du [SDK Dart/Flutter](../sdks/dart/docs/functions.md).

---

## 1. Architecture et cycle d'exécution

Lorsqu'une Web Function JavaScript est invoquée via `/api/v1/functions/{name}/invoke`, depuis le Dashboard ou via MCP :

1. **Résolution & statut** : vérifie que la fonction existe (`404` sinon) et est active (`is_active = true`, sinon `403`).
2. **Double validation statique (Sandbox)** : le code est analysé côté noyau Zenbase **et** côté Node.js pour bloquer toute API système ou tentative d'évasion avant exécution.
3. **Isolation du tenant** : le noyau Zenbase connecte le fichier SQLite isolé de l'application et prépare `ZenbaseFunctionContext` en mémoire.
4. **Exécution dans `node:worker_threads` + `node:vm`** : le noyau Zenbase appelle `POST /internal/functions/start` (signé HMAC-SHA256) sur le serveur Node.js. Un `Worker` isolé (`env: {}`, limites mémoire V8, `vm.createContext` avec `codeGeneration: { strings: false, wasm: false }`) exécute votre gestionnaire.
5. **Pont RPC Suspend/Resume avec micro-batching** :
   - Les lectures synchrones (`context.env`, `context.auth`) et le chaînage de requêtes (`context.database.collection(...).where(...).limit(...)`, `context.http.withToken(...)`) n'effectuent **aucun aller-retour réseau**.
   - Les appels asynchrones terminaux (`await`) déclenchés dans le même tick (notamment via `await Promise.all([...])`) sont regroupés en un seul `rpc_batch` exécuté directement sur `ZenbaseFunctionContext`, puis renvoyé via `POST /internal/functions/resume`.
6. **Timeout strict & journalisation** : si la fonction dépasse le délai imparti (par défaut **5 secondes**), Node.js interrompt immédiatement le thread via `worker.terminate()` (HTTP `504`). La sortie `console.*`, le statut et la durée sont enregistrés dans l'historique (50 dernières exécutions).

---

## 2. Anatomie d'une Web Function JavaScript

Une Web Function JavaScript doit exporter **un unique gestionnaire par défaut** recevant `(event, context)` :

```javascript
/**
 * @param {ZenbaseEvent} event
 * @param {ZenbaseContext} context
 */
export default async function (event, context) {
    // 1. Lire le payload JSON entrant
    const name = event.payload?.name ?? 'Développeur Zenbase';

    // 2. Interagir avec la base NoSQL isolée de l'application
    const record = await context.database.collection('events').create({
        greeting: `Bonjour, ${name} !`,
        user_id: context.auth.id(),
        timestamp: Math.floor(Date.now() / 1000),
    });

    // 3. Lire un secret configuré dans le Dashboard (synchrone, 0 RPC)
    const appEnv = context.env.APP_ENV ?? 'production';

    // 4. Retourner une réponse HTTP structurée
    return {
        status: 201,
        data: {
            success: true,
            environment: appEnv,
            record,
        },
    };
}
```

### Formes syntaxiques acceptées

- `export default async function (event, context) { ... }`
- `export default async function handler(event, context) { ... }`
- `export default async (event, context) => { ... };`
- Fonctions et constantes utilitaires locales dans le même fichier (avant ou après `export default`).
- **Interdit** : plusieurs `export default`, tout `export` nommé (`export const ...`) ou tout `import ...`.
- **Nommage (slug)** : unique par application, max **64 caractères**, motif `^[a-zA-Z0-9_-]+$`.

---

## 3. L'objet `event` & format de réponse

### A. Données entrantes (`event`)

| Propriété | Type | Description |
| :--- | :--- | :--- |
| `event.payload` | `Record<string, unknown>` | Corps JSON / paramètres de la requête entrante. Préférez `event.payload?.cle` aux clés à la racine pour éviter toute collision avec `payload` ou `headers`. |
| `event.headers` | `Record<string, string \| string[]>` | En-têtes HTTP entrants. Via `/api/v1`, les noms sont en minuscules et les valeurs sont des tableaux de chaînes (ex. `event.headers['x-signature']?.[0] ?? ''`). |

### B. Contrôler le code HTTP de réponse

Retournez un objet contenant `status` (entier `100`–`599`) et `data` :

```javascript
return {
    status: 422,
    data: { message: 'Le champ email est requis.' },
};
```

Si la valeur retournée n'a pas la forme `{ status: number, data: ... }`, Zenbase renvoie automatiquement HTTP **`200`** avec votre valeur encapsulée dans `data`.

### C. Logs (`console.*`)

Les appels `console.log`, `console.info`, `console.warn`, `console.error` et `console.debug` sont capturés (jusqu'à **16 Ko**) et stockés dans l'historique d'exécution consultable dans l'onglet **Logs** de l'éditeur.

---

## 4. Référence de l'objet `context`

### A. Base de données NoSQL (`context.database`)

Le chaînage (`collection`, `where`, `orderBy`, `limit`, `offset`) est évalué localement sans coût réseau ; seules les méthodes terminales retournent une `Promise` :

```javascript
// Créer un document
const order = await context.database.collection('orders').create({
    customer: 'Alice',
    total: 149.9,
    status: 'pending',
});

// Requêter avec SQLite JSON1
const pendingOrders = await context.database
    .collection('orders')
    .where('status', '==', 'pending')
    .where('total', '>=', 50)
    .orderBy('created_at', 'desc')
    .limit(20)
    .offset(0)
    .get();

// Lire, mettre à jour, supprimer
const found = await context.database.collection('orders').find(order.id);
const updated = await context.database.collection('orders').update(order.id, { status: 'paid' });
const deleted = await context.database.collection('orders').delete(order.id);

// Lister les collections de l'application
const collections = await context.database.listCollections();
```

**Astuce performance :** combinez plusieurs appels indépendants avec `Promise.all` pour les exécuter en **un seul cycle RPC** :

```javascript
const [orders, collections] = await Promise.all([
    context.database.collection('orders').where('status', 'paid').limit(10).get(),
    context.database.listCollections(),
]);
```

Opérateurs acceptés dans `.where()` : `'='`, `'=='`, `'!='`, `'<>'`, `'>'`, `'>='`, `'<'`, `'<='`, `'contains'`, `'like'`, `'in'` (ainsi que la forme courte à 2 arguments `where('active', true)`).

### B. Stockage de fichiers (`context.storage`)

```javascript
const file = await context.storage.upload(
    'exports/rapport.json',
    JSON.stringify({ ok: true }, null, 2),
    'application/json',
);
// file = { id, url, path, original_name, size }

const files = await context.storage.list('/exports');
await context.storage.delete(file.id);
```

`context.storage.put(...)` est un alias exact de `upload(...)`.

### C. Authentification utilisateur & réinitialisation de mot de passe (`context.auth`)

Les **lectures de session** (`check()`, `id()`, `email()`, `user()`) sont **synchrones (0 RPC)** et alimentées automatiquement lorsque le client envoie un jeton utilisateur (`X-Zenbase-User-Token` ou `Authorization: Bearer zb_token_...`) :

```javascript
if (!context.auth.check()) {
    return { status: 401, data: { message: 'Authentification requise.' } };
}

const userId = context.auth.id();
const email = context.auth.email();
const profile = context.auth.user();
```

Les **actions de réinitialisation de mot de passe** sont **asynchrones (`await`)** et exécutées côté serveur sur le tenant SQLite (`auth_users`, max **5 demandes/invocation**) :

- `await context.auth.forgotPassword(email, { redirectUrl? })` — envoie l'e-mail Zenbase standard (code 6 chiffres valide 15 min + lien cliquable si `redirectUrl` est autorisé en CORS). Réponse neutre anti-énumération (`{ sent: true, expires_in_minutes: 15 }`).
- `await context.auth.generatePasswordReset(email, { redirectUrl? })` — génère `{ generated, email, code, token, reset_url, expires_at, expires_in_minutes }` **sans envoyer l'e-mail par défaut**, idéal pour expédier un e-mail sur-mesure via `context.mail` ou un SMS/WhatsApp via `context.http`.
- `await context.auth.verifyPasswordReset({ email?, code?, token? })` — pré-valide un code ou jeton sans le consommer (`{ valid: true, email, expires_at }`).
- `await context.auth.resetPassword({ email?, code?, token?, newPassword, signIn? })` — consomme le code/jeton, met à jour le mot de passe (bcrypt), révoque les anciennes sessions et retourne `{ reset: true, user, token }` (`token` est `null` si `signIn: false`).

```javascript
// Exemple : e-mail de réinitialisation 100 % personnalisé via context.mail
const reset = await context.auth.generatePasswordReset(event.payload?.email, {
    redirectUrl: 'https://app.mon-domaine.com/reset-password',
});

if (reset.generated) {
    await context.mail.queue({
        to: reset.email,
        subject: 'Réinitialisez votre mot de passe',
        html: `<p>Code : <strong>${reset.code}</strong></p><p><a href="${reset.reset_url}">Changer mon mot de passe</a></p>`,
    });
}

// Toujours retourner une réponse neutre pour éviter l'énumération de comptes
return { status: 200, data: { sent: true, expires_in_minutes: reset.expires_in_minutes } };
```

### D. Variables d'environnement (`context.env` — synchrone, lecture seule)

Fusionne les secrets globaux de l'application et les surcharges locales de la fonction (les locales priment) :

```javascript
const apiKey = context.env.EXTERNAL_API_KEY ?? '';
const mode = context.env.APP_ENV ?? 'production';
```

### E. E-mails transactionnels (`context.mail`)

```javascript
const mailResult = await context.mail.queue({
    to: event.payload?.email,
    reply_to: 'support@mon-app.com',
    subject: 'Confirmation de commande',
    html: '<h1>Merci !</h1><p>Votre commande est confirmée.</p>',
    text: 'Merci ! Votre commande est confirmée.',
});
```

- `send(options)` envoie immédiatement ; `queue(options)` met en file d'attente (recommandé pour les serveurs SMTP lents).
- Limites par défaut (configurables par application) : **5 e-mails/invocation**, **10 destinataires** max (`to` + `cc` + `bcc`), **30 e-mails/min**, corps max **100 Ko**, rejet CR/LF anti-injection.

### F. Client HTTPS sortant anti-SSRF (`context.http`)

```javascript
const res = await context.http
    .withToken(context.env.API_TOKEN ?? '')
    .withHeaders({ 'X-Source': 'zenbase-js' })
    .timeout(3)
    .post('https://api.exemple.com/v1/events', {
        order_id: event.payload?.order_id,
    });

// res = { status, ok, body, json, headers }
```

- **HTTPS uniquement (port 443)**, blocage des hôtes locaux (`localhost`, `*.local`, `*.internal`, métadonnées cloud `169.254.169.254`), validation IP/DNS, redirections HTTP désactivées.
- Limites par défaut : **5 requêtes HTTP/invocation**, timeout `1`–`4` s, réponse max **512 Ko**.

### G. Realtime (`context.realtime`) & Push (`context.push`)

```javascript
// Diffusion Broadcast temps réel (salon broadcast:notifications)
await context.realtime.broadcast('notifications', 'order.created', {
    order_id: 'ord_123',
});

// Notifications Push souveraines (sans avoir besoin de zb_push_key_)
await context.push.sendToTopic('announcements', 'Nouvelle annonce', 'Découvrez la mise à jour !', {
    route: '/news',
});
await context.push.sendToUser(context.auth.id() ?? '', 'Commande prête', 'Votre commande est expédiée.');
await context.push.sendToToken('zb_push_...', 'Alerte', 'Message ciblé');
```

---

## 5. Stubs IDE (`zenbase-functions.d.ts`) & développement local

L'éditeur Monaco du Dashboard active déjà l'autocomplétion sur `context.`, `event.` et vos clés `context.env.*`. Pour coder localement dans **VS Code**, **Cursor** ou **WebStorm** :

1. Téléchargez **`zenbase-functions.d.ts`** depuis **Edge Functions → Stubs IDE → JavaScript / TypeScript (.d.ts)** (ou `GET /dashboard/stubs/zenbase-functions.d.ts`, ou via MCP `zenbase://docs/function-js-stubs`).
2. Placez-le dans votre dossier de fonctions locales et utilisez les annotations JSDoc `@param {ZenbaseEvent} event` et `@param {ZenbaseContext} context`.
3. Importez votre fichier `.js` ou `.mjs` dans le Dashboard (**Importer `.js / .php`**) : le runtime `js` est détecté automatiquement.

---

## 6. Sécurité, limites & configuration serveur Node.js

### A. Protections du Sandbox JS

- **Analyse statique + isolation V8** : interdit `import`, `require()`, `process`, `child_process`, `worker_threads`, `globalThis`, `global`, `__dirname`, `__filename`, `eval()`, `Function()`, `constructor.constructor`, `Reflect.construct()`, `WebAssembly`.
- **Environnement vidé** : `new Worker(..., { env: {} })` n'hérite d'aucune variable système du serveur hôte (`ZENBASE_REALTIME_SECRET`, etc.). `fetch` natif et `Buffer` ne sont pas exposés.
- **Arrêt matériel des boucles infinies** : un `while (true) {}` est stoppé net par `worker.terminate()` sans impacter les connexions WebSocket/SSE actives.

### B. Limites techniques

| Paramètre | Limite par défaut |
| :--- | :--- |
| **Timeout d'exécution** | **5 secondes** (`ZENBASE_JS_FUNCTIONS_TIMEOUT_MS`, max 30 s) |
| **Mémoire V8 par worker** | **64 Mo** (`ZENBASE_JS_FUNCTIONS_MAX_MEMORY_MB`) |
| **Concurrence simultanée** | **8 workers** (`ZENBASE_JS_FUNCTIONS_MAX_CONCURRENT`, HTTP `429` au-delà) |
| **Cycles RPC max par invocation** | **25 cycles** (`ZENBASE_JS_FUNCTIONS_MAX_RPC_ROUNDS`) |
| **Taille maximale du code source** | **128 Ko** (`ZENBASE_JS_FUNCTIONS_MAX_CODE_BYTES`) |
| **Capture `console.*`** | **16 Ko** |

### C. Variables d'environnement (`.env`)

Par défaut, le runner JS réutilise automatiquement `ZENBASE_REALTIME_INTERNAL_URL` et `ZENBASE_REALTIME_SECRET`. Variables optionnelles :

```env
ZENBASE_JS_FUNCTIONS_ENABLED=true
ZENBASE_JS_FUNCTIONS_URL=http://127.0.0.1:6002
ZENBASE_JS_FUNCTIONS_SECRET=votre-secret-hmac-partage
ZENBASE_JS_FUNCTIONS_TIMEOUT_MS=5000
ZENBASE_JS_FUNCTIONS_MAX_RPC_ROUNDS=25
```

---

## 7. Invoquer vos Web Functions

### API REST (`/api/v1`)

| Méthode | Endpoint | Description |
| :--- | :--- | :--- |
| `GET` | `/api/v1/functions` | Liste les fonctions **actives** (`name`, `runtime`, `description`, `is_active`, `created_at`, `updated_at`). |
| `POST` | `/api/v1/functions/{functionName}/invoke` | Invoque la fonction avec le payload JSON fourni. |
| `POST` | `/api/v1/functions/{functionName}` | Alias exact de `/invoke`. |

### SDK `@hacp0012/zenbase-sdk`

```typescript
const { data, error, meta } = await zb.functions.invoke('create-order', {
    product_id: 'prod_123',
    quantity: 2,
});
```

### cURL

```bash
curl -X POST 'https://api.votre-domaine.com/api/v1/functions/create-order/invoke' \
  -H 'Content-Type: application/json' \
  -H 'X-Zenbase-Api-Key: zb_pub_votre_cle_publique' \
  -H 'X-Zenbase-User-Token: zb_token_session_utilisateur' \
  -d '{"product_id": "prod_123", "quantity": 2}'
```
