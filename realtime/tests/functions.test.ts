import assert from 'node:assert/strict';
import { after, before, describe, it } from 'node:test';
import { signInternalRequest } from '../src/auth/token.js';
import { createRealtimeServer, type RealtimeServerInstance } from '../src/server.js';
import type { JsFunctionStepResponse } from '../src/types.js';

const TEST_SECRET = 'test-zenbase-js-functions-secret-2026';

async function postSigned(
    baseUrl: string,
    path: string,
    body: Record<string, unknown>,
    secret: string = TEST_SECRET,
): Promise<Response> {
    const rawBody = JSON.stringify(body);
    const timestamp = String(Math.floor(Date.now() / 1000));
    const signature = signInternalRequest(secret, timestamp, rawBody);

    return fetch(`${baseUrl}${path}`, {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            'X-Zenbase-Timestamp': timestamp,
            'X-Zenbase-Signature': `sha256=${signature}`,
        },
        body: rawBody,
    });
}

describe('Zenbase JavaScript Web Functions (worker_threads)', () => {
    let instance: RealtimeServerInstance;
    let baseUrl: string;

    before(async () => {
        instance = createRealtimeServer({
            port: 0,
            host: '127.0.0.1',
            secret: TEST_SECRET,
            heartbeatIntervalMs: 60_000,
            sseKeepaliveIntervalMs: 60_000,
            maxChannelsPerConnection: 20,
            maxMessagesPerSecond: 50,
            internalTimestampToleranceSeconds: 60,
            jsFunctionsEnabled: true,
            jsFunctionsMaxConcurrent: 4,
            jsFunctionsDefaultTimeoutMs: 2500,
            jsFunctionsMaxMemoryMb: 64,
        });

        const addr = await instance.listen();
        baseUrl = `http://${addr.host}:${addr.port}`;
    });

    after(async () => {
        await instance.close();
    });

    it('executes a JS function with event, env, auth, and console.log capture', async () => {
        const res = await postSigned(baseUrl, '/internal/functions/start', {
            code: `
                export default async function (event, context) {
                    console.log('Processing order for', event.payload.name);
                    return {
                        status: 201,
                        data: {
                            greeting: \`Hello \${event.payload.name}\`,
                            envMode: context.env.APP_ENV,
                            authenticated: context.auth.check(),
                            userId: context.auth.id(),
                            userEmail: context.auth.email(),
                        },
                    };
                }
            `,
            event: {
                name: 'Ada',
                payload: { name: 'Ada' },
                headers: { 'x-test': '1' },
            },
            env: { APP_ENV: 'staging' },
            auth: { id: 'usr_42', email: 'ada@example.com', auth_method: 'email' },
        });

        assert.equal(res.status, 200);
        const step = (await res.json()) as JsFunctionStepResponse;
        assert.equal(step.state, 'completed');
        if (step.state === 'completed') {
            assert.equal(step.status, 201);
            assert.equal(step.error, null);
            assert.equal(step.stdout, 'Processing order for Ada');
            assert.deepEqual(step.data, {
                greeting: 'Hello Ada',
                envMode: 'staging',
                authenticated: true,
                userId: 'usr_42',
                userEmail: 'ada@example.com',
            });
        }
    });

    it('supports arrow functions and helper declarations with micro-batched Suspend/Resume RPC', async () => {
        const startRes = await postSigned(baseUrl, '/internal/functions/start', {
            code: `
                const PREFIX = 'zen_';
                export default async (event, context) => {
                    const [created, items] = await Promise.all([
                        context.database.collection('orders').create({ ref: PREFIX + event.payload.ref }),
                        context.database.collection('orders').where('status', '==', 'paid').orderBy('created_at', 'desc').limit(5).get(),
                    ]);

                    const pushed = await context.push.sendToTopic('orders', 'New Order', created.ref);

                    return {
                        created,
                        count: items.length,
                        pushed,
                    };
                };
            `,
            event: { payload: { ref: '100' }, headers: {} },
            env: {},
            auth: null,
        });

        assert.equal(startRes.status, 200);
        const step1 = (await startRes.json()) as JsFunctionStepResponse;
        assert.equal(step1.state, 'rpc_batch');

        if (step1.state !== 'rpc_batch') {
            return;
        }

        // Promise.all micro-batching emits both database calls in a single round-trip!
        assert.equal(step1.calls.length, 2);
        assert.equal(step1.calls[0].service, 'database');
        assert.equal(step1.calls[0].method, 'create');
        assert.equal(step1.calls[1].service, 'database');
        assert.equal(step1.calls[1].method, 'query');
        assert.deepEqual(step1.calls[1].args, {
            collection: 'orders',
            filters: [{ field: 'status', operator: '==', value: 'paid' }],
            order_by: 'created_at',
            order_direction: 'desc',
            limit: 5,
            offset: null,
        });

        // Resume round 1
        const resume1 = await postSigned(baseUrl, '/internal/functions/resume', {
            session_id: step1.session_id,
            results: [
                { call_id: step1.calls[0].call_id, ok: true, data: { id: 'ord_1', ref: 'zen_100' } },
                { call_id: step1.calls[1].call_id, ok: true, data: [{ id: 'ord_0' }, { id: 'ord_1' }] },
            ],
        });

        assert.equal(resume1.status, 200);
        const step2 = (await resume1.json()) as JsFunctionStepResponse;
        assert.equal(step2.state, 'rpc_batch');

        if (step2.state !== 'rpc_batch') {
            return;
        }

        assert.equal(step2.calls.length, 1);
        assert.equal(step2.calls[0].service, 'push');
        assert.equal(step2.calls[0].method, 'sendToTopic');

        // Resume round 2 -> completes
        const resume2 = await postSigned(baseUrl, '/internal/functions/resume', {
            session_id: step2.session_id,
            results: [{ call_id: step2.calls[0].call_id, ok: true, data: { sent: true, targeted: 3 } }],
        });

        assert.equal(resume2.status, 200);
        const step3 = (await resume2.json()) as JsFunctionStepResponse;
        assert.equal(step3.state, 'completed');
        if (step3.state === 'completed') {
            assert.equal(step3.status, 200);
            assert.equal(step3.error, null);
            assert.deepEqual(step3.data, {
                created: { id: 'ord_1', ref: 'zen_100' },
                count: 2,
                pushed: { sent: true, targeted: 3 },
            });
        }
    });

    it('terminates an infinite loop via worker.terminate() without disrupting /health', async () => {
        const res = await postSigned(baseUrl, '/internal/functions/start', {
            code: `
                export default async function () {
                    while (true) {}
                }
            `,
            event: { payload: {}, headers: {} },
            env: {},
            auth: null,
            timeout_ms: 350,
        });

        assert.equal(res.status, 200);
        const step = (await res.json()) as JsFunctionStepResponse;
        assert.equal(step.state, 'completed');
        if (step.state === 'completed') {
            assert.ok(step.status === 504 || step.status === 500);
            assert.ok(step.error !== null && step.error.length > 0);
        }

        const healthRes = await fetch(`${baseUrl}/health`);
        assert.equal(healthRes.status, 200);
        const health = (await healthRes.json()) as {
            status: string;
            js_functions: { active_sessions: number };
        };
        assert.equal(health.status, 'ok');
        assert.equal(health.js_functions.active_sessions, 0);
    });

    it('rejects forbidden APIs statically and isolates sandbox globals', async () => {
        const forbiddenSnippets = [
            `export default async function () { return require('fs'); }`,
            `export default async function () { return process.env; }`,
            `export default async function () { return eval('1+1'); }`,
            `export default async function () { return new Function('return 1')(); }`,
            `export default async function () { return ({}).constructor.constructor('return 1')(); }`,
            `export default async function () { return globalThis; }`,
            `import fs from 'node:fs'; export default async function () { return fs; }`,
            `function missingExport() { return 1; }`,
        ];

        for (const code of forbiddenSnippets) {
            const res = await postSigned(baseUrl, '/internal/functions/start', {
                code,
                event: { payload: {}, headers: {} },
                env: {},
                auth: null,
            });
            assert.equal(res.status, 200);
            const step = (await res.json()) as JsFunctionStepResponse;
            assert.equal(step.state, 'completed');
            if (step.state === 'completed') {
                assert.equal(step.status, 500);
                assert.ok(step.error !== null, `Expected error for snippet: ${code}`);
            }
        }

        // Verify sandbox does not expose native fetch or Buffer
        const isolationRes = await postSigned(baseUrl, '/internal/functions/start', {
            code: `
                export default async function () {
                    return {
                        hasFetch: typeof fetch !== 'undefined',
                        hasBuffer: typeof Buffer !== 'undefined',
                        hasCryptoUuid: typeof crypto.randomUUID === 'function',
                    };
                }
            `,
            event: { payload: {}, headers: {} },
            env: {},
            auth: null,
        });
        const isolationStep = (await isolationRes.json()) as JsFunctionStepResponse;
        assert.equal(isolationStep.state, 'completed');
        if (isolationStep.state === 'completed') {
            assert.deepEqual(isolationStep.data, {
                hasFetch: false,
                hasBuffer: false,
                hasCryptoUuid: true,
            });
        }
    });

    it('rejects requests with invalid HMAC signature with 401', async () => {
        const res = await postSigned(
            baseUrl,
            '/internal/functions/start',
            {
                code: 'export default async function () { return { ok: true }; }',
                event: {},
                env: {},
                auth: null,
            },
            'wrong-secret',
        );

        assert.equal(res.status, 401);
    });

    it('enforces max concurrent worker cap with HTTP 429', async () => {
        const capped = createRealtimeServer({
            port: 0,
            host: '127.0.0.1',
            secret: TEST_SECRET,
            heartbeatIntervalMs: 60_000,
            sseKeepaliveIntervalMs: 60_000,
            maxChannelsPerConnection: 10,
            maxMessagesPerSecond: 50,
            internalTimestampToleranceSeconds: 60,
            jsFunctionsEnabled: true,
            jsFunctionsMaxConcurrent: 1,
            jsFunctionsDefaultTimeoutMs: 2500,
        });

        const addr = await capped.listen();
        const cappedUrl = `http://${addr.host}:${addr.port}`;

        try {
            // Start 1st function that pauses on an RPC call so session stays active
            const firstRes = await postSigned(cappedUrl, '/internal/functions/start', {
                code: `
                    export default async function (event, context) {
                        const rows = await context.database.collection('notes').get();
                        return { rows };
                    }
                `,
                event: { payload: {}, headers: {} },
                env: {},
                auth: null,
            });
            assert.equal(firstRes.status, 200);
            const firstStep = (await firstRes.json()) as JsFunctionStepResponse;
            assert.equal(firstStep.state, 'rpc_batch');

            // 2nd concurrent invocation must be rejected with 429
            const secondRes = await postSigned(cappedUrl, '/internal/functions/start', {
                code: `export default async function () { return { ok: true }; }`,
                event: { payload: {}, headers: {} },
                env: {},
                auth: null,
            });
            assert.equal(secondRes.status, 429);

            // Resume 1st function to release slot
            if (firstStep.state === 'rpc_batch') {
                await postSigned(cappedUrl, '/internal/functions/resume', {
                    session_id: firstStep.session_id,
                    results: [{ call_id: firstStep.calls[0].call_id, ok: true, data: [] }],
                });
            }
        } finally {
            await capped.close();
        }
    });

    it('supports async context.auth password reset RPC methods in JS Web Functions', async () => {
        const startRes = await postSigned(baseUrl, '/internal/functions/start', {
            code: `
                export default async function (event, context) {
                    const generated = await context.auth.generatePasswordReset(event.payload.email, {
                        redirectUrl: 'https://app.example.com/reset',
                    });

                    const verified = await context.auth.verifyPasswordReset({
                        email: generated.email,
                        code: generated.code,
                    });

                    const completed = await context.auth.resetPassword({
                        email: generated.email,
                        code: generated.code,
                        newPassword: event.payload.newPassword,
                        signIn: false,
                    });

                    const notified = await context.auth.forgotPassword(event.payload.email);

                    return {
                        status: 200,
                        data: { generated, verified, completed, notified },
                    };
                }
            `,
            event: {
                payload: { email: 'alice@example.com', newPassword: 'NewStrongPassword!1' },
                headers: {},
            },
            env: {},
            auth: null,
        });

        assert.equal(startRes.status, 200);
        const step1 = (await startRes.json()) as JsFunctionStepResponse;
        assert.equal(step1.state, 'rpc_batch');
        if (step1.state !== 'rpc_batch') {
            return;
        }
        assert.equal(step1.calls[0].service, 'auth');
        assert.equal(step1.calls[0].method, 'generatePasswordReset');
        assert.deepEqual(step1.calls[0].args, {
            email: 'alice@example.com',
            redirect_url: 'https://app.example.com/reset',
        });

        const resume1 = await postSigned(baseUrl, '/internal/functions/resume', {
            session_id: step1.session_id,
            results: [
                {
                    call_id: step1.calls[0].call_id,
                    ok: true,
                    data: {
                        generated: true,
                        email: 'alice@example.com',
                        code: '654321',
                        token: 'tok_abc',
                        reset_url: 'https://app.example.com/reset?token=tok_abc&email=alice%40example.com',
                        expires_at: '2026-12-01T22:30:00Z',
                        expires_in_minutes: 15,
                    },
                },
            ],
        });
        const step2 = (await resume1.json()) as JsFunctionStepResponse;
        assert.equal(step2.state, 'rpc_batch');
        if (step2.state !== 'rpc_batch') {
            return;
        }
        assert.equal(step2.calls[0].service, 'auth');
        assert.equal(step2.calls[0].method, 'verifyPasswordReset');
        assert.deepEqual(step2.calls[0].args, {
            email: 'alice@example.com',
            code: '654321',
            token: null,
        });

        const resume2 = await postSigned(baseUrl, '/internal/functions/resume', {
            session_id: step2.session_id,
            results: [
                {
                    call_id: step2.calls[0].call_id,
                    ok: true,
                    data: { valid: true, email: 'alice@example.com', expires_at: '2026-12-01T22:30:00Z' },
                },
            ],
        });
        const step3 = (await resume2.json()) as JsFunctionStepResponse;
        assert.equal(step3.state, 'rpc_batch');
        if (step3.state !== 'rpc_batch') {
            return;
        }
        assert.equal(step3.calls[0].service, 'auth');
        assert.equal(step3.calls[0].method, 'resetPassword');
        assert.deepEqual(step3.calls[0].args, {
            email: 'alice@example.com',
            code: '654321',
            token: null,
            new_password: 'NewStrongPassword!1',
            sign_in: false,
        });

        const resume3 = await postSigned(baseUrl, '/internal/functions/resume', {
            session_id: step3.session_id,
            results: [
                {
                    call_id: step3.calls[0].call_id,
                    ok: true,
                    data: {
                        reset: true,
                        user: { id: 'u1', email: 'alice@example.com', auth_method: 'email', created_at: null },
                        token: null,
                    },
                },
            ],
        });
        const step4 = (await resume3.json()) as JsFunctionStepResponse;
        assert.equal(step4.state, 'rpc_batch');
        if (step4.state !== 'rpc_batch') {
            return;
        }
        assert.equal(step4.calls[0].service, 'auth');
        assert.equal(step4.calls[0].method, 'forgotPassword');
        assert.deepEqual(step4.calls[0].args, {
            email: 'alice@example.com',
            redirect_url: null,
        });

        const resume4 = await postSigned(baseUrl, '/internal/functions/resume', {
            session_id: step4.session_id,
            results: [
                {
                    call_id: step4.calls[0].call_id,
                    ok: true,
                    data: { sent: true, expires_in_minutes: 15 },
                },
            ],
        });
        const finalStep = (await resume4.json()) as JsFunctionStepResponse;
        assert.equal(finalStep.state, 'completed');
        if (finalStep.state === 'completed') {
            assert.equal(finalStep.status, 200);
            assert.equal(finalStep.error, null);
        }
    });
});
