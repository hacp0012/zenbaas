# SDK Dart & Flutter (`zenbase_sdk`)

Bienvenue dans la documentation officielle du package Pure Dart **`zenbase_sdk`** — le client universel **Dart** et **Flutter** pour la plateforme Backend-as-a-Service **Zenbase**.

Conçu en **100 % Pure Dart** (uniquement basé sur les packages officiels `http` et `web_socket_channel`, sans dépendance native bloquante), `zenbase_sdk` fonctionne nativement sur :
- **Flutter Mobile** : iOS & Android
- **Flutter Desktop & Web** : Windows, macOS, Linux & Web (Wasm / JS)
- **Dart Serveur & CLI** : backends Dart, scripts d'automatisation et workers

---

## Installation & Démarrage Rapide

### 1. Ajouter le package dans `pubspec.yaml`

```yaml
dependencies:
  zenbase_sdk: ^0.1.0
```

Ou en dépendance locale depuis le monorepo :

```yaml
dependencies:
  zenbase_sdk:
    path: ../sdks/dart
```

Puis exécutez :

```bash
dart pub get
# ou dans un projet Flutter :
flutter pub get
```

### 2. Initialiser le client

```dart
import 'package:zenbase_sdk/zenbase_sdk.dart';

final zb = Zenbase(
  const ZenbaseConfig(
    endpoint: 'https://api.votre-domaine.com',
    apiKey: 'zb_pub_xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx',
  ),
);
```

> **Sécurité Flutter :** dans une application mobile, web ou desktop compilée, utilisez **exclusivement** votre clé publique (`zb_pub_...`). Ne jamais embarquer la clé secrète (`zb_sec_...`) dans un binaire client.

### 3. Premier appel en 30 secondes

```dart
// 1. Insérer un document JSON dans une collection NoSQL
final created = await zb.collection('todos').create({
  'title': 'Connecter mon app Flutter à Zenbase',
  'completed': false,
  'priority': 'high',
});

if (created.isSuccess) {
  print('Créé : ${created.data!.id}');
}

// 2. Filtrer les documents avec SQLite JSON1
final result = await zb
    .collection('todos')
    .whereEquals('completed', false)
    .whereEquals('priority', 'high')
    .orderBy('created_at', direction: ZenbaseSortDirection.desc)
    .limit(10)
    .get();

for (final doc in result.data ?? []) {
  print('${doc.id}: ${doc['title']}');
}
```

---

## Architecture du SDK

Le client `Zenbase` regroupe les 6 piliers de votre backend au sein d'une interface idiomatique Pure Dart :

| Module | Accès SDK | Rôle principal |
| :--- | :--- | :--- |
| **Database NoSQL & BLOB** | `zb.collection(name)` / `zb.database` / `ZenbaseBlob` | Collections JSON1, filtres avancés (`where`, `whereEquals`, `whereIn`, `whereContains`), pagination serveur (`paginate`, `count`, `first`, `exists`, `upsert`, `replace`), schémas de validation optionnels et encodage binaire `ZenbaseBlob`. |
| **Authentication** | `zb.auth` | Inscription/connexion Email & Mot de passe, OTP à 6 chiffres, récupération de mot de passe oublié (`forgotPassword`, `verifyPasswordReset`, `resetPassword`), changement de mot de passe, `Stream<ZenbaseAuthStateChange>` natif (`onAuthStateChange`) et persistance de session injectable (`ZenbaseTokenStorage`). |
| **Cloud Storage** | `zb.storage` | Téléversement `Uint8List` / texte (`uploadBytes`, `uploadText`), URLs publiques & téléchargement (`getPublicUrl`, `getDownloadUrl`), téléchargement binaire (`download`), suppression par lot (`deleteMany`) et suivi du quota (`getUsage`). |
| **Serverless Functions** | `zb.functions` | Découverte (`list` avec `runtime` `'js'`/`'php'`) et invocation typée (`invoke<T>`) de vos Web Functions JavaScript (Node.js) et PHP serverless avec en-têtes personnalisés et métriques `duration_ms`. |
| **Realtime (WebSocket & SSE)** | `zb.realtime` / `zb.collection(name).subscribe(...)` | Flux temps réel `Stream<ZenbaseRealtimeDbEvent>` sur vos collections (WebSocket multiplexé ou SSE), salons **Presence** (`track`, `untrack`, `presenceStream`) et **Broadcast** (`send`, `broadcastStream`, `broadcast`) avec reconnexion automatique. |
| **Notifications Push** | `zb.push` | Service push 100 % souverain façon `FirebaseMessaging` : token appareil `zb_push_...` (`getToken`), topics (`subscribeToTopic`, `unsubscribeFromTopic`), flux live & Store & Forward hors-ligne (`startListening`, `onMessage`, `getPendingMessages`, `ack`), endpoint UnifiedPush et envoi serveur via `pushKey`. |

---

## Temps Réel & Notifications Push

### Realtime (`zb.realtime`)

```dart
// 1. Écouter les mutations d'une collection en temps réel
final sub = await zb
    .collection('todos')
    .whereEquals('completed', false)
    .subscribe();

sub.stream.listen((event) {
  print('${event.event}: ${event.record}');
});

// 2. Presence & Broadcast
final lobby = zb.realtime.channel('presence:lobby');
lobby.presenceStream.listen((e) => print('${e.type}: ${e.members}'));
await lobby.subscribe(state: {'status': 'online'});
```

### Notifications Push (`zb.push`)

```dart
// Côté client Flutter/Dart : enregistrer l'appareil, s'abonner et écouter
final device = await zb.push.getToken(
  platform: 'android',
  deviceName: 'Flutter Device',
);

await zb.push.subscribeToTopic('orders');
await zb.push.startListening(autoAck: true, replayPending: true);

zb.push.onMessage.listen((message) {
  print('[#${message.seq}] ${message.notification.title}: ${message.notification.body}');
});

// Côté serveur Dart : envoyer via la clé Push dédiée (`zb_push_key_...`)
final serverClient = Zenbase(
  const ZenbaseConfig(
    endpoint: 'https://api.votre-domaine.com',
    pushKey: 'zb_push_key_xxxxxxxxxxxxxxxxxxxx',
  ),
);

await serverClient.push.send(
  to: {'topic': 'orders'},
  notification: const ZenbasePushNotification(
    title: 'Nouvelle commande',
    body: 'Commande #42 confirmée.',
    clickAction: '/orders/42',
  ),
  data: {'order_id': '42'},
  priority: 'high',
);
```

---

## Explorer la Documentation du SDK

1. **[Démarrage & Initialisation](./docs/getting-started.md)** : installation, configuration Flutter vs Dart serveur, gestion `ZenbaseResponse<T>` et persistance de session.
2. **[Base de données NoSQL](./docs/database.md)** : CRUD JSON1, filtres, pagination, schémas et champs binaires `ZenbaseBlob`.
3. **[Authentification](./docs/auth.md)** : Email/Mot de passe, OTP, `StreamBuilder` et `ZenbaseTokenStorage` (`flutter_secure_storage` / `shared_preferences`).
4. **[Stockage de fichiers](./docs/storage.md)** : uploads `Uint8List` multiplateformes (Mobile + Web), téléchargement, URLs et quotas.
5. **[Web Functions PHP](./docs/functions.md)** : découverte et invocation typée des fonctions serverless PHP.
6. **[Notifications Push](./docs/push.md)** : enregistrement d'appareil (`getToken`), topics, écoute live & Store & Forward (`startListening`, `onMessage`), UnifiedPush et envoi serveur via `pushKey`.
7. **[Référence API](./docs/reference.md)** : catalogue complet des classes, méthodes, enums et modèles exportés par `zenbase_sdk`.
