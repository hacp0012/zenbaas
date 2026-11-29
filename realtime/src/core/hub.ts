import { randomUUID } from 'node:crypto';
import { matchesFilters } from './filters.js';
import { PresenceStore } from './presence.js';
import type {
    ChannelKind,
    InternalBroadcastPublishPayload,
    InternalDbPublishPayload,
    InternalPushDeliveryItem,
    ParsedChannel,
    RealtimeTokenClaims,
    SubscriptionFilter,
} from '../types.js';

export interface ChannelSubscription {
    parsed: ParsedChannel;
    recordId: string | null;
    filters: SubscriptionFilter[];
}

export interface RealtimeClient {
    readonly id: string;
    readonly transport: 'ws' | 'sse';
    readonly claims: RealtimeTokenClaims;
    readonly subscriptions: Map<string, ChannelSubscription>;
    sendJson(payload: Record<string, unknown>, sseEventName?: string): void;
    close(code?: number, reason?: string): void;
}

const VALID_SEGMENT = /^[a-zA-Z0-9_.-]{1,120}$/;

export class RealtimeHub {
    private readonly startedAt = Date.now();
    private readonly clients = new Map<string, RealtimeClient>();
    private readonly appClients = new Map<string, Set<string>>();
    // internalRoomKey -> Set<connectionId>
    private readonly rooms = new Map<string, Set<string>>();
    public readonly presence = new PresenceStore();

    constructor(private readonly maxChannelsPerConnection: number = 50) {}

    public createConnectionId(): string {
        return randomUUID();
    }

    public parseAndAuthorizeChannel(
        rawChannel: string,
        claims: RealtimeTokenClaims,
        transport: 'ws' | 'sse',
    ): ParsedChannel {
        const trimmed = rawChannel.trim();
        const parts = trimmed.split(':');

        if (parts.length < 2 || parts.length > 3) {
            throw new Error(`Invalid channel syntax [${rawChannel}]. Expected db:<collection>, presence:<room>, or broadcast:<room>.`);
        }

        const kind = parts[0] as ChannelKind;

        if (kind !== 'db' && kind !== 'presence' && kind !== 'broadcast' && kind !== 'push') {
            throw new Error(`Unsupported channel kind [${parts[0]}].`);
        }

        const topic = parts[1];
        const recordId = parts[2] ?? null;

        if (!VALID_SEGMENT.test(topic)) {
            throw new Error(`Invalid channel topic [${topic}].`);
        }

        if (recordId !== null && (kind !== 'db' || !VALID_SEGMENT.test(recordId))) {
            throw new Error(`Invalid record identifier [${recordId}] for channel [${rawChannel}].`);
        }

        if (transport === 'sse' && kind === 'presence') {
            throw new Error('Presence channels require a WebSocket connection.');
        }

        if (kind === 'db') {
            if (!claims.perms.db) {
                throw new Error('DB Realtime events are disabled for this application.');
            }

            if (
                claims.perms.allowed_collections.length > 0 &&
                !claims.perms.allowed_collections.includes(topic)
            ) {
                throw new Error(`Collection [${topic}] is not allowed for Realtime subscriptions.`);
            }

            if (
                Array.isArray(claims.perms.denied_collections) &&
                claims.perms.denied_collections.includes(topic)
            ) {
                throw new Error(`Collection [${topic}] is denied by database security rules.`);
            }
        }

        if (kind === 'presence' && !claims.perms.presence) {
            throw new Error('Presence channels are disabled for this application.');
        }

        if (kind === 'broadcast' && !claims.perms.broadcast) {
            throw new Error('Broadcast channels are disabled for this application.');
        }

        if (kind === 'push') {
            if (!claims.perms.push) {
                throw new Error('Push channels are disabled for this token.');
            }

            if (claims.role !== 'secret' && claims.perms.push_device_token !== topic) {
                throw new Error('You may only subscribe to your own Push device channel.');
            }
        }

        return {
            raw: recordId ? `${kind}:${topic}:${recordId}` : `${kind}:${topic}`,
            kind,
            topic,
            recordId,
            // DB subscriptions always join the collection room so server-side filtering handles record_id & filters
            internalKey: `app:${claims.app_id}:${kind}:${topic}`,
        };
    }

    public registerClient(client: RealtimeClient): { ok: true } | { ok: false; reason: string } {
        const appId = client.claims.app_id;
        let set = this.appClients.get(appId);

        if (!set) {
            set = new Set<string>();
            this.appClients.set(appId, set);
        }

        if (set.size >= client.claims.limits.max_connections) {
            return {
                ok: false,
                reason: `Connection limit reached for application (${client.claims.limits.max_connections}).`,
            };
        }

        this.clients.set(client.id, client);
        set.add(client.id);

        return { ok: true };
    }

    public unregisterClient(connectionId: string): void {
        const client = this.clients.get(connectionId);

        if (!client) {
            return;
        }

        for (const sub of Array.from(client.subscriptions.values())) {
            this.unsubscribe(client, sub.parsed.raw);
        }

        this.clients.delete(connectionId);

        const appSet = this.appClients.get(client.claims.app_id);

        if (appSet) {
            appSet.delete(connectionId);
            if (appSet.size === 0) {
                this.appClients.delete(client.claims.app_id);
            }
        }
    }

    public subscribe(
        client: RealtimeClient,
        rawChannel: string,
        options: {
            recordId?: string | null;
            filters?: SubscriptionFilter[];
            state?: Record<string, unknown>;
        } = {},
    ): ParsedChannel {
        const parsed = this.parseAndAuthorizeChannel(rawChannel, client.claims, client.transport);

        if (
            !client.subscriptions.has(parsed.raw) &&
            client.subscriptions.size >= this.maxChannelsPerConnection
        ) {
            throw new Error(`Maximum channels per connection reached (${this.maxChannelsPerConnection}).`);
        }

        const effectiveRecordId = options.recordId ?? parsed.recordId;
        const filters = Array.isArray(options.filters) ? options.filters : [];

        client.subscriptions.set(parsed.raw, {
            parsed,
            recordId: effectiveRecordId,
            filters,
        });

        let room = this.rooms.get(parsed.internalKey);

        if (!room) {
            room = new Set<string>();
            this.rooms.set(parsed.internalKey, room);
        }

        room.add(client.id);

        if (parsed.kind === 'presence') {
            if (options.state && typeof options.state === 'object') {
                this.trackPresence(client, parsed, options.state);
            }

            client.sendJson({
                type: 'presence.sync',
                channel: parsed.raw,
                members: this.presence.list(parsed.internalKey),
            });
        }

        return parsed;
    }

    public unsubscribe(client: RealtimeClient, rawChannel: string): boolean {
        const trimmed = rawChannel.trim();
        const sub = client.subscriptions.get(trimmed);

        if (!sub) {
            return false;
        }

        client.subscriptions.delete(trimmed);

        // Leave presence if tracked in this room
        if (sub.parsed.kind === 'presence') {
            const left = this.presence.untrack(sub.parsed.internalKey, client.id);
            if (left) {
                this.broadcastToRoom(
                    sub.parsed.internalKey,
                    {
                        type: 'presence.leave',
                        channel: sub.parsed.raw,
                        member: left,
                        timestamp: new Date().toISOString(),
                    },
                    client.id,
                );
            }
        }

        // Remove client from internal room only if no other subscription maps to the same internalKey
        const stillNeedsRoom = Array.from(client.subscriptions.values()).some(
            (other) => other.parsed.internalKey === sub.parsed.internalKey,
        );

        if (!stillNeedsRoom) {
            const room = this.rooms.get(sub.parsed.internalKey);
            if (room) {
                room.delete(client.id);
                if (room.size === 0) {
                    this.rooms.delete(sub.parsed.internalKey);
                }
            }
        }

        return true;
    }

    public trackPresence(
        client: RealtimeClient,
        parsed: ParsedChannel,
        state: Record<string, unknown>,
    ): void {
        const serialized = JSON.stringify(state);
        if (Buffer.byteLength(serialized, 'utf8') > client.claims.limits.max_payload_bytes) {
            throw new Error('Presence state exceeds maximum allowed payload size.');
        }

        const { action, member } = this.presence.track(
            parsed.internalKey,
            client.id,
            client.claims.user,
            state,
        );

        this.broadcastToRoom(parsed.internalKey, {
            type: action === 'join' ? 'presence.join' : 'presence.update',
            channel: parsed.raw,
            member,
            timestamp: new Date().toISOString(),
        });
    }

    public untrackPresence(client: RealtimeClient, rawChannel: string): void {
        const sub = client.subscriptions.get(rawChannel.trim());

        if (!sub || sub.parsed.kind !== 'presence') {
            return;
        }

        const left = this.presence.untrack(sub.parsed.internalKey, client.id);

        if (left) {
            this.broadcastToRoom(sub.parsed.internalKey, {
                type: 'presence.leave',
                channel: sub.parsed.raw,
                member: left,
                timestamp: new Date().toISOString(),
            });
        }
    }

    public relayClientBroadcast(
        sender: RealtimeClient,
        rawChannel: string,
        event: string,
        payload: unknown,
        includeSelf: boolean = false,
    ): void {
        if (!sender.claims.perms.broadcast) {
            throw new Error('Broadcast channels are disabled for this application.');
        }

        const normalizedChannel = rawChannel.startsWith('broadcast:')
            ? rawChannel
            : `broadcast:${rawChannel}`;

        const parsed = this.parseAndAuthorizeChannel(normalizedChannel, sender.claims, sender.transport);

        if (!sender.subscriptions.has(parsed.raw)) {
            throw new Error(`You must subscribe to [${parsed.raw}] before broadcasting to it.`);
        }

        const cleanEvent = event.trim();
        if (!cleanEvent || !VALID_SEGMENT.test(cleanEvent)) {
            throw new Error(`Invalid broadcast event name [${event}].`);
        }

        const safePayload = payload ?? {};
        const byteSize = Buffer.byteLength(JSON.stringify(safePayload), 'utf8');

        if (byteSize > sender.claims.limits.max_payload_bytes) {
            throw new Error(
                `Broadcast payload exceeds maximum allowed size (${sender.claims.limits.max_payload_bytes} bytes).`,
            );
        }

        this.broadcastToRoom(
            parsed.internalKey,
            {
                type: 'broadcast',
                channel: parsed.raw,
                event: cleanEvent,
                payload: safePayload,
                sender: {
                    connection_id: sender.id,
                    user_id: sender.claims.user?.id ?? null,
                },
                timestamp: new Date().toISOString(),
            },
            includeSelf ? null : sender.id,
            `broadcast.${cleanEvent}`,
        );
    }

    public publishInternalDbEvent(event: InternalDbPublishPayload): number {
        const internalKey = `app:${event.app_id}:db:${event.collection}`;
        const room = this.rooms.get(internalKey);

        if (!room || room.size === 0) {
            return 0;
        }

        let delivered = 0;

        for (const connId of room) {
            const client = this.clients.get(connId);

            if (!client) {
                continue;
            }

            for (const sub of client.subscriptions.values()) {
                if (sub.parsed.internalKey !== internalKey) {
                    continue;
                }

                if (
                    sub.recordId !== null &&
                    event.event !== 'collection.deleted' &&
                    event.record_id !== sub.recordId
                ) {
                    continue;
                }

                if (
                    sub.filters.length > 0 &&
                    event.event !== 'record.deleted' &&
                    event.event !== 'collection.deleted' &&
                    !matchesFilters(event.record, sub.filters)
                ) {
                    continue;
                }

                client.sendJson(
                    {
                        type: 'db',
                        channel: sub.parsed.raw,
                        event: event.event,
                        collection: event.collection,
                        record_id: event.record_id,
                        record: event.record,
                        timestamp: event.timestamp,
                    },
                    event.event,
                );
                delivered++;
            }
        }

        return delivered;
    }

    public publishInternalBroadcast(event: InternalBroadcastPublishPayload): number {
        const topic = event.channel.startsWith('broadcast:')
            ? event.channel.slice(10)
            : event.channel;
        const internalKey = `app:${event.app_id}:broadcast:${topic}`;

        return this.broadcastToRoom(
            internalKey,
            {
                type: 'broadcast',
                channel: `broadcast:${topic}`,
                event: event.event,
                payload: event.payload,
                sender: event.sender,
                timestamp: event.timestamp,
            },
            null,
            `broadcast.${event.event}`,
        );
    }

    public deliverLivePush(appId: string, item: InternalPushDeliveryItem): boolean {
        const internalKey = `app:${appId}:push:${item.device_token}`;
        const delivered = this.broadcastToRoom(
            internalKey,
            {
                type: 'push',
                channel: `push:${item.device_token}`,
                id: item.message_id,
                seq: item.seq,
                notification: item.notification,
                data: item.data,
                priority: item.priority,
                timestamp: item.timestamp,
            },
            null,
            'push',
        );

        return delivered > 0;
    }

    public getAppStats(appId: string): {
        ws_connections: number;
        sse_connections: number;
        total_connections: number;
        channels_count: number;
        presence_members_count: number;
        uptime_seconds: number;
    } {
        const set = this.appClients.get(appId);
        let ws = 0;
        let sse = 0;

        if (set) {
            for (const connId of set) {
                const client = this.clients.get(connId);
                if (!client) {
                    continue;
                }
                if (client.transport === 'ws') {
                    ws++;
                } else {
                    sse++;
                }
            }
        }

        const roomPrefix = `app:${appId}:`;
        let channelsCount = 0;

        for (const roomKey of this.rooms.keys()) {
            if (roomKey.startsWith(roomPrefix)) {
                channelsCount++;
            }
        }

        return {
            ws_connections: ws,
            sse_connections: sse,
            total_connections: ws + sse,
            channels_count: channelsCount,
            presence_members_count: this.presence.countForApp(appId),
            uptime_seconds: Math.floor((Date.now() - this.startedAt) / 1000),
        };
    }

    public getGlobalHealth(): {
        status: 'ok';
        uptime_seconds: number;
        total_connections: number;
        active_apps: number;
        active_rooms: number;
    } {
        return {
            status: 'ok',
            uptime_seconds: Math.floor((Date.now() - this.startedAt) / 1000),
            total_connections: this.clients.size,
            active_apps: this.appClients.size,
            active_rooms: this.rooms.size,
        };
    }

    private broadcastToRoom(
        internalKey: string,
        message: Record<string, unknown>,
        excludeConnectionId: string | null = null,
        sseEventName?: string,
    ): number {
        const room = this.rooms.get(internalKey);

        if (!room || room.size === 0) {
            return 0;
        }

        let delivered = 0;

        for (const connId of room) {
            if (excludeConnectionId && connId === excludeConnectionId) {
                continue;
            }

            const client = this.clients.get(connId);

            if (!client) {
                continue;
            }

            client.sendJson(message, sseEventName);
            delivered++;
        }

        return delivered;
    }
}
