import assert from 'node:assert/strict';
import { after, before, describe, it } from 'node:test';
import { WebSocket } from 'ws';
import { signInternalRequest, signToken } from '../src/auth/token.js';
import { createRealtimeServer, type RealtimeServerInstance } from '../src/server.js';
import type { RealtimeTokenClaims } from '../src/types.js';

const TEST_SECRET = 'test-zenbase-realtime-secret-key-2026';

function buildClaims(overrides: Partial<RealtimeTokenClaims> = {}): RealtimeTokenClaims {
    const now = Math.floor(Date.now() / 1000);
    return {
        iss: 'zenbase',
        iat: now,
        exp: now + 300,
        app_id: 'app-alpha',
        role: 'public',
        user: { id: 'user-1', email: 'alice@example.com', name: 'Alice' },
        perms: {
            db: true,
            presence: true,
            broadcast: true,
            allowed_collections: [],
        },
        limits: {
            max_connections: 10,
            max_payload_bytes: 16_384,
        },
        origins: [],
        ...overrides,
    };
}

function connectWs(
    baseUrl: string,
    token: string,
    headers?: Record<string, string>,
): Promise<{ ws: WebSocket; messages: Record<string, unknown>[]; nextMessage: () => Promise<Record<string, unknown>> }> {
    return new Promise((resolve, reject) => {
        const ws = new WebSocket(`${baseUrl.replace(/^http/, 'ws')}/ws?token=${encodeURIComponent(token)}`, {
            headers,
        });
        const queue: Record<string, unknown>[] = [];
        const waiters: Array<(msg: Record<string, unknown>) => void> = [];

        ws.on('message', (data) => {
            const parsed = JSON.parse(data.toString('utf8')) as Record<string, unknown>;
            const waiter = waiters.shift();
            if (waiter) {
                waiter(parsed);
            } else {
                queue.push(parsed);
            }
        });

        const nextMessage = (): Promise<Record<string, unknown>> => {
            const queued = queue.shift();
            if (queued) {
                return Promise.resolve(queued);
            }
            return new Promise((res, rej) => {
                const timer = setTimeout(() => rej(new Error('Timed out waiting for WS message')), 3000);
                waiters.push((msg) => {
                    clearTimeout(timer);
                    res(msg);
                });
            });
        };

        ws.once('open', () => resolve({ ws, messages: queue, nextMessage }));
        ws.once('error', reject);
        ws.once('unexpected-response', (_req, res) => {
            reject(new Error(`WS upgrade rejected with HTTP ${res.statusCode}`));
        });
    });
}

async function publishInternal(baseUrl: string, body: Record<string, unknown>): Promise<Response> {
    const rawBody = JSON.stringify(body);
    const timestamp = String(Math.floor(Date.now() / 1000));
    const signature = signInternalRequest(TEST_SECRET, timestamp, rawBody);

    return fetch(`${baseUrl}/internal/publish`, {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            'X-Zenbase-Timestamp': timestamp,
            'X-Zenbase-Signature': `sha256=${signature}`,
        },
        body: rawBody,
    });
}

describe('Zenbase Realtime Node.js Server', () => {
    let instance: RealtimeServerInstance;
    let baseUrl: string;

    before(async () => {
        instance = createRealtimeServer({
            port: 0,
            host: '127.0.0.1',
            secret: TEST_SECRET,
            heartbeatIntervalMs: 30_000,
            sseKeepaliveIntervalMs: 25_000,
            maxChannelsPerConnection: 20,
            maxMessagesPerSecond: 50,
            internalTimestampToleranceSeconds: 60,
        });
        const addr = await instance.listen();
        baseUrl = `http://127.0.0.1:${addr.port}`;
    });

    after(async () => {
        await instance.close();
    });

    it('responds to /health', async () => {
        const res = await fetch(`${baseUrl}/health`);
        assert.equal(res.status, 200);
        const json = (await res.json()) as { status: string };
        assert.equal(json.status, 'ok');
    });

    it('rejects invalid, expired, or disallowed-origin WebSocket connections', async () => {
        await assert.rejects(() => connectWs(baseUrl, 'invalid.token.here'), /401/);

        const expiredToken = signToken(
            buildClaims({ exp: Math.floor(Date.now() / 1000) - 10 }),
            TEST_SECRET,
        );
        await assert.rejects(() => connectWs(baseUrl, expiredToken), /401/);

        const corsToken = signToken(
            buildClaims({ origins: ['https://allowed.example.com'] }),
            TEST_SECRET,
        );
        await assert.rejects(
            () => connectWs(baseUrl, corsToken, { Origin: 'https://evil.example.com' }),
            /403/,
        );
    });

    it('isolates apps strictly and delivers filtered DB Realtime events over WebSocket', async () => {
        const tokenA = signToken(buildClaims({ app_id: 'app-a' }), TEST_SECRET);
        const tokenB = signToken(buildClaims({ app_id: 'app-b' }), TEST_SECRET);

        const clientA = await connectWs(baseUrl, tokenA);
        const clientB = await connectWs(baseUrl, tokenB);

        const helloA = await clientA.nextMessage();
        const helloB = await clientB.nextMessage();
        assert.equal(helloA.type, 'connected');
        assert.equal(helloB.type, 'connected');

        clientA.ws.send(
            JSON.stringify({
                type: 'subscribe',
                channel: 'db:messages',
                filters: [{ field: 'room_id', operator: '==', value: 'room-42' }],
            }),
        );
        clientB.ws.send(JSON.stringify({ type: 'subscribe', channel: 'db:messages' }));

        assert.equal((await clientA.nextMessage()).type, 'subscribed');
        assert.equal((await clientB.nextMessage()).type, 'subscribed');

        // Event for app-a that does NOT match filter (room-99)
        const nonMatching = await publishInternal(baseUrl, {
            kind: 'db',
            app_id: 'app-a',
            event: 'record.created',
            collection: 'messages',
            record_id: 'rec-1',
            record: { id: 'rec-1', collection: 'messages', room_id: 'room-99', data: { room_id: 'room-99' } },
            timestamp: new Date().toISOString(),
        });
        assert.equal(nonMatching.status, 200);
        assert.equal(((await nonMatching.json()) as { delivered: number }).delivered, 0);

        // Event for app-a that MATCHES filter (room-42)
        const matching = await publishInternal(baseUrl, {
            kind: 'db',
            app_id: 'app-a',
            event: 'record.created',
            collection: 'messages',
            record_id: 'rec-2',
            record: { id: 'rec-2', collection: 'messages', room_id: 'room-42', data: { room_id: 'room-42', text: 'Hello' } },
            timestamp: new Date().toISOString(),
        });
        assert.equal(matching.status, 200);
        assert.equal(((await matching.json()) as { delivered: number }).delivered, 1);

        const receivedA = await clientA.nextMessage();
        assert.equal(receivedA.type, 'db');
        assert.equal(receivedA.event, 'record.created');
        assert.equal(receivedA.record_id, 'rec-2');

        // app-b must NOT have received anything
        assert.equal(clientB.messages.length, 0);

        clientA.ws.close();
        clientB.ws.close();
    });

    it('handles Presence sync, join, update, and leave on disconnect', async () => {
        const token1 = signToken(
            buildClaims({ app_id: 'app-presence', user: { id: 'u1', email: 'u1@test.dev', name: 'One' } }),
            TEST_SECRET,
        );
        const token2 = signToken(
            buildClaims({ app_id: 'app-presence', user: { id: 'u2', email: 'u2@test.dev', name: 'Two' } }),
            TEST_SECRET,
        );

        const c1 = await connectWs(baseUrl, token1);
        const c2 = await connectWs(baseUrl, token2);
        await c1.nextMessage();
        await c2.nextMessage();

        c1.ws.send(JSON.stringify({ type: 'subscribe', channel: 'presence:lobby', state: { status: 'online' } }));
        const c1Join = await c1.nextMessage();
        const c1Sync = await c1.nextMessage();
        const c1Sub = await c1.nextMessage();
        assert.equal(c1Join.type, 'presence.join');
        assert.equal(c1Sync.type, 'presence.sync');
        assert.equal((c1Sync.members as unknown[]).length, 1);
        assert.equal(c1Sub.type, 'subscribed');

        c2.ws.send(JSON.stringify({ type: 'subscribe', channel: 'presence:lobby', state: { status: 'typing' } }));
        const c1NotifiedJoin = await c1.nextMessage();
        assert.equal(c1NotifiedJoin.type, 'presence.join');

        const c2Join = await c2.nextMessage();
        const c2Sync = await c2.nextMessage();
        const c2Sub = await c2.nextMessage();
        assert.equal(c2Join.type, 'presence.join');
        assert.equal(c2Sync.type, 'presence.sync');
        assert.equal((c2Sync.members as unknown[]).length, 2);
        assert.equal(c2Sub.type, 'subscribed');

        // Update state
        c2.ws.send(JSON.stringify({ type: 'presence.track', channel: 'presence:lobby', state: { status: 'idle' } }));
        const c1Update = await c1.nextMessage();
        assert.equal(c1Update.type, 'presence.update');

        // Disconnect c2 -> c1 must receive presence.leave
        c2.ws.close();
        const c1Leave = await c1.nextMessage();
        assert.equal(c1Leave.type, 'presence.leave');

        c1.ws.close();
    });

    it('relays client Broadcast messages and enforces payload limits', async () => {
        const token = signToken(
            buildClaims({ app_id: 'app-bcast', limits: { max_connections: 10, max_payload_bytes: 1024 } }),
            TEST_SECRET,
        );

        const c1 = await connectWs(baseUrl, token);
        const c2 = await connectWs(baseUrl, token);
        await c1.nextMessage();
        await c2.nextMessage();

        c1.ws.send(JSON.stringify({ type: 'subscribe', channel: 'broadcast:cursors' }));
        c2.ws.send(JSON.stringify({ type: 'subscribe', channel: 'broadcast:cursors' }));
        await c1.nextMessage();
        await c2.nextMessage();

        c1.ws.send(
            JSON.stringify({
                type: 'broadcast',
                channel: 'broadcast:cursors',
                event: 'move',
                payload: { x: 120, y: 340 },
            }),
        );

        const received = await c2.nextMessage();
        assert.equal(received.type, 'broadcast');
        assert.equal(received.event, 'move');
        assert.deepEqual(received.payload, { x: 120, y: 340 });

        // Oversized payload triggers error
        c1.ws.send(
            JSON.stringify({
                type: 'broadcast',
                channel: 'broadcast:cursors',
                event: 'move',
                payload: { blob: 'x'.repeat(2000) },
            }),
        );
        const errMsg = await c1.nextMessage();
        assert.equal(errMsg.type, 'error');

        c1.ws.close();
        c2.ws.close();
    });

    it('streams DB events over SSE and reports per-app stats via signed /internal/stats', async () => {
        const token = signToken(buildClaims({ app_id: 'app-sse' }), TEST_SECRET);
        const controller = new AbortController();

        const sseRes = await fetch(
            `${baseUrl}/sse?token=${encodeURIComponent(token)}&channels=${encodeURIComponent('db:orders')}`,
            { signal: controller.signal },
        );
        assert.equal(sseRes.status, 200);
        assert.match(sseRes.headers.get('content-type') ?? '', /text\/event-stream/);

        const reader = sseRes.body!.getReader();
        const decoder = new TextDecoder();
        let buffer = '';

        const readUntil = async (pattern: RegExp): Promise<string> => {
            while (!pattern.test(buffer)) {
                const { value, done } = await reader.read();
                if (done) {
                    throw new Error(`SSE stream closed before matching ${pattern}. Buffer: ${buffer}`);
                }
                buffer += decoder.decode(value, { stream: true });
            }
            return buffer;
        };

        try {
            // Read initial connected event
            await readUntil(/event: connected/);

            // Check /internal/stats
            const query = 'app_id=app-sse';
            const ts = String(Math.floor(Date.now() / 1000));
            const sig = signInternalRequest(TEST_SECRET, ts, query);
            const statsRes = await fetch(`${baseUrl}/internal/stats?${query}`, {
                headers: {
                    'X-Zenbase-Timestamp': ts,
                    'X-Zenbase-Signature': `sha256=${sig}`,
                },
            });
            assert.equal(statsRes.status, 200);
            const stats = (await statsRes.json()) as { sse_connections: number; total_connections: number };
            assert.equal(stats.sse_connections, 1);
            assert.equal(stats.total_connections, 1);

            // Publish DB event and verify SSE receives it
            await publishInternal(baseUrl, {
                kind: 'db',
                app_id: 'app-sse',
                event: 'record.created',
                collection: 'orders',
                record_id: 'ord-1',
                record: { id: 'ord-1', collection: 'orders', total: 49, data: { total: 49 } },
                timestamp: new Date().toISOString(),
            });

            await readUntil(/event: record\.created[\s\S]*ord-1/);
        } finally {
            controller.abort();
            await reader.cancel().catch(() => {});
        }
    });
});
