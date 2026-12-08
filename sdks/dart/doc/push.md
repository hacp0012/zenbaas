# Notifications Push (`zb.push`)

Le module `zb.push` du SDK `zenbase_sdk` (Dart & Flutter) offre un service de notifications push **100 % souverain et autonome**, sans dépendance à un service tiers propriétaire.

## 1. Enregistrer l'appareil (`getToken`)

```dart
import 'package:zenbase_sdk/zenbase_sdk.dart';

final zb = Zenbase(
  ZenbaseConfig(
    endpoint: 'https://votre-zenbase.com',
    apiKey: 'zb_pub_...',
  ),
);

final response = await zb.push.getToken(
  platform: 'android', // 'android' | 'desktop' | 'ws' | 'sse' | 'unifiedpush'
  deviceName: 'Flutter Device',
);

final device = response.data;
print('Token Push: ${device?.token}');
print('Endpoint UnifiedPush: ${device?.unifiedPushEndpoint}');
```

## 2. Abonnement aux topics

```dart
await zb.push.subscribeToTopic('orders');
await zb.push.unsubscribeFromTopic('orders');
```

## 3. Écoute temps réel & Store & Forward

```dart
await zb.push.startListening(
  autoAck: true,
  replayPending: true,
);

zb.push.onMessage.listen((ZenbasePushMessage message) {
  print('[#${message.seq}] ${message.notification.title}: ${message.notification.body}');
  print('Payload: ${message.data}');
});
```

Pour restaurer un token persisté localement au redémarrage de l'application :

```dart
zb.push.setCurrentToken(savedToken);
await zb.push.startListening();
```

## 4. Envoi depuis un serveur Dart (`pushKey`)

```dart
final serverClient = Zenbase(
  ZenbaseConfig(
    endpoint: 'https://votre-zenbase.com',
    pushKey: 'zb_push_key_...',
  ),
);

final report = await serverClient.push.send(
  to: {'topic': 'orders'},
  notification: const ZenbasePushNotification(
    title: 'Nouvelle commande',
    body: 'Commande #42 payée.',
    clickAction: '/orders/42',
  ),
  data: {'order_id': '42'},
  priority: 'high',
);

print('Livrés: ${report.data?.deliveredLive}, En file: ${report.data?.queued}');
```
