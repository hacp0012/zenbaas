import type { HttpClient } from '../core/http-client.js';
import type {
    QueryFilter,
    ZenbaseRealtimeBroadcastEvent,
    ZenbaseRealtimeDbEvent,
    ZenbaseRealtimeDbEventName,
    ZenbaseRealtimePresenceEvent,
    ZenbaseRealtimePresenceMember,
    ZenbaseRealtimeStatus,
    ZenbaseRealtimeSubscribeOptions,
    ZenbaseRealtimeTokenResponse,
    ZenbaseResponse,
} from '../types/index.js';

type DbListener<T = Record<string, unknown>> = (event: ZenbaseRealtimeDbEvent<T>) => void;
type BroadcastListener<T = Record<string, unknown>> = (event: ZenbaseRealtimeBroadcastEvent<T>) => void;
type PresenceListener<S = Record<string, unknown>> = (event: ZenbaseRealtimePresenceEvent<S>) => void;
type PushListener = (payload: Record<string, unknown>) => void;

interface ActiveChannelSubscription {
    channel: string;
    recordId?: string | null;
    filters?: QueryFilter[];
    state?: Record<string, unknown>;
}

export class RealtimeChannel {
    private readonly dbListeners = new Map<string, Set<DbListener>>();
    private readonly broadcastListeners = new Map<string, Set<BroadcastListener>>();
    private readonly presenceListeners = new Map<string, Set<PresenceListener>>();
    private readonly pushListeners = new Set<PushListener>();
    private subscribeOptions: {
        recordId?: string | null;
        filters?: QueryFilter[];
        state?: Record<string, unknown>;
    } = {};
    private subscribed = false;

    constructor(
        private readonly module: RealtimeModule,
        public readonly name: string,
    ) {}

    public onDb<T = Record<string, unknown>>(
        event: '*' | ZenbaseRealtimeDbEventName,
        callback: DbListener<T>,
    ): this {
        let set = this.dbListeners.get(event);
        if (!set) {
            set = new Set();
            this.dbListeners.set(event, set);
        }
        set.add(callback as DbListener);
        return this;
    }

    public onBroadcast<T = Record<string, unknown>>(
        event: string,
        callback: BroadcastListener<T>,
    ): this {
        let set = this.broadcastListeners.get(event);
        if (!set) {
            set = new Set();
            this.broadcastListeners.set(event, set);
        }
        set.add(callback as BroadcastListener);
        return this;
    }

    public onPush(callback: PushListener): this {
        this.pushListeners.add(callback);
        return this;
    }

    public onPresence<S = Record<string, unknown>>(
        event: 'sync' | 'join' | 'update' | 'leave' | '*',
        callback: (
            payload:
                | Array<ZenbaseRealtimePresenceMember<S>>
                | ZenbaseRealtimePresenceMember<S>
                | ZenbaseRealtimePresenceEvent<S>,
        ) => void,
    ): this {
        let set = this.presenceListeners.get(event);
        if (!set) {
            set = new Set();
            this.presenceListeners.set(event, set);
        }
        set.add((rawEvent) => {
            if (event === 'sync') {
                callback((rawEvent.members ?? []) as Array<ZenbaseRealtimePresenceMember<S>>);
            } else if (event === '*') {
                callback(rawEvent as ZenbaseRealtimePresenceEvent<S>);
            } else if (rawEvent.member) {
                callback(rawEvent.member as ZenbaseRealtimePresenceMember<S>);
            }
        });
        return this;
    }

    public async subscribe(
        options: {
            recordId?: string | null;
            filters?: QueryFilter[];
            state?: Record<string, unknown>;
        } = {},
    ): Promise<this> {
        this.subscribeOptions = options;
        this.subscribed = true;
        await this.module._registerChannel(this, {
            channel: this.name,
            recordId: options.recordId,
            filters: options.filters,
            state: options.state,
        });
        return this;
    }

    public unsubscribe(): void {
        if (!this.subscribed) {
            return;
        }
        this.subscribed = false;
        this.module._unregisterChannel(this.name);
    }

    public track(state: Record<string, unknown>): void {
        this.subscribeOptions = { ...this.subscribeOptions, state };
        this.module._sendRaw({
            type: 'presence.track',
            channel: this.name,
            state,
        });
    }

    public untrack(): void {
        this.module._sendRaw({
            type: 'presence.untrack',
            channel: this.name,
        });
    }

    public send(
        event: string,
        payload: Record<string, unknown> = {},
        options: { self?: boolean } = {},
    ): void {
        this.module._sendRaw({
            type: 'broadcast',
            channel: this.name,
            event,
            payload,
            self: Boolean(options.self),
        });
    }

    /** @internal */
    public _dispatchDb(event: ZenbaseRealtimeDbEvent): void {
        const exact = this.dbListeners.get(event.event);
        const wildcard = this.dbListeners.get('*');

        if (exact) {
            for (const cb of exact) {
                cb(event);
            }
        }
        if (wildcard) {
            for (const cb of wildcard) {
                cb(event);
            }
        }
    }

    /** @internal */
    public _dispatchBroadcast(event: ZenbaseRealtimeBroadcastEvent): void {
        const exact = this.broadcastListeners.get(event.event);
        const wildcard = this.broadcastListeners.get('*');

        if (exact) {
            for (const cb of exact) {
                cb(event);
            }
        }
        if (wildcard) {
            for (const cb of wildcard) {
                cb(event);
            }
        }
    }

    /** @internal */
    public _dispatchPresence(event: ZenbaseRealtimePresenceEvent): void {
        const shortType = event.type.replace('presence.', '');
        const exact = this.presenceListeners.get(shortType);
        const wildcard = this.presenceListeners.get('*');

        if (exact) {
            for (const cb of exact) {
                cb(event);
            }
        }
        if (wildcard) {
            for (const cb of wildcard) {
                cb(event);
            }
        }
    }

    /** @internal */
    public _dispatchPush(event: Record<string, unknown>): void {
        for (const cb of this.pushListeners) {
            cb(event);
        }
    }

    /** @internal */
    public _getSubscription(): ActiveChannelSubscription {
        return {
            channel: this.name,
            recordId: this.subscribeOptions.recordId,
            filters: this.subscribeOptions.filters,
            state: this.subscribeOptions.state,
        };
    }
}

export class RealtimeModule {
    private ws: WebSocket | null = null;
    private status: ZenbaseRealtimeStatus = 'disconnected';
    private readonly statusListeners = new Set<(status: ZenbaseRealtimeStatus) => void>();
    private readonly channels = new Map<string, RealtimeChannel>();
    private readonly pendingMessages: string[] = [];
    private connectPromise: Promise<void> | null = null;
    private reconnectTimer: ReturnType<typeof setTimeout> | null = null;
    private reconnectAttempts = 0;
    private manualDisconnect = false;
    private activePushToken: string | null = null;

    constructor(
        private readonly http: HttpClient,
        private readonly webSocketImpl?: typeof WebSocket,
    ) {}

    public setPushToken(token: string | null): void {
        this.activePushToken = token;
    }

    public getStatus(): ZenbaseRealtimeStatus {
        return this.status;
    }

    public onStatusChange(callback: (status: ZenbaseRealtimeStatus) => void): () => void {
        this.statusListeners.add(callback);
        return () => {
            this.statusListeners.delete(callback);
        };
    }

    /**
     * Demande un ticket signé HMAC-SHA256 court terme auprès de Laravel (`/api/v1/realtime/token`).
     */
    public async requestToken(pushToken?: string | null): Promise<ZenbaseResponse<ZenbaseRealtimeTokenResponse>> {
        const effectivePushToken = pushToken ?? this.activePushToken;
        return this.http.request<ZenbaseRealtimeTokenResponse>('POST', '/realtime/token', {
            body: effectivePushToken ? { push_token: effectivePushToken } : undefined,
        });
    }

    /**
     * Ouvre (ou réutilise) la connexion WebSocket multiplexée vers le serveur Node.js Realtime.
     */
    public async connect(): Promise<void> {
        if (this.ws && this.ws.readyState === 1) {
            return;
        }

        if (this.connectPromise) {
            return this.connectPromise;
        }

        this.manualDisconnect = false;
        this.setStatus(this.reconnectAttempts > 0 ? 'reconnecting' : 'connecting');

        this.connectPromise = (async () => {
            const tokenRes = await this.requestToken();

            if (tokenRes.error || !tokenRes.data) {
                this.setStatus('error');
                throw new Error(tokenRes.error ?? '[Zenbase Realtime] Impossible d\'obtenir un ticket Realtime.');
            }

            const WsCtor = this.webSocketImpl ?? globalThis.WebSocket;
            if (!WsCtor) {
                this.setStatus('error');
                throw new Error(
                    '[Zenbase Realtime] Aucun constructeur WebSocket disponible. Passez `webSocket` dans ZenbaseConfig.',
                );
            }

            const { token, ws_url: wsUrl } = tokenRes.data;
            const targetUrl = `${wsUrl}?token=${encodeURIComponent(token)}`;

            await new Promise<void>((resolve, reject) => {
                const socket = new WsCtor(targetUrl);
                let settled = false;

                socket.onopen = () => {
                    this.ws = socket;
                    this.reconnectAttempts = 0;
                    this.setStatus('connected');

                    // Re-subscribe all active channels after connect/reconnect
                    for (const channel of this.channels.values()) {
                        const sub = channel._getSubscription();
                        this._sendRaw({
                            type: 'subscribe',
                            channel: sub.channel,
                            record_id: sub.recordId ?? null,
                            filters: sub.filters,
                            state: sub.state,
                        });
                    }

                    while (this.pendingMessages.length > 0 && socket.readyState === 1) {
                        const msg = this.pendingMessages.shift();
                        if (msg) {
                            socket.send(msg);
                        }
                    }

                    if (!settled) {
                        settled = true;
                        resolve();
                    }
                };

                socket.onmessage = (event) => {
                    this.handleIncomingMessage(String(event.data));
                };

                socket.onerror = () => {
                    if (!settled) {
                        settled = true;
                        this.setStatus('error');
                        reject(new Error('[Zenbase Realtime] Échec de connexion WebSocket.'));
                    }
                };

                socket.onclose = () => {
                    this.ws = null;
                    if (!this.manualDisconnect) {
                        this.scheduleReconnect();
                    } else {
                        this.setStatus('disconnected');
                    }
                };
            });
        })().finally(() => {
            this.connectPromise = null;
        });

        return this.connectPromise;
    }

    /**
     * Ferme proprement la connexion WebSocket et annule les reconnexions automatiques.
     */
    public disconnect(): void {
        this.manualDisconnect = true;
        if (this.reconnectTimer) {
            clearTimeout(this.reconnectTimer);
            this.reconnectTimer = null;
        }
        if (this.ws) {
            this.ws.close(1000, 'Client disconnected');
            this.ws = null;
        }
        this.channels.clear();
        this.pendingMessages.length = 0;
        this.setStatus('disconnected');
    }

    /**
     * Crée ou récupère un canal Realtime (`db:<collection>`, `presence:<room>`, `broadcast:<room>`).
     */
    public channel(name: string): RealtimeChannel {
        const clean = name.trim();
        let existing = this.channels.get(clean);
        if (!existing) {
            existing = new RealtimeChannel(this, clean);
            this.channels.set(clean, existing);
        }
        return existing;
    }

    /**
     * S'abonne aux événements DB d'une collection via WebSocket (défaut) ou SSE.
     * Retourne une fonction de désabonnement `() => void`.
     */
    public async subscribeCollection<T = Record<string, unknown>>(
        collection: string,
        callback: DbListener<T>,
        options: ZenbaseRealtimeSubscribeOptions = {},
    ): Promise<() => void> {
        const channelName = options.recordId
            ? `db:${collection}:${options.recordId}`
            : `db:${collection}`;

        if (options.transport === 'sse') {
            return this.subscribeSse<T>([channelName], (event) => {
                if (
                    event.type === 'db' &&
                    (!options.events || options.events.includes(event.event))
                ) {
                    callback(event);
                }
            }, options.filters);
        }

        const ch = this.channel(channelName);
        const wrapped: DbListener<T> = (event) => {
            if (!options.events || options.events.includes(event.event)) {
                callback(event);
            }
        };

        ch.onDb<T>('*', wrapped);
        await ch.subscribe({
            recordId: options.recordId ?? null,
            filters: options.filters,
        });

        return () => {
            ch.unsubscribe();
        };
    }

    /**
     * Ouvre un flux SSE lecture seule (`db:*` / `broadcast:*`) compatible navigateur (`EventSource`) et Node.js (`fetch`).
     */
    public async subscribeSse<T = Record<string, unknown>>(
        channels: string[],
        callback: (event: ZenbaseRealtimeDbEvent<T>) => void,
        filters?: QueryFilter[],
    ): Promise<() => void> {
        const tokenRes = await this.requestToken();
        if (tokenRes.error || !tokenRes.data) {
            throw new Error(tokenRes.error ?? '[Zenbase Realtime] Impossible d\'obtenir un ticket SSE.');
        }

        const url = new URL(tokenRes.data.sse_url);
        url.searchParams.set('token', tokenRes.data.token);
        url.searchParams.set('channels', channels.join(','));
        if (filters && filters.length > 0) {
            url.searchParams.set('filters', JSON.stringify(filters));
        }

        if (typeof globalThis.EventSource !== 'undefined') {
            const source = new globalThis.EventSource(url.toString());
            const forward = (ev: MessageEvent) => {
                try {
                    const parsed = JSON.parse(String(ev.data)) as ZenbaseRealtimeDbEvent<T>;
                    if (parsed.type === 'db') {
                        callback(parsed);
                    }
                } catch {
                    // Ignore malformed SSE payload
                }
            };

            const eventTypes: ZenbaseRealtimeDbEventName[] = [
                'record.created',
                'record.updated',
                'record.deleted',
                'collection.deleted',
            ];
            for (const type of eventTypes) {
                source.addEventListener(type, forward as EventListener);
            }

            return () => {
                source.close();
            };
        }

        // Universal fetch streaming fallback (Node.js / Edge)
        const abortController = new AbortController();
        void (async () => {
            try {
                const res = await globalThis.fetch(url.toString(), {
                    headers: { Accept: 'text/event-stream' },
                    signal: abortController.signal,
                });
                if (!res.body) {
                    return;
                }
                const reader = res.body.getReader();
                const decoder = new TextDecoder();
                let buffer = '';

                while (true) {
                    const { done, value } = await reader.read();
                    if (done) {
                        break;
                    }
                    buffer += decoder.decode(value, { stream: true });
                    const blocks = buffer.split('\n\n');
                    buffer = blocks.pop() ?? '';

                    for (const block of blocks) {
                        const dataLine = block
                            .split('\n')
                            .find((line) => line.startsWith('data:'));
                        if (!dataLine) {
                            continue;
                        }
                        try {
                            const parsed = JSON.parse(dataLine.slice(5).trim()) as ZenbaseRealtimeDbEvent<T>;
                            if (parsed.type === 'db') {
                                callback(parsed);
                            }
                        } catch {
                            // Ignore non-JSON SSE chunks
                        }
                    }
                }
            } catch {
                // Stream aborted or closed
            }
        })();

        return () => {
            abortController.abort();
        };
    }

    /**
     * Publie un événement Broadcast via la passerelle REST Laravel (`/api/v1/realtime/broadcast`) sans connexion WS persistante.
     */
    public async broadcast(
        channel: string,
        event: string,
        payload: Record<string, unknown> = {},
    ): Promise<ZenbaseResponse<{ published: boolean; channel: string; event: string }>> {
        return this.http.request<{ published: boolean; channel: string; event: string }>(
            'POST',
            '/realtime/broadcast',
            {
                body: { channel, event, payload },
            },
        );
    }

    /** @internal */
    public async _registerChannel(
        channel: RealtimeChannel,
        subscription: ActiveChannelSubscription,
    ): Promise<void> {
        this.channels.set(channel.name, channel);
        await this.connect();
        this._sendRaw({
            type: 'subscribe',
            channel: subscription.channel,
            record_id: subscription.recordId ?? null,
            filters: subscription.filters,
            state: subscription.state,
        });
    }

    /** @internal */
    public _unregisterChannel(name: string): void {
        this.channels.delete(name);
        if (this.ws && this.ws.readyState === 1) {
            this._sendRaw({
                type: 'unsubscribe',
                channel: name,
            });
        }
    }

    /** @internal */
    public _sendRaw(payload: Record<string, unknown>): void {
        const serialized = JSON.stringify(payload);
        if (this.ws && this.ws.readyState === 1) {
            this.ws.send(serialized);
        } else {
            this.pendingMessages.push(serialized);
        }
    }

    private handleIncomingMessage(raw: string): void {
        let parsed: Record<string, unknown>;
        try {
            parsed = JSON.parse(raw) as Record<string, unknown>;
        } catch {
            return;
        }

        const channelName = typeof parsed.channel === 'string' ? parsed.channel : null;
        if (!channelName) {
            return;
        }

        const channel = this.channels.get(channelName);
        if (!channel) {
            return;
        }

        const type = String(parsed.type ?? '');
        if (type === 'db') {
            channel._dispatchDb(parsed as unknown as ZenbaseRealtimeDbEvent);
        } else if (type === 'broadcast') {
            channel._dispatchBroadcast(parsed as unknown as ZenbaseRealtimeBroadcastEvent);
        } else if (type === 'push') {
            channel._dispatchPush(parsed);
        } else if (type.startsWith('presence.')) {
            channel._dispatchPresence(parsed as unknown as ZenbaseRealtimePresenceEvent);
        }
    }

    private scheduleReconnect(): void {
        if (this.manualDisconnect || this.channels.size === 0) {
            this.setStatus('disconnected');
            return;
        }

        this.reconnectAttempts++;
        this.setStatus('reconnecting');
        const delayMs = Math.min(30_000, 1000 * 2 ** Math.min(this.reconnectAttempts - 1, 5));

        this.reconnectTimer = setTimeout(() => {
            this.reconnectTimer = null;
            void this.connect().catch(() => {
                this.scheduleReconnect();
            });
        }, delayMs);
    }

    private setStatus(next: ZenbaseRealtimeStatus): void {
        if (this.status === next) {
            return;
        }
        this.status = next;
        for (const listener of this.statusListeners) {
            listener(next);
        }
    }
}
