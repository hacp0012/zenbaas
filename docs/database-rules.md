# Règles de Sécurité de la Base de Données (Collection Security Rules / RLS)

Les **Règles de Sécurité de la Base de Données** de Zenbase jouent le rôle de **pare-feu fin par collection et par document** (équivalent moderne de *Firebase Security Rules* et *Supabase Row-Level Security*) pour toutes les requêtes directes utilisant la **clé publique (`zb_pub_...`)**.

Elles permettent à vos applications frontends (**React, Next.js, Vue, Flutter/Dart**) d'interroger et de modifier directement vos collections NoSQL SQLite JSON1 en toute sécurité, sans avoir à écrire une Web Function pour chaque opération CRUD.

---

## 1. Pourquoi des règles de sécurité ?

La clé publique `zb_pub_...` est exposée dans le code client (navigateur ou application mobile). Le **CORS** empêche un *autre domaine web* d'appeler votre API, mais **ne protège pas** contre un utilisateur malveillant qui inspecte ses propres requêtes (DevTools ou `curl`) avec votre `zb_pub_...`.

Les règles de sécurité résolvent ce problème côté serveur :
- **Contrôle fin par opération** : `list`, `get`, `create`, `update`, `delete`.
- **Isolation par propriétaire (RLS)** : un utilisateur connecté (`auth.id`) ne voit et ne modifie que ses propres documents.
- **Filtrage SQLite JSON1 natif (pushdown)** : sur `list`, `count` et `paginate`, la règle est compilée en clause `WHERE json_extract(...)` paramétrée, garantissant des totaux et des pages exacts sans charger toute la collection en mémoire.
- **Protection des champs sensibles** : empêchez la modification de colonnes critiques (`role`, `is_paid`, `status`, `user_id`) depuis le client grâce à la variable `changed`.
- **Zéro `eval()`** : le moteur utilise un parser récursif descendant strict et borné (aucune exécution de code PHP).

---

## 2. Qui est soumis aux règles ? (Bypass Admin & DDL)

| Contexte d'accès | Règles évaluées ? | Opérations DDL (`POST/DELETE /collections`, `PUT /schema`, `GET/PUT /rules`) |
| :--- | :--- | :--- |
| **Clé publique (`zb_pub_...`)** — Web / Mobile | ✅ **Oui** (avec session `zb_token_...` optionnelle) | ❌ **Refusées (`403 Forbidden`)** |
| **Clé secrète (`zb_sec_...`)** — Backend / Worker | 🔓 **Bypass Admin** | ✅ Autorisées |
| **Web Functions PHP (`$context->database`)** | 🔓 **Bypass Admin** | ✅ Autorisées |
| **Dashboard Explorer & Serveur MCP** | 🔓 **Bypass Admin** | ✅ Autorisées |

> **Règle d'or :** Ne mettez **jamais** `zb_sec_...` dans un frontend Web ou une app mobile. Utilisez `zb_pub_...` + `zb.auth` + les Règles de Sécurité.

---

## 3. Politique par défaut (`open` vs `deny`)

Chaque application dispose d'une **politique par défaut** pour les collections qui n'ont pas encore de règles explicites (`rules: null`), configurable dans **Dashboard > Base de données** :

- **`open` (Développement / rétrocompatible)** : une collection sans règles reste accessible via `zb_pub_...`. Un indicateur ambre s'affiche dans la console et la collection est signalée dans l'audit `zenbase://app/security`.
- **`deny` (Production stricte — recommandé)** : toute collection sans règles explicites renvoie **`403 Forbidden`** sur `zb_pub_...`. Vous ouvrez uniquement ce que vous déclarez explicitement.

---

## 4. Les 5 Opérations & Variables Disponibles

Une configuration de règles définit une expression booléenne pour chacune des 5 opérations :

| Opération | Routes API couvertes | Variables autorisées | Comportement en cas de refus |
| :--- | :--- | :--- | :--- |
| **`list`** | `GET /records`, `GET /count`, `GET /paginate` | `auth`, `doc` | `403` si toujours faux (ex. `false` ou anonyme sur `auth != null`), sinon **filtrage SQLite JSON1** automatique |
| **`get`** | `GET /records/{id}` | `auth`, `doc` | `403 Forbidden` (`404` si le document n'existe pas) |
| **`create`** | `POST /records` (et `PUT ?_upsert=true` si absent) | `auth`, `input` | `403 Forbidden` avant insertion |
| **`update`** | `PUT / PATCH /records/{id}` | `auth`, `doc`, `input`, `changed` | `403 Forbidden` avant modification |
| **`delete`** | `DELETE /records/{id}` | `auth`, `doc` | `403 Forbidden` avant suppression |

### Détail des variables

1. **`auth`** : `null` si l'appel est anonyme, ou objet session de l'utilisateur authentifié (`zb_token_...`) :
   - `auth.id` (UUID de l'utilisateur tenant)
   - `auth.email` (adresse e-mail)
   - `auth.name` (nom ou `null`)
   - `auth.auth_method` (`"password"` ou `"otp"`)
   - `auth.is_blocked` (booléen)
2. **`doc`** : document existant dans la collection :
   - Champs système : `doc.id`, `doc.created_at`, `doc.updated_at`
   - Champs JSON : `doc.user_id`, `doc.status`, `doc.published`, `doc.meta.team_id` (jusqu'à 6 niveaux d'imbrication)
3. **`input`** : payload JSON soumis :
   - Sur `create` : les données envoyées par le client.
   - Sur `update` : le **document résultant fusionné** (valeurs existantes + champs modifiés), ce qui permet de vérifier l'état final du document (ex. `input.user_id == doc.user_id`).
4. **`changed`** *(sur `update` uniquement)* : tableau contenant les noms des champs top-level effectivement modifiés par la requête. Exemple :
   ```text
   !('role' in changed) && !('is_paid' in changed)
   ```

---

## 5. Grammaire & Opérateurs Supportés

- **Logiques** : `&&` (ET), `||` (OU), `!` (NON), parenthèses `(...)`
- **Comparaisons** : `==`, `!=`, `>`, `>=`, `<`, `<=`
- **Appartenance / Contenance** :
  - `in` : vérifie qu'une valeur appartient à un tableau littéral ou un champ tableau (`doc.status in ['published', 'featured']`, `auth.id in doc.member_ids`, `!('role' in changed)`).
  - `contains` : vérifie qu'un tableau contient un élément ou qu'une chaîne contient une sous-chaîne (`doc.tags contains 'public'`).
- **Littéraux** : `true`, `false`, `null`, nombres (`0`, `42`, `19.99`), chaînes (`'draft'`, `"published"`), tableaux scalaires (`['a', 'b']`).
- **Limites de sécurité** : max `512` caractères, `128` jetons, profondeur d'imbrication `12`.

---

## 6. Les 5 Presets Prêts à l'Emploi

Depuis le Dashboard, l'API REST ou MCP, vous pouvez appliquer un preset en 1 clic :

| Preset | `list` / `get` | `create` | `update` | `delete` | Cas d'usage |
| :--- | :--- | :--- | :--- | :--- | :--- |
| **`public_read_server_write`** | `true` | `false` | `false` | `false` | Catalogue produits, FAQ, pages vitrine |
| **`authenticated_full`** | `auth != null` | `auth != null` | `auth != null` | `auth != null` | Espace collaboratif interne |
| **`owner_only`** | `auth != null && doc.user_id == auth.id` | `auth != null && input.user_id == auth.id` | `auth != null && doc.user_id == auth.id && input.user_id == doc.user_id` | `auth != null && doc.user_id == auth.id` | Notes privées, paniers, profils, commandes |
| **`public_read_owner_write`** | `true` | `auth != null && input.user_id == auth.id` | `auth != null && doc.user_id == auth.id && input.user_id == doc.user_id` | `auth != null && doc.user_id == auth.id` | Commentaires, avis clients, forum public |
| **`server_only`** | `false` | `false` | `false` | `false` | Logs d'audit, factures, données strictement backend |

---

## 7. Recettes Pratiques

### A. Blog multi-auteurs (articles publiés publics, brouillons privés)

```json
{
  "list": "doc.published == true || (auth != null && doc.author_id == auth.id)",
  "get": "doc.published == true || (auth != null && doc.author_id == auth.id)",
  "create": "auth != null && input.author_id == auth.id",
  "update": "auth != null && doc.author_id == auth.id && input.author_id == doc.author_id",
  "delete": "auth != null && doc.author_id == auth.id"
}
```

### B. Commandes E-commerce avec champs immuables

Un client peut consulter ses propres commandes et créer une commande en statut `pending`, modifier uniquement son adresse de livraison tant qu'elle n'est pas payée, et ne jamais modifier `is_paid`, `total` ou `user_id` :

```json
{
  "list": "auth != null && doc.user_id == auth.id",
  "get": "auth != null && doc.user_id == auth.id",
  "create": "auth != null && input.user_id == auth.id && input.status == 'pending' && input.is_paid == false",
  "update": "auth != null && doc.user_id == auth.id && doc.is_paid == false && !('user_id' in changed) && !('is_paid' in changed) && !('total' in changed)",
  "delete": "false"
}
```

### C. Espace collaboratif par équipe (`member_ids`)

```json
{
  "list": "auth != null && auth.id in doc.member_ids",
  "get": "auth != null && auth.id in doc.member_ids",
  "create": "auth != null && input.owner_id == auth.id && auth.id in input.member_ids",
  "update": "auth != null && auth.id in doc.member_ids && !('owner_id' in changed)",
  "delete": "auth != null && doc.owner_id == auth.id"
}
```

---

## 8. Utilisation avec les SDKs (JS/TS & Flutter/Dart)

Lorsque des règles `owner_only` sont actives, il suffit que l'utilisateur soit connecté via `zb.auth` — le SDK attache automatiquement son jeton `zb_token_...` :

```typescript
// JS / TypeScript (@hacp0012/zenbase-sdk)
const { data: session } = await zb.auth.signInWithPassword('alice@example.com', 'secret');

// Crée un document appartenant à l'utilisateur connecté
await zb.collection('notes').create({
  user_id: session!.user.id,
  title: 'Ma note privée',
});

// Ne retourne automatiquement QUE les notes d'Alice (filtrage SQLite JSON1)
const { data: myNotes, error } = await zb.collection('notes').paginate({ page: 1, perPage: 20 });
```

```dart
// Dart / Flutter (zenbase_sdk)
final session = await zb.auth.signInWithPassword('alice@example.com', 'secret');

await zb.collection('notes').create({
  'user_id': session.data!.user.id,
  'title': 'Ma note privée',
});

// Ne retourne automatiquement QUE les notes d'Alice
final myNotes = await zb.collection('notes').paginate(page: 1, perPage: 20);
```

---

## 9. Gestion via Dashboard, API REST & Serveur MCP

### Dashboard + Simulateur (Playground)
Dans **Dashboard > Base de données**, sélectionnez une collection puis cliquez sur **Règles de sécurité** :
1. Choisissez un **preset en 1 clic** ou personnalisez les 5 expressions.
2. Ouvrez l'onglet **Simulateur (Playground)** pour tester n'importe quelle opération (`list`, `get`, `create`, `update`, `delete`) en simulant un visiteur anonyme ou un vrai utilisateur de votre application, avec aperçu immédiat du verdict (`AUTORISÉ` / `REFUSÉ`) et de la clause **SQLite JSON1 WHERE** générée.

### API REST (clé secrète `zb_sec_...` requise)

```bash
# Lire les règles d'une collection
curl -X GET https://votre-zenbase.tld/api/v1/collections/orders/rules \
  -H "X-Zenbase-Api-Key: zb_sec_..."

# Appliquer un preset ou des règles personnalisées
curl -X PUT https://votre-zenbase.tld/api/v1/collections/orders/rules \
  -H "X-Zenbase-Api-Key: zb_sec_..." \
  -H "Content-Type: application/json" \
  -d '{
    "preset": "owner_only"
  }'
```

### Serveur MCP (Agents IA)
- `get_collection_rules` (lecture seule) : inspecte les règles et la politique par défaut.
- `update_collection_rules` (écriture DB) : applique un preset ou des expressions validées.
- `zenbase://app/security` : détecte automatiquement les collections sans règles (`unprotected_collections`) avant mise en production.
- Prompt `design-security-rules` : conçoit des règles sur-mesure à partir du schéma de la collection.

---

## 10. Interaction avec Zenbase Realtime

Lorsqu'un client se connecte à **Zenbase Realtime** avec `zb_pub_...`, `RealtimeTokenService` évalue la règle `list` de chaque collection :
- Toute collection dont la règle `list` est **strictement refusée** pour cet utilisateur (ex. `server_only` ou `auth != null` pour un visiteur anonyme) est automatiquement ajoutée à `denied_collections` dans le ticket JWT : le serveur WebSocket/SSE rejette tout abonnement à `db:<collection>`.
- **Important pour les données privées par utilisateur (RLS par ligne)** : les salons `db:<collection>` diffusent au niveau de la collection entière. Pour des notifications privées par utilisateur sans exposer les événements d'autres utilisateurs, préférez des salons `broadcast:user-<id>` émis depuis une Web Function (`$context->realtime->broadcast`) ou **Zenbase Push** (`$context->push->sendToUser`).
