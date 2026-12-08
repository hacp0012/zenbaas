# Notifications Push (`zb.push`)

Le module `zb.push` du SDK `@hacp0012/zenbase-sdk` offre une API de notifications push **100 % souveraine et autonome** (Web Push VAPID navigateur/PWA + WebSocket/SSE Store & Forward).

## 1. Enregistrer un appareil (`getToken`)

```typescript
import { Zenbase } from '@hacp0012/zenbase-sdk';

const zb = new Zenbase({
    endpoint: 'https://votre-zenbase.com',
    apiKey: 'zb_pub_...',
});

const { data: device, error } = await zb.push.getToken({
    transport: 'auto', // 'auto' | 'web' | 'ws' | 'sse' | 'desktop' | 'unifiedpush'
    serviceWorkerPath: '/zenbase-sw.js',
    deviceName: 'Navigateur Principal',
});

console.log('Token souverain:', device?.token);
```

## 2. Gérer les topics

```typescript
await zb.push.subscribeToTopic('orders');
await zb.push.subscribeToTopic(['promotions', 'alerts']);
await zb.push.unsubscribeFromTopic('promotions');
```

## 3. Écouter les notifications (`onMessage`)

`onMessage` se connecte au canal privé `push:<token>`, rejoue automatiquement les notifications manquées hors-ligne (`GET /api/v1/push/pending`) et envoie l'acquittement (`POST /api/v1/push/ack`) :

```typescript
const stop = await zb.push.onMessage((msg) => {
    console.log(`[#${msg.seq}] ${msg.notification.title}`, msg.data);
});

// Pour arrêter l'écoute :
stop();
```

## 4. Envoyer des notifications côté serveur (`pushKey`)

Un backend ou un package externe n'a besoin que de la clé dédiée `zb_push_key_...` :

```typescript
const pushClient = new Zenbase({
    endpoint: 'https://votre-zenbase.com',
    pushKey: 'zb_push_key_...',
});

const { data: report } = await pushClient.push.send({
    to: { topic: 'orders' },
    notification: {
        title: 'Commande confirmée',
        body: 'Livraison prévue demain.',
        click_action: '/orders/123',
    },
    data: { orderId: '123' },
    priority: 'high',
    ttl: 86400,
});
```
