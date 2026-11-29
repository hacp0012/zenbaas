# Référence API — SDK Dart & Flutter (`zenbase_sdk`)

Référence technique complète du package Pure Dart **`zenbase_sdk`**.

## 1. Client `Zenbase` (alias `BaaSClient`)

| Membre | Type / Signature | Description |
| :--- | :--- | :--- |
| `Zenbase(ZenbaseConfig config)` | Constructeur | Initialise le client avec `endpoint`, `apiKey`, `headers`, `httpClient`, `timeout` et `tokenStorage`. |
| `zb.database` | `DatabaseModule` | Accès aux collections, schémas et requêtes NoSQL JSON1. |
| `zb.auth` | `AuthModule` | Authentification des utilisateurs finaux (`auth_users`). |
| `zb.storage` | `StorageModule` | Stockage et téléchargement de fichiers isolés. |
| `zb.functions` | `FunctionsModule` | Découverte et invocation de Web Functions PHP. |
| `zb.collection(name)` | `CollectionQueryBuilder` | Raccourci direct vers `zb.database.collection(name)`. |
| `zb.setHeader(key, value)` | `void` | Ajoute ou met à jour un en-tête HTTP global. |
| `zb.removeHeader(key)` | `void` | Supprime un en-tête HTTP global. |
| `zb.endpoint` | `String` | URL normalisée de la passerelle API (`/api/v1`). |
| `zb.origin` | `String` | URL racine de l'instance Zenbase. |
| `zb.dispose()` | `Future<void>` | Ferme le client HTTP interne et le flux `onAuthStateChange`. |

## 2. `DatabaseModule` & `CollectionQueryBuilder`

- **Collections** : `listCollections()`, `createCollection(name, {schema})`, `deleteCollection(name)`
- **Chaînage** : `where(field, operator, value)`, `whereEquals(field, value)`, `whereIn(field, values)`, `whereContains(field, value)`, `orderBy(field, {direction})`, `limit(count)`, `offset(count)`
- **Exécution** : `get()`, `select()`, `first()`, `count()`, `exists([id])`, `paginate({page, perPage, search, orderBy, direction})`, `find(id)`, `create(data)`, `update(id, partial, {replace})`, `replace(id, data)`, `upsert(id, data, {replace})`, `delete(id)`
- **Schémas** : `getSchema()`, `setSchema(schema)`, `deleteCollection()`
- **BLOB** : `ZenbaseBlob.fromBytes`, `fromBase64`, `fromText`, `isBlob`, `toBytes`, `toText`, `toDataUrl`

## 3. `AuthModule`

- `signUp({required email, required password, name})`
- `signInWithPassword({required email, required password})` / `signIn(...)`
- `sendOtp(email)` & `verifyOtp({required email, required code})`
- `getUser()`, `updatePassword({currentPassword, required newPassword})`, `signOut()`
- `restoreSession({fetchUser = true})`, `clearSession()`, `setToken(token)`
- Getters : `isAuthenticated`, `token`, `currentUser`, `Stream<ZenbaseAuthStateChange> onAuthStateChange`
- Interface de persistance : `ZenbaseTokenStorage` (`InMemoryTokenStorage` par défaut)

## 4. `StorageModule`

- `uploadBytes({required path, required bytes, folder, filename, mimeType})`
- `uploadText({required path, required content, folder, filename, mimeType})`
- `list({folder})`, `getUsage()`, `getPublicUrl(idOrPath)`, `getDownloadUrl(idOrPath)`, `download(idOrPath)`, `delete(idOrPath)`, `deleteMany(idsOrPaths)`

## 5. `FunctionsModule`

- `list()` -> `Future<ZenbaseResponse<List<ZenbaseFunctionSummary>>>`
- `invoke<T>(functionName, {payload, headers, parser})` -> `Future<ZenbaseResponse<T>>`
