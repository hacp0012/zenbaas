# Web Functions (JS & PHP) — `@hacp0012/zenbase-sdk`

Le module `zb.functions` permet de découvrir et d'invoquer vos **Web Functions Serverless (JavaScript Node.js ou PHP)** déployées dans le bac à sable isolé de votre application depuis le navigateur ou Node.js.

> Pour tout savoir sur l'écriture des fonctions côté serveur (`event`, `context`, sécurité du sandbox et **stubs IDE `zenbase-functions.d.ts` / `zenbase-stubs.php`**), consultez les guides [Web Functions JavaScript (Node.js)](../../../docs/web-functions-js.md) et [Web Functions PHP](../../../docs/web-functions-php.md).

---

## 1. Lister les fonctions actives (`list`)

Récupérez la liste des Web Functions actives disponibles pour l'application courante (avec leur `runtime` : `'js'` ou `'php'`, sans exposer leur code source ni leurs variables d'environnement secrètes) :

```typescript
const { data: availableFunctions, error } = await zb.functions.list();

if (!error && availableFunctions) {
  for (const fn of availableFunctions) {
    console.log(`[${fn.runtime ?? 'php'}]`, fn.name, '—', fn.description);
  }
}
```

---

## 2. Invoquer une Web Function (`invoke`)

Invoquez une fonction par son slug (quel que soit son runtime JS ou PHP) en lui transmettant un payload JSON et des en-têtes HTTP personnalisés optionnels. Si un utilisateur est connecté via `zb.auth`, son token de session est automatiquement transmis et accessible via `context.auth` (`$context->auth` en PHP) :

```typescript
interface WelcomeResponse {
  success: boolean;
  item_id: string;
  sender: string;
  caller: string | null;
}

const { data, error, meta } = await zb.functions.invoke<WelcomeResponse>(
  'send-welcome-email',
  {
    name: 'Alex',
    plan: 'starter',
  },
  {
    headers: { 'X-Idempotency-Key': 'welcome-alex-001' },
  }
);

if (!error) {
  console.log('ID créé par la fonction :', data?.item_id);
  console.log('Temps d\'exécution :', meta?.duration_ms, 'ms');
}
```

---

## 3. Exemple de Web Function JavaScript (recommandé)

```javascript
/**
 * @param {ZenbaseEvent} event
 * @param {ZenbaseContext} context
 */
export default async function (event, context) {
    const name = event.payload?.name ?? 'Utilisateur';

    // Accès direct à la base SQLite NoSQL de l'application
    const newItem = await context.database.collection('notifications').create({
        message: `Bienvenue, ${name} !`,
        read: false,
        created_at: Math.floor(Date.now() / 1000),
    });

    // Lecture d'une variable d'environnement secrète configurée dans le Dashboard
    const sender = context.env.MAIL_FROM ?? 'noreply@zenbase.local';

    // Vérification optionnelle de l'utilisateur authentifié qui appelle la fonction
    const callerEmail = context.auth.email();

    return {
        status: 201,
        data: {
            success: true,
            item_id: newItem.id,
            sender,
            caller: callerEmail,
        },
    };
}
```

> Les Web Functions PHP (`runtime: "php"`, `return function ($event, $context) { ... };`) restent également prises en charge. Consultez les guides complets [Web Functions JavaScript](../../../docs/web-functions-js.md) et [Web Functions PHP](../../../docs/web-functions-php.md).
