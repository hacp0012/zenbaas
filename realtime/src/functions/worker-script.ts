import { randomUUID } from 'node:crypto';
import vm from 'node:vm';
import { type MessagePort, parentPort, workerData } from 'node:worker_threads';
import type {
    JsFunctionAuthSnapshot,
    JsFunctionRpcCall,
    JsFunctionRpcResult,
    JsFunctionRpcService,
} from '../types.js';

interface WorkerPayload {
    transformedCode: string;
    event: Record<string, unknown>;
    env: Record<string, string>;
    auth: JsFunctionAuthSnapshot | null;
    timeoutMs: number;
}

interface PendingRpcPromise {
    resolve: (value: unknown) => void;
    reject: (reason: Error) => void;
}

const MAX_STDOUT_CHARS = 16_384;

if (!parentPort) {
    throw new Error('Zenbase JS worker must be spawned inside a worker_threads Worker.');
}

const port: MessagePort = parentPort;

const payload = workerData as WorkerPayload;

const stdoutParts: string[] = [];
let stdoutLength = 0;

function appendStdout(prefix: string, args: unknown[]): void {
    if (stdoutLength >= MAX_STDOUT_CHARS) {
        return;
    }

    const formatted = args
        .map((item) => {
            if (typeof item === 'string') {
                return item;
            }
            if (item instanceof Error) {
                return item.message;
            }
            try {
                return JSON.stringify(item);
            } catch {
                return String(item);
            }
        })
        .join(' ');

    const line = prefix ? `${prefix}${formatted}` : formatted;
    const remaining = MAX_STDOUT_CHARS - stdoutLength;
    const chunk = line.length > remaining ? `${line.slice(0, Math.max(0, remaining - 3))}...` : line;
    stdoutParts.push(chunk);
    stdoutLength += chunk.length + 1;
}

function getStdout(): string | null {
    if (stdoutParts.length === 0) {
        return null;
    }
    return stdoutParts.join('\n');
}

const pendingBatch: JsFunctionRpcCall[] = [];
const inFlight = new Map<string, PendingRpcPromise>();
let batchScheduled = false;

function flushRpcBatch(): void {
    batchScheduled = false;
    if (pendingBatch.length === 0) {
        return;
    }

    const calls = pendingBatch.splice(0, pendingBatch.length);
    port.postMessage({
        type: 'rpc_batch',
        calls,
    });
}

function callRpc(
    service: JsFunctionRpcService,
    method: string,
    args: Record<string, unknown>,
): Promise<unknown> {
    const callId = randomUUID();

    return new Promise((resolve, reject) => {
        inFlight.set(callId, { resolve, reject });
        pendingBatch.push({
            call_id: callId,
            service,
            method,
            args,
        });

        if (!batchScheduled) {
            batchScheduled = true;
            queueMicrotask(flushRpcBatch);
        }
    });
}

port.on('message', (message: unknown) => {
    if (!message || typeof message !== 'object') {
        return;
    }

    const msg = message as { type?: string; results?: JsFunctionRpcResult[] };
    if (msg.type !== 'rpc_results' || !Array.isArray(msg.results)) {
        return;
    }

    for (const res of msg.results) {
        const waiter = inFlight.get(res.call_id);
        if (!waiter) {
            continue;
        }
        inFlight.delete(res.call_id);

        if (res.ok) {
            waiter.resolve(res.data);
        } else {
            waiter.reject(new Error(res.error || `RPC error on ${res.call_id}`));
        }
    }
});

interface QueryFilter {
    field: string;
    operator: string;
    value: unknown;
}

function createCollectionBuilder(collectionName: string): Record<string, unknown> {
    const filters: QueryFilter[] = [];
    let orderByField: string | null = null;
    let orderDirection: 'asc' | 'desc' = 'asc';
    let limitCount: number | null = null;
    let offsetCount: number | null = null;

    const builder: Record<string, unknown> = {
        where(field: string, operatorOrValue: unknown, maybeValue?: unknown) {
            if (arguments.length === 2) {
                filters.push({
                    field: String(field),
                    operator: '==',
                    value: operatorOrValue,
                });
            } else {
                filters.push({
                    field: String(field),
                    operator: String(operatorOrValue),
                    value: maybeValue,
                });
            }
            return builder;
        },
        orderBy(field: string, direction = 'asc') {
            orderByField = String(field);
            orderDirection = String(direction).toLowerCase() === 'desc' ? 'desc' : 'asc';
            return builder;
        },
        limit(count: number) {
            limitCount = Math.max(1, Number(count) || 1);
            return builder;
        },
        offset(count: number) {
            offsetCount = Math.max(0, Number(count) || 0);
            return builder;
        },
        get() {
            return callRpc('database', 'query', {
                collection: collectionName,
                filters: [...filters],
                order_by: orderByField,
                order_direction: orderDirection,
                limit: limitCount,
                offset: offsetCount,
            });
        },
        select() {
            return callRpc('database', 'query', {
                collection: collectionName,
                filters: [...filters],
                order_by: orderByField,
                order_direction: orderDirection,
                limit: limitCount,
                offset: offsetCount,
            });
        },
        find(id: string) {
            return callRpc('database', 'find', {
                collection: collectionName,
                id: String(id),
            });
        },
        create(data: Record<string, unknown>) {
            return callRpc('database', 'create', {
                collection: collectionName,
                data: data && typeof data === 'object' ? data : {},
            });
        },
        update(id: string, data: Record<string, unknown>) {
            return callRpc('database', 'update', {
                collection: collectionName,
                id: String(id),
                data: data && typeof data === 'object' ? data : {},
            });
        },
        delete(id: string) {
            return callRpc('database', 'delete', {
                collection: collectionName,
                id: String(id),
            });
        },
    };

    return Object.freeze(builder);
}

function createHttpBuilder(
    baseHeaders: Record<string, string> = {},
    timeoutSeconds: number | null = null,
): Record<string, unknown> {
    const mergeHeaders = (extra?: Record<string, unknown>): Record<string, string> => {
        const merged: Record<string, string> = { ...baseHeaders };
        if (extra && typeof extra === 'object') {
            for (const [key, val] of Object.entries(extra)) {
                if (val !== undefined && val !== null) {
                    merged[key] = String(val);
                }
            }
        }
        return merged;
    };

    const sendRequest = (
        method: string,
        url: string,
        options: {
            query?: Record<string, unknown>;
            json?: Record<string, unknown>;
            body?: string;
            headers?: Record<string, unknown>;
            timeout?: number;
        } = {},
    ) =>
        callRpc('http', 'request', {
            method: method.toUpperCase(),
            url: String(url),
            query: options.query ?? {},
            json: options.json ?? null,
            body: options.body ?? null,
            headers: mergeHeaders(options.headers),
            timeout: options.timeout ?? timeoutSeconds,
        });

    return Object.freeze({
        withHeaders(headers: Record<string, unknown>) {
            return createHttpBuilder(mergeHeaders(headers), timeoutSeconds);
        },
        withToken(token: string, type = 'Bearer') {
            return createHttpBuilder(
                mergeHeaders({ Authorization: `${type} ${token}` }),
                timeoutSeconds,
            );
        },
        timeout(seconds: number) {
            return createHttpBuilder(baseHeaders, Math.max(1, Number(seconds) || 1));
        },
        get(url: string, query: Record<string, unknown> = {}, headers: Record<string, unknown> = {}) {
            return sendRequest('GET', url, { query, headers });
        },
        post(url: string, data: Record<string, unknown> = {}, headers: Record<string, unknown> = {}) {
            return sendRequest('POST', url, { json: data, headers });
        },
        put(url: string, data: Record<string, unknown> = {}, headers: Record<string, unknown> = {}) {
            return sendRequest('PUT', url, { json: data, headers });
        },
        patch(url: string, data: Record<string, unknown> = {}, headers: Record<string, unknown> = {}) {
            return sendRequest('PATCH', url, { json: data, headers });
        },
        delete(url: string, data: Record<string, unknown> = {}, headers: Record<string, unknown> = {}) {
            return sendRequest('DELETE', url, { json: data, headers });
        },
        request(method: string, url: string, options: Record<string, unknown> = {}) {
            return sendRequest(method, url, options as {
                query?: Record<string, unknown>;
                json?: Record<string, unknown>;
                body?: string;
                headers?: Record<string, unknown>;
                timeout?: number;
            });
        },
    });
}

function buildContext(): Record<string, unknown> {
    const frozenEnv = Object.freeze({ ...(payload.env ?? {}) });
    const authUser = payload.auth ? Object.freeze({ ...payload.auth }) : null;

    return Object.freeze({
        env: frozenEnv,
        auth: Object.freeze({
            check: (): boolean => authUser !== null,
            user: (): JsFunctionAuthSnapshot | null => (authUser ? { ...authUser } : null),
            id: (): string | null => (authUser && typeof authUser.id === 'string' ? authUser.id : null),
            email: (): string | null =>
                authUser && typeof authUser.email === 'string' ? authUser.email : null,
            forgotPassword: (
                email: string,
                optionsOrRedirectUrl?:
                    | string
                    | { redirectUrl?: string | null; redirect_url?: string | null }
                    | null,
            ) => {
                const redirectUrl =
                    typeof optionsOrRedirectUrl === 'string'
                        ? optionsOrRedirectUrl
                        : optionsOrRedirectUrl && typeof optionsOrRedirectUrl === 'object'
                          ? (optionsOrRedirectUrl.redirectUrl ??
                            optionsOrRedirectUrl.redirect_url ??
                            null)
                          : null;

                return callRpc('auth', 'forgotPassword', {
                    email: String(email ?? ''),
                    redirect_url: redirectUrl !== null ? String(redirectUrl) : null,
                });
            },
            generatePasswordReset: (
                email: string,
                optionsOrRedirectUrl?:
                    | string
                    | { redirectUrl?: string | null; redirect_url?: string | null }
                    | null,
            ) => {
                const redirectUrl =
                    typeof optionsOrRedirectUrl === 'string'
                        ? optionsOrRedirectUrl
                        : optionsOrRedirectUrl && typeof optionsOrRedirectUrl === 'object'
                          ? (optionsOrRedirectUrl.redirectUrl ??
                            optionsOrRedirectUrl.redirect_url ??
                            null)
                          : null;

                return callRpc('auth', 'generatePasswordReset', {
                    email: String(email ?? ''),
                    redirect_url: redirectUrl !== null ? String(redirectUrl) : null,
                });
            },
            verifyPasswordReset: (params: Record<string, unknown> = {}) => {
                const safeParams = params && typeof params === 'object' ? params : {};

                return callRpc('auth', 'verifyPasswordReset', {
                    email:
                        safeParams.email !== undefined && safeParams.email !== null
                            ? String(safeParams.email)
                            : null,
                    code:
                        safeParams.code !== undefined && safeParams.code !== null
                            ? String(safeParams.code)
                            : null,
                    token:
                        safeParams.token !== undefined && safeParams.token !== null
                            ? String(safeParams.token)
                            : null,
                });
            },
            resetPassword: (params: Record<string, unknown> = {}) => {
                const safeParams = params && typeof params === 'object' ? params : {};
                const rawNewPassword =
                    safeParams.newPassword ?? safeParams.new_password ?? '';
                const rawSignIn =
                    safeParams.signIn !== undefined
                        ? safeParams.signIn
                        : safeParams.sign_in !== undefined
                          ? safeParams.sign_in
                          : true;

                return callRpc('auth', 'resetPassword', {
                    email:
                        safeParams.email !== undefined && safeParams.email !== null
                            ? String(safeParams.email)
                            : null,
                    code:
                        safeParams.code !== undefined && safeParams.code !== null
                            ? String(safeParams.code)
                            : null,
                    token:
                        safeParams.token !== undefined && safeParams.token !== null
                            ? String(safeParams.token)
                            : null,
                    new_password: String(rawNewPassword),
                    sign_in: Boolean(rawSignIn),
                });
            },
        }),
        database: Object.freeze({
            collection: (name: string) => createCollectionBuilder(String(name)),
            listCollections: () => callRpc('database', 'listCollections', {}),
        }),
        storage: Object.freeze({
            upload: (path: string, contents: string, mimeType = 'text/plain') =>
                callRpc('storage', 'upload', {
                    path: String(path),
                    contents: String(contents),
                    mime_type: String(mimeType || 'text/plain'),
                }),
            put: (path: string, contents: string, mimeType = 'text/plain') =>
                callRpc('storage', 'upload', {
                    path: String(path),
                    contents: String(contents),
                    mime_type: String(mimeType || 'text/plain'),
                }),
            list: (folder: string | null = null) =>
                callRpc('storage', 'list', { folder }),
            delete: (fileIdOrPath: string) =>
                callRpc('storage', 'delete', { file_id_or_path: String(fileIdOrPath) }),
            getImageUrl: (fileIdOrPath: string, options: Record<string, unknown> = {}) =>
                callRpc('storage', 'getImageUrl', {
                    file_id_or_path: String(fileIdOrPath),
                    options: options && typeof options === 'object' ? options : {},
                }),
        }),
        mail: Object.freeze({
            send: (options: Record<string, unknown>) =>
                callRpc('mail', 'send', { options: options && typeof options === 'object' ? options : {} }),
            queue: (options: Record<string, unknown>) =>
                callRpc('mail', 'queue', { options: options && typeof options === 'object' ? options : {} }),
        }),
        http: createHttpBuilder(),
        realtime: Object.freeze({
            broadcast: (channel: string, event: string, data: Record<string, unknown> = {}) =>
                callRpc('realtime', 'broadcast', {
                    channel: String(channel),
                    event: String(event),
                    payload: data && typeof data === 'object' ? data : {},
                }),
        }),
        push: Object.freeze({
            send: (options: Record<string, unknown>) =>
                callRpc('push', 'send', { options: options && typeof options === 'object' ? options : {} }),
            sendToToken: (
                token: string,
                title: string,
                body: string,
                data: Record<string, unknown> = {},
            ) =>
                callRpc('push', 'sendToToken', {
                    token: String(token),
                    title: String(title),
                    body: String(body),
                    data: data && typeof data === 'object' ? data : {},
                }),
            sendToTopic: (
                topic: string,
                title: string,
                body: string,
                data: Record<string, unknown> = {},
            ) =>
                callRpc('push', 'sendToTopic', {
                    topic: String(topic),
                    title: String(title),
                    body: String(body),
                    data: data && typeof data === 'object' ? data : {},
                }),
            sendToUser: (
                userId: string,
                title: string,
                body: string,
                data: Record<string, unknown> = {},
            ) =>
                callRpc('push', 'sendToUser', {
                    user_id: String(userId),
                    title: String(title),
                    body: String(body),
                    data: data && typeof data === 'object' ? data : {},
                }),
        }),
    });
}

function normalizeJsonValue(value: unknown): unknown {
    if (value === undefined) {
        return null;
    }
    const serialized = JSON.stringify(value);
    if (serialized === undefined) {
        return null;
    }
    return JSON.parse(serialized) as unknown;
}

async function run(): Promise<void> {
    const safeConsole = Object.freeze({
        log: (...args: unknown[]) => appendStdout('', args),
        info: (...args: unknown[]) => appendStdout('[INFO] ', args),
        warn: (...args: unknown[]) => appendStdout('[WARN] ', args),
        error: (...args: unknown[]) => appendStdout('[ERROR] ', args),
        debug: (...args: unknown[]) => appendStdout('[DEBUG] ', args),
    });

    const activeTimers = new Set<ReturnType<typeof setTimeout>>();

    const sandbox: Record<string, unknown> = {
        console: safeConsole,
        URL,
        URLSearchParams,
        TextEncoder,
        TextDecoder,
        atob,
        btoa,
        structuredClone,
        crypto: Object.freeze({
            randomUUID: () => randomUUID(),
        }),
        setTimeout: (fn: (...args: unknown[]) => void, delay = 0, ...args: unknown[]) => {
            if (typeof fn !== 'function') {
                throw new TypeError('setTimeout callback must be a function.');
            }
            const boundedDelay = Math.max(0, Math.min(Number(delay) || 0, payload.timeoutMs));
            const handle = setTimeout(() => {
                activeTimers.delete(handle);
                fn(...args);
            }, boundedDelay);
            activeTimers.add(handle);
            return handle;
        },
        clearTimeout: (handle: ReturnType<typeof setTimeout>) => {
            activeTimers.delete(handle);
            clearTimeout(handle);
        },
    };

    try {
        const vmContext = vm.createContext(sandbox, {
            name: 'zenbase-js-function',
            codeGeneration: {
                strings: false,
                wasm: false,
            },
        });

        const script = new vm.Script(payload.transformedCode, {
            filename: 'zenbase-function.js',
        });

        const handler = script.runInContext(vmContext, {
            timeout: payload.timeoutMs,
        }) as unknown;

        if (typeof handler !== 'function') {
            port.postMessage({
                type: 'completed',
                status: 500,
                data: null,
                stdout: getStdout(),
                error: 'Le code JavaScript doit exporter par défaut une fonction `(event, context) => ...`.',
            });
            return;
        }

        const context = buildContext();
        const result = await (handler as (ev: Record<string, unknown>, ctx: Record<string, unknown>) => unknown)(
            payload.event ?? {},
            context,
        );

        for (const handle of activeTimers) {
            clearTimeout(handle);
        }
        activeTimers.clear();

        let status = 200;
        let data: unknown = result ?? null;

        if (
            result &&
            typeof result === 'object' &&
            !Array.isArray(result) &&
            'status' in result &&
            'data' in result &&
            typeof (result as { status: unknown }).status === 'number'
        ) {
            const candidateStatus = Math.trunc((result as { status: number }).status);
            status = candidateStatus >= 100 && candidateStatus <= 599 ? candidateStatus : 200;
            data = (result as { data: unknown }).data;
        }

        port.postMessage({
            type: 'completed',
            status,
            data: normalizeJsonValue(data),
            stdout: getStdout(),
            error: null,
        });
    } catch (err) {
        for (const handle of activeTimers) {
            clearTimeout(handle);
        }
        activeTimers.clear();

        const message = err instanceof Error ? err.message : String(err);
        port.postMessage({
            type: 'completed',
            status: 500,
            data: null,
            stdout: getStdout(),
            error: message,
        });
    }
}

void run();
