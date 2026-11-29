# Web Functions PHP — `zenbase_sdk`

Le module `zb.functions` permet de découvrir et d'invoquer vos **Web Functions PHP serverless** exécutées dans le sandbox isolé de votre application Zenbase.

## Lister les fonctions actives

```dart
final list = await zb.functions.list();

for (final fn in list.data ?? []) {
  print('${fn.name} — ${fn.description ?? 'Sans description'}');
}
```

## Invoquer une fonction avec typage fort

```dart
final response = await zb.functions.invoke<Map<String, dynamic>>(
  'send-welcome-email',
  payload: {
    'name': 'Alex',
    'plan': 'pro',
  },
  headers: {
    'X-Trace-Id': 'flutter-checkout-001',
  },
  parser: (raw) => Map<String, dynamic>.from(raw as Map),
);

if (response.isSuccess) {
  print('Résultat : ${response.data}');
  print('Durée serveur : ${response.meta?['duration_ms']} ms');
} else {
  print('Erreur fonction : ${response.error}');
}
```

Si un utilisateur est authentifié via `zb.auth`, son jeton Bearer (`X-Zenbase-User-Token` / `Authorization`) est automatiquement transmis à la Web Function dans `$event['user']`.
