# Démarrage & Initialisation — `zenbase_sdk` (Dart & Flutter)

## Installation

Ajoutez `zenbase_sdk` dans votre fichier `pubspec.yaml` :

```yaml
dependencies:
  zenbase_sdk: ^0.1.0
```

## Configuration (`ZenbaseConfig`)

```dart
import 'package:zenbase_sdk/zenbase_sdk.dart';

final zb = Zenbase(
  ZenbaseConfig(
    endpoint: const String.fromEnvironment(
      'ZENBASE_ENDPOINT',
      defaultValue: 'http://localhost:8000',
    ),
    apiKey: const String.fromEnvironment('ZENBASE_API_KEY'),
    timeout: const Duration(seconds: 15),
    headers: const {
      'X-Client-Platform': 'flutter',
    },
  ),
);
```

- `endpoint` : le suffixe `/api/v1` est ajouté automatiquement s'il est absent.
- `apiKey` : utilisez **`zb_pub_...`** dans Flutter (iOS, Android, Web, Desktop) et **`zb_sec_...`** uniquement dans un backend Dart serveur sécurisé.
- `tokenStorage` : adaptateur optionnel implémentant `ZenbaseTokenStorage` pour persister automatiquement le jeton utilisateur entre les redémarrages de l'application.

## Gestion uniforme des réponses (`ZenbaseResponse<T>`)

Toutes les opérations du SDK retournent un `ZenbaseResponse<T>` (ou un objet spécialisé `ZenbaseAuthSession` / `ZenbaseUploadResult`) sans lever d'exception réseau non gérée :

```dart
final response = await zb.collection('products').find('prod-1');

if (response.hasError) {
  print('Erreur (HTTP ${response.statusCode}) : ${response.error}');
} else {
  print('Produit : ${response.data?['name']}');
}

// Ou avec exception explicite via requireData() :
try {
  final doc = response.requireData();
  print(doc['name']);
} on ZenbaseException catch (e) {
  print(e);
}
```

## Libération des ressources

Pensez à appeler `await zb.dispose()` lors de l'arrêt de votre application ou de vos tests afin de fermer le client HTTP interne et le flux `onAuthStateChange`.
