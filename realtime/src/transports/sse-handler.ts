import type { IncomingMessage, ServerResponse } from 'node:http';
import { isOriginAllowed, verifyClientToken } from '../auth/token.js';
import type { RealtimeClient, RealtimeHub } from '../core/hub.js';
import type { RealtimeServerConfig, SubscriptionFilter } from '../types.js';

function writeJsonError(
    res: ServerResponse,
    statusCode: number,
    message: string,
    origin?: string,
): void {
    const headers: Record<string, string> = {
        'Content-Type': 'application/json; charset=utf-8',
    };
    if (origin) {
        headers['Access-Control-Allow-Origin'] = origin;
    }
    res.writeHead(statusCode, headers);
    res.end(JSON.stringify({ data: null, error: message }));
}

export function handleSseRequest(
    req: IncomingMessage,
    res: ServerResponse,
    url: URL,
    hub: RealtimeHub,
    config: RealtimeServerConfig,
): void {
    const origin = typeof req.headers.origin === 'string' ? req.headers.origin : undefined;

    if (req.method === 'OPTIONS') {
        res.writeHead(204, {
            'Access-Control-Allow-Origin': origin ?? '*',
            'Access-Control-Allow-Methods': 'GET, OPTIONS',
            'Access-Control-Allow-Headers': 'Authorization, Content-Type, Accept, Last-Event-ID',
            'Access-Control-Max-Age': '86400',
        });
        res.end();
        return;
    }

    const token =
        url.searchParams.get('token') ??
        (req.headers.authorization?.startsWith('Bearer ')
            ? req.headers.authorization.slice(7).trim()
            : '');

    let claims;
    try {
        claims = verifyClientToken(token, config.secret);
    } catch (err) {
        writeJsonError(res, 401, err instanceof Error ? err.message : 'Invalid token.', origin);
        return;
    }

    if (!isOriginAllowed(origin, claims)) {
        writeJsonError(
            res,
            403,
            `Origin [${origin}] is not allowed for this application.`,
            origin,
        );
        return;
    }

    const rawChannels = (url.searchParams.get('channels') ?? '')
        .split(',')
        .map((c) => c.trim())
        .filter(Boolean);

    if (rawChannels.length === 0) {
        writeJsonError(
            res,
            422,
            'Query parameter `channels` is required (e.g. ?channels=db:todos).',
            origin,
        );
        return;
    }

    let filters: SubscriptionFilter[] = [];
    const rawFilters = url.searchParams.get('filters');

    if (rawFilters) {
        try {
            const parsed = JSON.parse(rawFilters) as unknown;
            if (Array.isArray(parsed)) {
                filters = parsed as SubscriptionFilter[];
            }
        } catch {
            writeJsonError(res, 422, 'Query parameter `filters` must be a valid JSON array.', origin);
            return;
        }
    }

    // Validate all requested channels before opening the stream
    try {
        for (const ch of rawChannels) {
            hub.parseAndAuthorizeChannel(ch, claims, 'sse');
        }
    } catch (err) {
        writeJsonError(res, 403, err instanceof Error ? err.message : 'Channel unauthorized.', origin);
        return;
    }

    const connectionId = hub.createConnectionId();

    const client: RealtimeClient = {
        id: connectionId,
        transport: 'sse',
        claims,
        subscriptions: new Map(),
        sendJson(payload: Record<string, unknown>, sseEventName?: string): void {
            if (res.writableEnded) {
                return;
            }
            const eventName = sseEventName ?? String(payload.type ?? 'message');
            res.write(`event: ${eventName}\ndata: ${JSON.stringify(payload)}\n\n`);
        },
        close(): void {
            if (!res.writableEnded) {
                res.end();
            }
        },
    };

    const registration = hub.registerClient(client);

    if (!registration.ok) {
        writeJsonError(res, 429, registration.reason, origin);
        return;
    }

    const sseHeaders: Record<string, string> = {
        'Content-Type': 'text/event-stream; charset=utf-8',
        'Cache-Control': 'no-cache, no-transform',
        Connection: 'keep-alive',
        'X-Accel-Buffering': 'no',
    };

    if (origin) {
        sseHeaders['Access-Control-Allow-Origin'] = origin;
    }

    res.writeHead(200, sseHeaders);
    res.write('retry: 3000\n\n');

    const subscribedChannels: string[] = [];

    for (const ch of rawChannels) {
        const parsed = hub.subscribe(client, ch, { filters });
        subscribedChannels.push(parsed.raw);
    }

    client.sendJson(
        {
            type: 'connected',
            connection_id: connectionId,
            app_id: claims.app_id,
            channels: subscribedChannels,
            server_time: new Date().toISOString(),
        },
        'connected',
    );

    const keepalive = setInterval(() => {
        if (!res.writableEnded) {
            res.write(': keepalive\n\n');
        }
    }, config.sseKeepaliveIntervalMs);
    keepalive.unref();

    const cleanup = (): void => {
        clearInterval(keepalive);
        hub.unregisterClient(connectionId);
    };

    req.on('close', cleanup);
    req.on('error', cleanup);
}
