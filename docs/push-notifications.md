# Notifications Push (Zenbase Push)

**Zenbase Push** est un service de notifications push **100 % souverain et autonome** (zéro compte Google Firebase / FCM requis), conçu avec la même ergonomie développeur que FCM pour être intégré en quelques lignes dans vos applications Web, PWA, Flutter, Desktop ou packages tiers.

---

## 1. Architecture & Transports Souverains

Chaque application isolée dispose de ses propres tables tenant SQLite (`push_devices`, `push_topics`, `push_messages`), de sa propre **clé serveur Push dédiée** (`zb_push_key_...`) et de sa propre paire de clés **VAPID ECDSA P-256** (générée automatiquement et chiffrée au repos).

| Transport | Plateformes | Livraison hors-ligne / app fermée |
| :--- | :--- | :--- |
| **Web Push (VAPID RFC 8030/8291)** | Chrome, Firefox, Edge, Safari, PWA (y compris iOS 16.4+) | Oui — réveille le Service Worker `zenbase-sw.js` même navigateur fermé |
| **WebSocket / SSE + Store & Forward** | Flutter, Android (service persistant), Desktop, IoT, Web actif | Oui — file persistante par séquence `seq` avec TTL et rejeu automatique à la reconnexion (`pending` + `ack`) |
| **Passerelle UnifiedPush (spec v1)** | Apps & packages compatibles **UnifiedPush** | Oui — endpoint standard `/api/v1/push/up/{app}/{token}` relayé vers le canal de l'appareil |

---

## 2. Modèle de Sécurité & Clé Push Dédiée

Zenbase sépare strictement les privilèges d'envoi des privilèges base de données :

- **Enregistrement & abonnement côté appareil** : utilise la clé publique classique `X-Zenbase-Api-Key: zb_pub_...` (et optionnellement `X-Zenbase-User-Token: zb_token_...` pour lier l'appareil à un utilisateur tenant).
- **Envoi de notifications (`POST /api/v1/push/send`)** : utilise la **clé serveur Push dédiée** `X-Zenbase-Push-Key: zb_push_key_...` (ou `Authorization: Bearer zb_push_key_...`).
  - Cette clé n'autorise **que** l'envoi de notifications push : elle est rejetée (`401`) sur `/api/v1/collections/*`, `/api/v1/auth/*`, `/api/v1/storage/*` et `/mcp`.
  - Elle peut être régénérée à tout moment depuis **Dashboard → Realtime & Push → Push Notifications** sans impacter vos autres clés API.
- **Isolation des canaux live** : chaque appareil reçoit un token souverain `zb_push_...` et ne peut s'abonner qu'à son **propre** canal `push:<token>` sur le serveur Node.js.

---

## 3. Référence API REST (`/api/v1/push/*`)

### Endpoints Appareil (`X-Zenbase-Api-Key: zb_pub_...`)

| Méthode | Endpoint | Description |
| :--- | :--- | :--- |
| `GET` | `/api/v1/push/config` | Retourne l'état d'activation, la clé publique **VAPID** et les transports autorisés |
| `POST` | `/api/v1/push/register` | Enregistre ou rafraîchit un appareil (`platform`, `device_name`, `subscription`, `existing_token`) et retourne `zb_push_...` |
| `DELETE` | `/api/v1/push/devices/{token}` | Supprime un appareil et ses abonnements aux topics |
| `POST` | `/api/v1/push/topics/subscribe` | Abonne un appareil à un ou plusieurs topics (`{ token, topic }` ou `{ token, topics }`) |
| `POST` | `/api/v1/push/topics/unsubscribe` | Désabonne un appareil d'un ou plusieurs topics |
| `GET` | `/api/v1/push/pending` | Récupère les notifications Store & Forward non acquittées (`?token=...&since_seq=0&limit=50`) |
| `POST` | `/api/v1/push/ack` | Acquitte des messages (`{ token, message_ids }` ou `{ token, up_to_seq }`) et avance `last_seq_acked` |

### Endpoint d'Envoi (`X-Zenbase-Push-Key: zb_push_key_...`)

```bash
curl -X POST "https://votre-zenbase.com/api/v1/push/send" \
  -H "Content-Type: application/json" \
  -H "X-Zenbase-Push-Key: zb_push_key_VOTRE_CLE_DEDIEE" \
  -d '{
    "to": { "topic": "orders" },
    "notification": {
      "title": "Nouvelle commande #42",
      "body": "Paiement de 49,00 EUR confirmé",
      "icon": "https://votre-app.com/icon.png",
      "click_action": "/orders/42"
    },
    "data": { "order_id": "42" },
    "priority": "high",
    "ttl": 86400
  }'
```

**Cibles supportées dans `to` :**
- `{ "token": "zb_push_..." }` — un appareil unique
- `{ "tokens": ["zb_push_1", "zb_push_2"] }` — multicast (jusqu'à 500 appareils)
- `{ "topic": "orders" }` — tous les appareils abonnés au topic
- `{ "user_id": "uuid-tenant-user" }` — tous les appareils liés à un utilisateur authentifié
- `{ "all": true }` — tous les appareils enregistrés de l'application

### Passerelle UnifiedPush

```bash
# Découverte standard UnifiedPush v1
curl "https://votre-zenbase.com/api/v1/push/up/{APP_UUID}/{ZB_PUSH_TOKEN}"
# => {"unifiedpush":{"version":1}}

# Envoi d'une notification UnifiedPush
curl -X POST "https://votre-zenbase.com/api/v1/push/up/{APP_UUID}/{ZB_PUSH_TOKEN}" \
  -H "Content-Type: application/json" \
  -d '{"title":"Alerte","message":"Notification livrée via UnifiedPush"}'
```

---

## 4. Intégration SDK JS / TypeScript (Web, PWA & Node.js)

1. Téléchargez `zenbase-sw.js` depuis **Dashboard → Realtime & Push → Push Notifications** et placez-le à la racine publique (`/public/zenbase-sw.js`).
2. Initialisez le client côté frontend :

```typescript
import { Zenbase } from '@hacp0012/zenbase-sdk';

const zb = new Zenbase({
    endpoint: 'https://votre-zenbase.com',
    apiKey: 'zb_pub_VOTRE_CLE_PUBLIQUE',
});

// Enregistre l'appareil (Web Push VAPID automatique si navigateur, sinon WS Store & Forward)
const { data: device } = await zb.push.getToken({
    serviceWorkerPath: '/zenbase-sw.js',
    deviceName: 'Chrome Web',
});

// Abonnement à un topic
await zb.push.subscribeToTopic('orders');

// Réception live + rejeu automatique des messages manqués hors-ligne + ack auto
const unsubscribe = await zb.push.onMessage((msg) => {
    console.log(msg.notification.title, msg.notification.body, msg.data);
});
```

### Envoi depuis un backend ou package tiers (avec `pushKey` seul)

```typescript
import { Zenbase } from '@hacp0012/zenbase-sdk';

const notifier = new Zenbase({
    endpoint: 'https://votre-zenbase.com',
    pushKey: process.env.ZENBASE_PUSH_KEY,
});

await notifier.push.send({
    to: { topic: 'orders' },
    notification: {
        title: 'Commande expédiée',
        body: 'Votre colis est en route.',
        click_action: '/orders/42',
    },
    data: { order_id: '42' },
    priority: 'high',
});
```

---

## 5. Intégration SDK Dart / Flutter

```dart
import 'package:zenbase_sdk/zenbase_sdk.dart';

final zb = Zenbase(
  ZenbaseConfig(
    endpoint: 'https://votre-zenbase.com',
    apiKey: 'zb_pub_VOTRE_CLE_PUBLIQUE',
  ),
);

Future<void> initPush() async {
  // 1. Enregistrer l'appareil et obtenir le token souverain zb_push_...
  final reg = await zb.push.getToken(
    platform: 'android',
    deviceName: 'Pixel 9',
  );
  print('Push Token: ${reg.data?.token}');

  // 2. S'abonner à un topic
  await zb.push.subscribeToTopic('orders');

  // 3. Démarrer l'écoute temps réel + rejeu Store & Forward
  await zb.push.startListening();
  zb.push.onMessage.listen((ZenbasePushMessage msg) {
    print('${msg.notification.title}: ${msg.notification.body}');
  });
}
```

---

## 6. Envoi depuis une Web Function PHP

Les Web Functions disposent directement de `$context->push` (sans avoir à manipuler de clé API) :

```php
<?php

return function (array $event, object $context) {
    // Envoi à un topic
    $report = $context->push->sendToTopic(
        'orders',
        'Nouvelle commande',
        'Commande #' . ($event['order_id'] ?? '1'),
        ['order_id' => $event['order_id'] ?? '1'],
    );

    // Envoi à tous les appareils d'un utilisateur authentifié
    if ($context->auth->check()) {
        $context->push->sendToUser(
            (string) $context->auth->id(),
            'Confirmation',
            'Votre commande est enregistrée.',
        );
    }

    return $report;
};
```
