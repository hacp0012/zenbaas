# Web Functions PHP (PHP 8.5 Serverless)

Les **Web Functions PHP** (`runtime: "php"`) vous permettent d'exécuter du code métier **PHP Serverless** côté serveur, dans un bac à sable isolé propre à chaque application Zenbase.

Chaque fonction dispose d'un accès natif à la **base de données NoSQL SQLite**, au **stockage de fichiers**, au **contexte d'authentification utilisateur**, aux **variables d'environnement secrètes**, aux **e-mails transactionnels**, au **client HTTPS anti-SSRF**, à **Zenbase Realtime** et à **Zenbase Push**.

> **Recommandé pour les nouvelles fonctions :** Zenbase prend également en charge les [Web Functions JavaScript (Node.js `worker_threads`)](./web-functions-js.md), proposées par défaut dans le Dashboard.
> Consultez également le guide [Web Functions du SDK JS/TS](../sdks/js-ts/docs/functions.md) et la [Référence API du SDK JS/TS](../sdks/js-ts/docs/reference.md).

---

## 1. Architecture et cycle d'exécution

Lorsqu'une Web Function PHP est invoquée via la passerelle `/api/v1`, depuis le testeur intégré du Dashboard ou via MCP, le moteur `FunctionRunnerService` (via `PhpFunctionRuntime`) applique systématiquement le cycle suivant :

1. **Résolution & statut** : vérifie que la fonction existe pour l'application courante (`404` sinon) et qu'elle est active (`is_active = true`, sinon `403`).
2. **Validation statique (Sandbox)** : analyse lexicale du code PHP (`token_get_all`) pour bloquer toute fonction ou instruction système interdite.
3. **Isolation du tenant** : connexion automatique au fichier SQLite isolé de l'application courante.
4. **Injection du contexte** : fusion des variables d'environnement globales de l'application avec celles spécifiques à la fonction, puis instanciation de `$context` (`ZenbaseFunctionContext`).
5. **Exécution encadrée** : exécution de la closure PHP avec un **timeout strict de 5 secondes** et capture de la sortie standard (`stdout`).
6. **Journalisation** : enregistrement automatique dans l'historique d'exécution de la fonction (les **50 dernières exécutions** sont conservées).

---

## 2. Anatomie d'une Web Function PHP

Une Web Function PHP Zenbase est un script retournant une **fonction anonyme (closure)** recevant deux paramètres : `$event` et `$context`.

```php
<?php

return function ($event, $context) {
    /** @var \Zenbase\Context $context */

    // 1. Lire le payload JSON entrant
    $name = $event['payload']['name'] ?? 'Développeur Zenbase';

    // 2. Interagir avec la base NoSQL isolée de l'application
    $record = $context->database->collection('events')->create([
        'greeting' => "Bonjour, {$name} !",
        'user_id' => $context->auth->id(),
        'timestamp' => time(),
    ]);

    // 3. Lire un secret configuré dans le Dashboard
    $appEnv = $context->env['APP_ENV'] ?? 'production';

    // 4. Retourner une réponse HTTP structurée
    return [
        'status' => 201,
        'data' => [
            'success' => true,
            'environment' => $appEnv,
            'record' => $record,
        ],
    ];
};
```

### Règles de syntaxe importantes

- **Balise `<?php` optionnelle** : elle est nettoyée automatiquement lors de la compilation.
- **Démarrer directement par `return function (...)`** : après l'éventuelle balise `<?php`, le script doit commencer immédiatement par `return function ($event, $context)`. Ne placez pas d'instruction `use`, ni de bloc commentaire PHPDoc avant `return` ; placez vos annotations `/** @var ... */` **à l'intérieur** de la closure.
- **Nommage (slug)** : le nom d'une fonction est unique par application, limité à **64 caractères** et doit correspondre à l'expression `^[a-zA-Z0-9_-]+$` (ex. `send-welcome-email`, `stripe_webhook`).

---

## 3. L'objet `$event` (Données entrantes)

Le premier argument `$event` est un tableau associatif contenant les données envoyées par le client ainsi que les en-têtes HTTP de la requête :

| Clé | Type | Description |
| :--- | :--- | :--- |
| `$event['payload']` | `array<string, mixed>` | Corps JSON / paramètres de la requête entrante (`$request->all()` via l'API ou JSON saisi dans le testeur du Dashboard). |
| `$event['headers']` | `array<string, mixed>` | En-têtes HTTP de la requête entrante (`$request->headers->all()` via l'API, ou `['X-Zenbase-Dashboard-Test' => '1']` depuis le Dashboard). |
| `$event['<cle>']` | `mixed` | Raccourci : les clés de premier niveau du payload sont également décompressées à la racine de `$event`. Préférez `$event['payload']['<cle>']` pour éviter toute collision avec `'payload'` ou `'headers'`. |

> **Note sur les en-têtes HTTP :** via la passerelle API `/api/v1`, `$event['headers']` provient de `$request->headers->all()`, où les noms d'en-têtes sont en minuscules et chaque valeur est un tableau de chaînes (ex. `$event['headers']['x-signature'][0] ?? null`).

---

## 4. Format de réponse, codes HTTP et journaux

### A. Retourner un code HTTP personnalisé

Pour contrôler le statut HTTP renvoyé par l'API, retournez un tableau contenant à la fois une clé numérique `'status'` (entre `100` et `599`) et une clé `'data'` :

```php
return [
    'status' => 422,
    'data' => [
        'message' => 'Le champ email est requis.',
    ],
];
```

Si la valeur retournée ne contient pas la paire `['status' => int, 'data' => ...]`, Zenbase renvoie automatiquement le statut HTTP **`200`** avec la valeur retournée placée dans `'data'`.

### B. Enveloppe JSON renvoyée au client

La passerelle `/api/v1/functions/{functionName}/invoke` encapsule toujours la réponse dans le format standard Zenbase :

```json
{
  "data": {
    "success": true,
    "record": { "id": "550e8400-e29b-41d4-a716-446655440000" }
  },
  "error": null,
  "meta": {
    "duration_ms": 8.42,
    "status": 201
  }
}
```

En cas d'exception PHP non attrapée ou de violation du sandbox, le serveur retourne HTTP **`500`** avec `"data": null` et le message d'erreur dans `"error"`.

### C. Capture des logs (`echo` / `print`)

Toute sortie écrite sur `stdout` (via `echo` ou `print`) pendant l'exécution est interceptée via tampon de sortie (`ob_start`) afin de ne pas corrompre la réponse JSON. Elle est enregistrée dans le champ `output` du journal d'exécution, consultable dans l'onglet **Logs** de l'IDE du Dashboard.

---

## 5. Référence de l'objet `$context`

Le second argument `$context` est une instance de `ZenbaseFunctionContext` exposant 8 services isolés pour l'application courante :

- `$context->database` — Moteur NoSQL SQLite JSON1 (`NoSqlDatabaseEngine`)
- `$context->storage` — Gestionnaire de fichiers isolé (`FunctionStorageService`)
- `$context->auth` — Contexte utilisateur authentifié (`FunctionAuthContext`)
- `$context->env` — Variables d'environnement secrètes fusionnées
- `$context->mail` — Envoi d'e-mails sécurisé et limité en débit (`FunctionMailService`)
- `$context->http` — Client HTTPS sortant protégé contre le SSRF (`FunctionHttpClient`)
- `$context->realtime` — Diffusion temps réel Broadcast (`FunctionRealtimeService`)
- `$context->push` — Notifications Push souveraines (`FunctionPushService`)

### A. Base de données NoSQL (`$context->database`)

```php
// Créer un document (crée la collection automatiquement si besoin)
$order = $context->database->collection('orders')->create([
    'customer' => 'Alice',
    'total' => 149.90,
    'status' => 'pending',
]);

// Filtrer, trier et paginer via SQLite JSON1
$pendingOrders = $context->database->collection('orders')
    ->where('status', '==', 'pending')
    ->where('total', '>=', 50)
    ->orderBy('created_at', 'desc')
    ->limit(20)
    ->offset(0)
    ->get();

// Récupérer par UUID, mettre à jour, supprimer
$found = $context->database->collection('orders')->find($order['id']);
$updated = $context->database->collection('orders')->update($order['id'], ['status' => 'paid']);
$deleted = $context->database->collection('orders')->delete($order['id']);

// Lister toutes les collections de l'application
$collections = $context->database->listCollections();
```

#### Méthodes disponibles sur `$context->database->collection($name)`

| Méthode | Signature | Retour | Description |
| :--- | :--- | :--- | :--- |
| `where` | `where(string $field, string $operator, mixed $value = null)` | `self` | Ajoute un filtre JSON1 (supporte aussi `author.name` et la forme courte `where('active', true)`). |
| `orderBy` | `orderBy(string $field, string $direction = 'asc')` | `self` | Trie sur un champ JSON ou une colonne système (`id`, `created_at`, `updated_at`). |
| `limit` | `limit(int $limit)` | `self` | Limite le nombre de résultats (plafonné à `1000`). |
| `offset` | `offset(int $offset)` | `self` | Ignore les `N` premiers résultats. |
| `get` / `select` | `get()` | `array<int, array<string, mixed>>` | Exécute la requête et retourne les documents correspondants. |
| `find` | `find(string $id)` | `array<string, mixed>\|null` | Récupère un document par son identifiant ou `null`. |
| `create` | `create(array $data)` | `array<string, mixed>` | Insère un document JSON (valide le schéma s'il existe et normalise les champs BLOB). |
| `update` | `update(string $id, array $data)` | `array<string, mixed>\|null` | Met à jour partiellement un document existant. |
| `delete` | `delete(string $id)` | `bool` | Supprime le document par son identifiant. |
| `getSchema` / `setSchema` | `getSchema()` / `setSchema(?array $schema)` | `array<string, mixed>\|null` | Lit ou définit le schéma de validation de la collection. |

Opérateurs acceptés : `'='`, `'=='`, `'!='`, `'<>'`, `'>'`, `'>='`, `'<'`, `'<='`, `'contains'`, `'like'`, `'in'`.

### B. Stockage de fichiers (`$context->storage`)

| Méthode | Signature | Retour | Description |
| :--- | :--- | :--- | :--- |
| `upload` / `put` | `upload(string $path, string $contents, string $mimeType = 'text/plain')` | `array{id, url, path, original_name, size}` | Enregistre un fichier dans l'espace isolé de l'application (respecte le quota). |
| `list` | `list(?string $folder = null)` | `array<int, array<string, mixed>>` | Liste les fichiers de l'application, optionnellement filtrés par dossier. |
| `delete` | `delete(string $fileIdOrPath)` | `bool` | Supprime un fichier par UUID, chemin relatif ou nom original. |

### C. Utilisateur authentifié & réinitialisation de mot de passe (`$context->auth`)

| Méthode | Signature | Retour | Description |
| :--- | :--- | :--- | :--- |
| `check` | `check()` | `bool` | `true` si la requête porte un jeton utilisateur valide. |
| `user` | `user()` | `array{id, email, auth_method, created_at}\|null` | Profil de l'utilisateur authentifié ou `null`. |
| `id` / `email` | `id()` / `email()` | `string\|null` | UUID ou e-mail de l'utilisateur authentifié. |
| `forgotPassword` | `forgotPassword(string $email, string\|array\|null $options = null)` | `array{sent, expires_in_minutes}` | Envoie l'e-mail Zenbase standard (code 6 chiffres + lien optionnel validé CORS). Réponse neutre anti-énumération (max 5/invocation). |
| `generatePasswordReset` | `generatePasswordReset(string $email, string\|array\|null $options = null)` | `array{generated, email, code, token, reset_url, expires_at, expires_in_minutes}` | Génère le code et le jeton **sans envoyer l'e-mail par défaut** pour utiliser votre propre template (`$context->mail`) ou SMS/WhatsApp (`$context->http`). |
| `verifyPasswordReset` | `verifyPasswordReset(array $params)` | `array{valid, email, expires_at}` | Pré-valide `['email' => ..., 'code' => ...]` ou `['token' => ...]` sans le consommer. |
| `resetPassword` | `resetPassword(array $params)` | `array{reset, user, token}` | Applique `new_password` (min 6 car.), révoque les anciennes sessions et retourne un nouveau `token` si `sign_in` vaut `true` (défaut). |

```php
// Exemple : générer un code/lien et envoyer un e-mail sur-mesure
$reset = $context->auth->generatePasswordReset($event['payload']['email'], [
    'redirect_url' => 'https://app.mon-domaine.com/reset-password',
]);

if ($reset['generated']) {
    $context->mail->queue([
        'to' => $reset['email'],
        'subject' => 'Réinitialisation de votre mot de passe',
        'html' => "<p>Code : <strong>{$reset['code']}</strong></p><p><a href=\"{$reset['reset_url']}\">Réinitialiser</a></p>",
    ]);
}

return ['status' => 200, 'data' => ['sent' => true, 'expires_in_minutes' => $reset['expires_in_minutes']]];
```

### D. Variables d'environnement (`$context->env`)

Tableau associatif `array<string, string>` fusionnant variables globales et locales (les variables locales surchargent les globales). Gérez-les dans **Edge Functions → Secrets**.

### E. Envoi d'e-mails sécurisé (`$context->mail`)

```php
$result = $context->mail->queue([
    'to' => $event['payload']['email'],
    'reply_to' => 'support@mon-app.com',
    'subject' => 'Confirmation de votre inscription',
    'html' => '<h1>Bienvenue !</h1><p>Votre compte est prêt.</p>',
    'text' => 'Bienvenue ! Votre compte est prêt.',
]);
```

- `send(array $options)` ou `queue(array $options)` (recommandé pour les transports SMTP lents).
- Garde-fous par défaut : max **5 e-mails/invocation**, **10 destinataires** cumulés, **30 e-mails/min**, corps max **100 Ko**, rejet CR/LF anti-injection.

### F. Client HTTPS sortant anti-SSRF (`$context->http`)

```php
$res = $context->http
    ->withToken($context->env['API_TOKEN'] ?? '')
    ->timeout(3)
    ->post('https://api.exemple.com/v1/events', ['event' => 'ping']);
```

- **HTTPS uniquement (port 443)**, hôtes internes et IP privées/métadonnées bloqués (y compris après résolution DNS), redirections désactivées (`withoutRedirecting`), max **5 requêtes/invocation**, timeout `1`–`4` s, corps max **512 Ko**.

### G. Realtime (`$context->realtime`) & Push (`$context->push`)

```php
$context->realtime->broadcast('lobby', 'order.paid', ['order_id' => 'ORD-99']);
$context->push->sendToTopic('news', 'Nouvel article', 'Découvrez notre guide !', ['slug' => 'guide']);
```

---

## 6. Stubs IDE (`zenbase-stubs.php`) et développement local

Pour bénéficier de l'autocomplétion locale dans **VS Code (Intelephense)** ou **PhpStorm**, téléchargez **`zenbase-stubs.php`** depuis **Edge Functions → Stubs IDE → PHP (.php)** (ou `GET /dashboard/stubs/zenbase-stubs.php`, ou via MCP `zenbase://docs/function-stubs`).

> **Deux erreurs à éviter avec les stubs PHP :**
> 1. **N'utilisez pas de type-hint PHP natif** `return function ($event, \Zenbase\Context $context)` : utilisez toujours `/** @var \Zenbase\Context $context */` **à l'intérieur** de la closure.
> 2. **Ne placez ni `use` ni PHPDoc avant `return function(...)`** : le script doit démarrer directement par `return`.

---

## 7. Sécurité et limites du Sandbox PHP

Chaque script PHP est validé par l'analyseur lexical (`token_get_all`) lors de l'enregistrement, de l'import et avant exécution :

| Catégorie | Éléments bloqués par le sandbox |
| :--- | :--- |
| **Opérateur shell** | Opérateur backtick (`` `...` ``) |
| **Instructions de langage** | `eval`, `include`, `include_once`, `require`, `require_once`, `exit`, `die` |
| **Commandes & processus** | `exec`, `shell_exec`, `system`, `passthru`, `proc_open`, `popen`, `pcntl_*`, `posix_*` |
| **Évaluation dynamique** | `assert`, `create_function`, `dl` |
| **Système de fichiers serveur** | `file_get_contents`, `file_put_contents`, `fopen`, `fwrite`, `unlink`, `rmdir`, `mkdir`, `chmod`, `chown`, `symlink`, `link` |
| **Sockets & cURL bas niveau** | `fsockopen`, `pfsockopen`, `stream_socket_client`, `stream_socket_server`, `curl_exec`, `curl_multi_exec` |
| **Environnement serveur** | `phpinfo`, `getenv`, `putenv`, `ini_set`, `ini_alter`, `apache_setenv` |

| Paramètre | Limite |
| :--- | :--- |
| **Durée maximale d'exécution** | **5 secondes** par invocation |
| **Taille d'un fichier `.php` importé** | **1 Mo** maximum |
| **Historique conservé** | **50 dernières exécutions** par fonction |
| **Limite de requête NoSQL** | **1 000 documents** maximum |

---

## 8. Exemples complets PHP

### A. Endpoint protégé par authentification

```php
<?php

return function ($event, $context) {
    /** @var \Zenbase\Context $context */

    if (! $context->auth->check()) {
        return ['status' => 401, 'data' => ['message' => 'Veuillez vous connecter.']];
    }

    $subject = trim((string) ($event['payload']['subject'] ?? ''));
    if ($subject === '') {
        return ['status' => 422, 'data' => ['message' => 'Le champ subject est obligatoire.']];
    }

    $ticket = $context->database->collection('support_tickets')->create([
        'subject' => $subject,
        'status' => 'open',
        'author_id' => $context->auth->id(),
    ]);

    return ['status' => 201, 'data' => ['ticket' => $ticket]];
};
```

### B. Validation d'une signature Webhook HMAC SHA-256

```php
<?php

return function ($event, $context) {
    /** @var \Zenbase\Context $context */

    $secret = $context->env['WEBHOOK_SECRET'] ?? '';
    if ($secret === '') {
        return ['status' => 500, 'data' => ['message' => 'WEBHOOK_SECRET non configuré.']];
    }

    $providedSig = (string) ($event['headers']['x-webhook-signature'][0] ?? '');
    $expectedSig = hash_hmac('sha256', (string) json_encode($event['payload']), $secret);

    if (! hash_equals($expectedSig, $providedSig)) {
        return ['status' => 401, 'data' => ['message' => 'Signature webhook invalide.']];
    }

    $log = $context->database->collection('webhook_events')->create([
        'type' => $event['payload']['type'] ?? 'unknown',
        'payload' => $event['payload'],
        'received_at' => date('c'),
    ]);

    return ['status' => 200, 'data' => ['received' => true, 'event_id' => $log['id']]];
};
```
