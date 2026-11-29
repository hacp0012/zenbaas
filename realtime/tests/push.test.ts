import assert from 'node:assert/strict';
import { after, before, describe, it } from 'node:test';
import { WebSocket } from 'ws';
import { signInternalRequest, signToken } from '../src/auth/token.js';
import { createRealtimeServer, type RealtimeServerInstance } from '../src/server.js';
import type { InternalPushDeliverResult, RealtimeTokenClaims } from '../src/types.js';

const TEST_SECRET = 'test-zenbase-push-secret-2026';

function buildPushClaims(
    deviceToken: string | null,
    overrides: Partial<RealtimeTokenClaims> = {},
): RealtimeTokenClaims {
    const now = Math.floor(Date.now() / 1000);
    return {
        iss: 'zenbase',
        iat: now,
        exp: now + 300,
        app_id: 'app-push-1',
        role: 'public',
        user: null,
        perms: {
            db: false,
            presence: false,
            broadcast: false,
            push: true,
            push_device_token: deviceToken,
            allowed_collections: [],
        },
        limits: {
            max_connections: 10,
            max_payload_bytes: 32_768,
        },
        origins: [],
        ...overrides,
    };
}

function connectWs(
    baseUrl: string,
    token: string,
): Promise<{ ws: WebSocket; nextMessage: () => Promise<Record<string, unknown>> }> {
    return new Promise((resolve, reject) => {
        const ws = new WebSocket(`${baseUrl.replace(/^http/, 'ws')}/ws?token=${encodeURIComponent(token)}`);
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

        ws.once('open', () => resolve({ ws, nextMessage }));
        ws.once('error', reject);
    });
}

async function postPushDeliver(baseUrl: string, body: Record<string, unknown>): Promise<Response> {
    const rawBody = JSON.stringify(body);
    const timestamp = String(Math.floor(Date.now() / 1000));
    const signature = signInternalRequest(TEST_SECRET, timestamp, rawBody);

    return fetch(`${baseUrl}/internal/push/deliver`, {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            'X-Zenbase-Timestamp': timestamp,
            'X-Zenbase-Signature': `sha256=${signature}`,
        },
        body: rawBody,
    });
}

describe('Zenbase Push Delivery on Node.js Server', () => {
    let instance: RealtimeServerInstance;
    let baseUrl: string;
    const sentWebPushes: Array<{ endpoint: string; payload: string }> = [];

    before(async () => {
        instance = createRealtimeServer(
            {
                port: 0,
                host: '127.0.0.1',
                secret: TEST_SECRET,
                heartbeatIntervalMs: 30_000,
                sseKeepaliveIntervalMs: 25_000,
                maxChannelsPerConnection: 20,
                maxMessagesPerSecond: 50,
                internalTimestampToleranceSeconds: 60,
            },
            {
                webPushSendFn: async (subscription, payload) => {
                    if (subscription.endpoint.includes('/gone')) {
                        const err = new Error('Gone') as Error & { statusCode: number };
                        err.statusCode = 410;
                        throw err;
                    }
                    sentWebPushes.push({ endpoint: subscription.endpoint, payload });
                },
            },
        );
        const addr = await instance.listen();
        baseUrl = `http://127.0.0.1:${addr.port}`;
    });

    after(async () => {
        await instance.close();
    });

    it('isolates push device channels so Device A cannot subscribe to Device B', async () => {
        const tokenA = signToken(buildPushClaims('zb_push_device_A'), TEST_SECRET);
        const clientA = await connectWs(baseUrl, tokenA);
        assert.equal((await clientA.nextMessage()).type, 'connected');

        // Attempt to hijack Device B's push channel
        clientA.ws.send(JSON.stringify({ type: 'subscribe', channel: 'push:zb_push_device_B' }));
        const errMsg = await clientA.nextMessage();
        assert.equal(errMsg.type, 'error');
        assert.match(String(errMsg.message), /own Push device channel/i);

        // Subscribe to own channel succeeds
        clientA.ws.send(JSON.stringify({ type: 'subscribe', channel: 'push:zb_push_device_A' }));
        const okMsg = await clientA.nextMessage();
        assert.equal(okMsg.type, 'subscribed');

        clientA.ws.close();
    });

    it('delivers live WS push, reports offline devices, dispatches Web Push VAPID, and flags 410 Gone tokens', async () => {
        const tokenOnline = signToken(buildPushClaims('zb_push_online_1'), TEST_SECRET);
        const onlineClient = await connectWs(baseUrl, tokenOnline);
        await onlineClient.nextMessage();

        onlineClient.ws.send(JSON.stringify({ type: 'subscribe', channel: 'push:zb_push_online_1' }));
        await onlineClient.nextMessage();

        const res = await postPushDeliver(baseUrl, {
            app_id: 'app-push-1',
            vapid: {
                subject: 'mailto:push@zenbase.test',
                public_key: 'test-pub-key',
                private_key: 'test-priv-key',
            },
            items: [
                {
                    message_id: 'msg-live',
                    seq: 1,
                    device_token: 'zb_push_online_1',
                    platform: 'ws',
                    subscription: null,
                    notification: { title: 'Order #1', body: 'Paid', icon: null, click_action: null },
                    data: { order_id: 1 },
                    priority: 'high',
                    ttl: 3600,
                    timestamp: new Date().toISOString(),
                },
                {
                    message_id: 'msg-offline',
                    seq: 2,
                    device_token: 'zb_push_offline_2',
                    platform: 'android',
                    subscription: null,
                    notification: { title: 'Order #2', body: 'Queued', icon: null, click_action: null },
                    data: { order_id: 2 },
                    priority: 'normal',
                    ttl: 3600,
                    timestamp: new Date().toISOString(),
                },
                {
                    message_id: 'msg-web-ok',
                    seq: 3,
                    device_token: 'zb_push_web_3',
                    platform: 'web',
                    subscription: {
                        endpoint: 'https://push.browser.test/ok',
                        keys: { p256dh: 'p256', auth: 'auth' },
                    },
                    notification: { title: 'Web Push', body: 'Wakes SW', icon: null, click_action: '/' },
                    data: { source: 'web' },
                    priority: 'high',
                    ttl: 3600,
                    timestamp: new Date().toISOString(),
                },
                {
                    message_id: 'msg-web-gone',
                    seq: 4,
                    device_token: 'zb_push_web_gone_4',
                    platform: 'web',
                    subscription: {
                        endpoint: 'https://push.browser.test/gone',
                        keys: { p256dh: 'p256', auth: 'auth' },
                    },
                    notification: { title: 'Expired', body: 'Gone', icon: null, click_action: null },
                    data: {},
                    priority: 'normal',
                    ttl: 3600,
                    timestamp: new Date().toISOString(),
                },
            ],
        });

        assert.equal(res.status, 200);
        const report = (await res.json()) as InternalPushDeliverResult;
        assert.deepEqual(report.delivered_live_ids, ['msg-live']);
        assert.deepEqual(report.offline_ids, ['msg-offline']);
        assert.deepEqual(report.webpush_sent_ids, ['msg-web-ok']);
        assert.deepEqual(report.gone_tokens, ['zb_push_web_gone_4']);
        assert.ok(report.failed['msg-web-gone']);
        assert.equal(sentWebPushes.length, 1);

        const pushedToWs = await onlineClient.nextMessage();
        assert.equal(pushedToWs.type, 'push');
        assert.equal(pushedToWs.id, 'msg-live');
        assert.equal(pushedToWs.seq, 1);

        onlineClient.ws.close();
    });
});
