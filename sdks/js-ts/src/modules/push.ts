import type { HttpClient } from '../core/http-client.js';
import type { RealtimeModule } from './realtime.js';
import type {
    ZenbasePushConfigResponse,
    ZenbasePushDevice,
    ZenbasePushGetTokenOptions,
    ZenbasePushMessage,
    ZenbasePushSendOptions,
    ZenbasePushSendReport,
    ZenbaseResponse,
} from '../types/index.js';

function urlBase64ToUint8Array(base64String: string): Uint8Array {
    const padding = '='.repeat((4 - (base64String.length % 4)) % 4);
    const base64 = (base64String + padding).replace(/-/g, '+').replace(/_/g, '/');
    const rawData =
        typeof atob === 'function'
            ? atob(base64)
            : Buffer.from(base64, 'base64').toString('binary');
    const outputArray = new Uint8Array(rawData.length);
    for (let i = 0; i < rawData.length; i++) {
        outputArray[i] = rawData.charCodeAt(i);
    }
    return outputArray;
}

export class PushModule {
    private currentToken: string | null = null;
    private lastSeqSeen = 0;

    constructor(
        private readonly http: HttpClient,
        private readonly realtime: RealtimeModule,
    ) {}

    /**
     * Retourne le token d'appareil souverain courant (`zb_push_...`) s'il a déjà été enregistré dans cette session.
     */
    public getCurrentToken(): string | null {
        return this.currentToken;
    }

    /**
     * Définit manuellement un token d'appareil persisté (`zb_push_...`) restauré depuis localStorage/storage.
     */
    public setCurrentToken(token: string | null): void {
        this.currentToken = token;
        this.realtime.setPushToken(token);
    }

    /**
     * Récupère la configuration Push publique de l'application (clé publique VAPID et transports actifs).
     */
    public async getConfig(): Promise<ZenbaseResponse<ZenbasePushConfigResponse>> {
        return this.http.request<ZenbasePushConfigResponse>('GET', '/push/config');
    }

    /**
     * Enregistre l'appareil auprès de Zenbase Push (façon `getToken()` de FCM) et retourne son token souverain `zb_push_...`.
     * En mode `'auto'` dans un navigateur supportant Web Push, enregistre automatiquement le Service Worker avec la clé VAPID.
     */
    public async getToken(
        options: ZenbasePushGetTokenOptions = {},
    ): Promise<ZenbaseResponse<ZenbasePushDevice>> {
        const requestedTransport = options.transport ?? 'auto';
        let platform: string = requestedTransport === 'auto' ? 'ws' : requestedTransport;
        let subscription: { endpoint: string; keys: { p256dh: string; auth: string } } | undefined;

        const canUseBrowserWebPush =
            typeof window !== 'undefined' &&
            typeof navigator !== 'undefined' &&
            'serviceWorker' in navigator &&
            'PushManager' in window &&
            typeof Notification !== 'undefined';

        if (requestedTransport === 'web' || (requestedTransport === 'auto' && canUseBrowserWebPush)) {
            const cfgRes = await this.getConfig();
            const vapidKey = cfgRes.data?.vapid_public_key ?? null;

            if (canUseBrowserWebPush && vapidKey) {
                const permission =
                    Notification.permission === 'granted'
                        ? 'granted'
                        : await Notification.requestPermission();

                if (permission === 'granted') {
                    const swPath = options.serviceWorkerPath ?? '/zenbase-sw.js';
                    const registration = await navigator.serviceWorker.register(swPath);
                    await navigator.serviceWorker.ready;

                    let pushSub = await registration.pushManager.getSubscription();
                    if (!pushSub) {
                        const keyBytes = urlBase64ToUint8Array(vapidKey);
                        pushSub = await registration.pushManager.subscribe({
                            userVisibleOnly: true,
                            applicationServerKey: keyBytes.buffer as ArrayBuffer,
                        });
                    }

                    const jsonSub = pushSub.toJSON();
                    if (jsonSub.endpoint && jsonSub.keys?.p256dh && jsonSub.keys?.auth) {
                        platform = 'web';
                        subscription = {
                            endpoint: jsonSub.endpoint,
                            keys: {
                                p256dh: jsonSub.keys.p256dh,
                                auth: jsonSub.keys.auth,
                            },
                        };
                    }
                } else if (requestedTransport === 'web') {
                    return {
                        data: null,
                        error: 'Permission de notification refusée par l\'utilisateur.',
                    };
                }
            } else if (requestedTransport === 'web') {
                return {
                    data: null,
                    error: 'Web Push VAPID indisponible dans cet environnement ou non configuré sur l\'application.',
                };
            }
        }

        const response = await this.http.request<ZenbasePushDevice>('POST', '/push/register', {
            body: {
                platform,
                device_name: options.deviceName ?? null,
                existing_token: options.existingToken ?? this.currentToken ?? null,
                subscription: subscription ?? null,
                metadata: options.metadata ?? null,
            },
        });

        if (response.data?.token) {
            this.currentToken = response.data.token;
            this.lastSeqSeen = response.data.last_seq_acked ?? 0;
            this.realtime.setPushToken(response.data.token);
        }

        return response;
    }

    /**
     * Abonne l'appareil courant (ou `deviceToken`) à un ou plusieurs topics (façon FCM).
     */
    public async subscribeToTopic(
        topicOrTopics: string | string[],
        deviceToken?: string,
    ): Promise<ZenbaseResponse<{ topics: string[] }>> {
        const token = deviceToken ?? this.currentToken;
        if (!token) {
            return { data: null, error: 'Aucun token Push actif. Appelez `zb.push.getToken()` au préalable.' };
        }

        const topics = Array.isArray(topicOrTopics) ? topicOrTopics : [topicOrTopics];

        return this.http.request<{ topics: string[] }>('POST', '/push/topics/subscribe', {
            body: { token, topics },
        });
    }

    /**
     * Désabonne l'appareil courant (ou `deviceToken`) d'un ou plusieurs topics.
     */
    public async unsubscribeFromTopic(
        topicOrTopics: string | string[],
        deviceToken?: string,
    ): Promise<ZenbaseResponse<{ topics: string[] }>> {
        const token = deviceToken ?? this.currentToken;
        if (!token) {
            return { data: null, error: 'Aucun token Push actif.' };
        }

        const topics = Array.isArray(topicOrTopics) ? topicOrTopics : [topicOrTopics];

        return this.http.request<{ topics: string[] }>('POST', '/push/topics/unsubscribe', {
            body: { token, topics },
        });
    }

    /**
     * Récupère les messages Store & Forward en attente (reçus pendant que l'appareil était hors-ligne).
     */
    public async getPendingMessages(
        options: { token?: string; sinceSeq?: number; limit?: number } = {},
    ): Promise<ZenbaseResponse<ZenbasePushMessage[]>> {
        const token = options.token ?? this.currentToken;
        if (!token) {
            return { data: null, error: 'Aucun token Push actif.' };
        }

        return this.http.request<ZenbasePushMessage[]>('GET', '/push/pending', {
            query: {
                token,
                since_seq: options.sinceSeq ?? this.lastSeqSeen,
                limit: options.limit ?? 50,
            },
        });
    }

    /**
     * Acquitte la réception d'un ou plusieurs messages Push (fait avancer `last_seq_acked`).
     */
    public async ack(
        input: { messageIds?: string[]; upToSeq?: number; token?: string },
    ): Promise<ZenbaseResponse<{ acked: number }>> {
        const token = input.token ?? this.currentToken;
        if (!token) {
            return { data: null, error: 'Aucun token Push actif.' };
        }

        return this.http.request<{ acked: number }>('POST', '/push/ack', {
            body: {
                token,
                message_ids: input.messageIds,
                up_to_seq: input.upToSeq,
            },
        });
    }

    /**
     * Écoute les notifications entrantes en temps réel sur `push:<token>`, rejoue les messages manqués hors-ligne
     * via Store & Forward, et acquitte automatiquement la réception (façon `onMessage()` de FCM).
     */
    public async onMessage(
        callback: (message: ZenbasePushMessage) => void,
        options: { token?: string; autoAck?: boolean; replayPending?: boolean } = {},
    ): Promise<() => void> {
        const token = options.token ?? this.currentToken;
        if (!token) {
            throw new Error('[Zenbase Push] Aucun token Push actif. Appelez `zb.push.getToken()` avant `onMessage()`.');
        }

        const autoAck = options.autoAck ?? true;
        const replayPending = options.replayPending ?? true;
        const seenIds = new Set<string>();

        const deliver = (msg: ZenbasePushMessage) => {
            if (seenIds.has(msg.id)) {
                return;
            }
            seenIds.add(msg.id);
            if (msg.seq > this.lastSeqSeen) {
                this.lastSeqSeen = msg.seq;
            }
            callback(msg);
            if (autoAck) {
                void this.ack({ token, messageIds: [msg.id] });
            }
        };

        this.realtime.setPushToken(token);
        const channel = this.realtime.channel(`push:${token}`);
        channel.onPush((raw) => {
            deliver({
                id: String(raw.id ?? ''),
                seq: Number(raw.seq ?? 0),
                notification: (raw.notification as ZenbasePushMessage['notification']) ?? {},
                data: (raw.data as Record<string, unknown>) ?? {},
                priority: typeof raw.priority === 'string' ? raw.priority : 'normal',
                timestamp: typeof raw.timestamp === 'string' ? raw.timestamp : undefined,
            });
        });

        await channel.subscribe();

        // Listen for Service Worker postMessage events when running in browser
        let swListener: ((event: MessageEvent) => void) | null = null;
        if (typeof navigator !== 'undefined' && 'serviceWorker' in navigator) {
            swListener = (event: MessageEvent) => {
                const msgData = event.data as { type?: string; payload?: ZenbasePushMessage } | null;
                if (msgData?.type === 'ZENBASE_PUSH_RECEIVED' && msgData.payload?.id) {
                    deliver(msgData.payload);
                }
            };
            navigator.serviceWorker.addEventListener('message', swListener);
        }

        // Replay any messages queued while offline
        if (replayPending) {
            const pending = await this.getPendingMessages({ token, sinceSeq: this.lastSeqSeen });
            if (pending.data && pending.data.length > 0) {
                for (const msg of pending.data) {
                    deliver(msg);
                }
            }
        }

        return () => {
            channel.unsubscribe();
            if (swListener && typeof navigator !== 'undefined' && 'serviceWorker' in navigator) {
                navigator.serviceWorker.removeEventListener('message', swListener);
            }
        };
    }

    /**
     * Envoie une notification Push souveraine (requiert `pushKey: 'zb_push_key_...'` ou clé autorisée sur l'app).
     */
    public async send(
        options: ZenbasePushSendOptions,
    ): Promise<ZenbaseResponse<ZenbasePushSendReport>> {
        return this.http.request<ZenbasePushSendReport>('POST', '/push/send', {
            body: options,
        });
    }

    /**
     * Supprime l'appareil enregistré côté serveur et réinitialise le token courant.
     */
    public async unregister(deviceToken?: string): Promise<ZenbaseResponse<{ deleted: boolean; token: string }>> {
        const token = deviceToken ?? this.currentToken;
        if (!token) {
            return { data: null, error: 'Aucun token Push actif.' };
        }

        const res = await this.http.request<{ deleted: boolean; token: string }>(
            'DELETE',
            `/push/devices/${encodeURIComponent(token)}`,
        );

        if (token === this.currentToken) {
            this.currentToken = null;
            this.realtime.setPushToken(null);
        }

        return res;
    }
}
