import type { IncomingMessage } from 'node:http';
import type { Duplex } from 'node:stream';
import { WebSocket, WebSocketServer } from 'ws';
import { isOriginAllowed, verifyClientToken } from '../auth/token.js';
import type { RealtimeClient, RealtimeHub } from '../core/hub.js';
import { SlidingWindowRateLimiter } from '../core/rate-limiter.js';
import type { ClientMessage, RealtimeServerConfig } from '../types.js';

interface ManagedSocket extends WebSocket {
    isAlive?: boolean;
}

function rejectUpgrade(socket: Duplex, statusCode: number, message: string): void {
    const body = JSON.stringify({ error: message });
    socket.write(
        `HTTP/1.1 ${statusCode} ${statusCode === 401 ? 'Unauthorized' : statusCode === 403 ? 'Forbidden' : 'Too Many Requests'}\r\n` +
            'Content-Type: application/json\r\n' +
            `Content-Length: ${Buffer.byteLength(body)}\r\n` +
            'Connection: close\r\n\r\n' +
            body,
    );
    socket.destroy();
}

export function attachWebSocketTransport(
    hub: RealtimeHub,
    config: RealtimeServerConfig,
): {
    wss: WebSocketServer;
    handleUpgrade: (req: IncomingMessage, socket: Duplex, head: Buffer) => void;
    close: () => Promise<void>;
} {
    const wss = new WebSocketServer({ noServer: true, maxPayload: 512 * 1024 });

    const heartbeatTimer = setInterval(() => {
        for (const ws of wss.clients) {
            const managed = ws as ManagedSocket;
            if (managed.isAlive === false) {
                managed.terminate();
                continue;
            }
            managed.isAlive = false;
            managed.ping();
        }
    }, config.heartbeatIntervalMs);
    heartbeatTimer.unref();

    const handleUpgrade = (req: IncomingMessage, socket: Duplex, head: Buffer): void => {
        const parsedUrl = new URL(req.url ?? '/', `http://${req.headers.host ?? 'localhost'}`);

        if (parsedUrl.pathname !== '/ws') {
            rejectUpgrade(socket, 404, 'WebSocket endpoint is /ws.');
            return;
        }

        const token =
            parsedUrl.searchParams.get('token') ??
            (req.headers.authorization?.startsWith('Bearer ')
                ? req.headers.authorization.slice(7).trim()
                : '');

        let claims;
        try {
            claims = verifyClientToken(token, config.secret);
        } catch (err) {
            rejectUpgrade(socket, 401, err instanceof Error ? err.message : 'Invalid token.');
            return;
        }

        const origin = typeof req.headers.origin === 'string' ? req.headers.origin : undefined;

        if (!isOriginAllowed(origin, claims)) {
            rejectUpgrade(socket, 403, `Origin [${origin}] is not allowed for this application.`);
            return;
        }

        wss.handleUpgrade(req, socket, head, (ws) => {
            const managed = ws as ManagedSocket;
            managed.isAlive = true;

            const connectionId = hub.createConnectionId();
            const rateLimiter = new SlidingWindowRateLimiter(config.maxMessagesPerSecond);

            const client: RealtimeClient = {
                id: connectionId,
                transport: 'ws',
                claims,
                subscriptions: new Map(),
                sendJson(payload: Record<string, unknown>): void {
                    if (managed.readyState === WebSocket.OPEN) {
                        managed.send(JSON.stringify(payload));
                    }
                },
                close(code = 1000, reason = ''): void {
                    if (
                        managed.readyState === WebSocket.OPEN ||
                        managed.readyState === WebSocket.CONNECTING
                    ) {
                        managed.close(code, reason);
                    }
                },
            };

            const registration = hub.registerClient(client);

            if (!registration.ok) {
                client.sendJson({
                    type: 'error',
                    code: 'MAX_CONNECTIONS',
                    message: registration.reason,
                });
                managed.close(4008, registration.reason);
                return;
            }

            client.sendJson({
                type: 'connected',
                connection_id: connectionId,
                app_id: claims.app_id,
                server_time: new Date().toISOString(),
            });

            managed.on('pong', () => {
                managed.isAlive = true;
            });

            managed.on('message', (rawData) => {
                if (!rateLimiter.allow()) {
                    client.sendJson({
                        type: 'error',
                        code: 'RATE_LIMITED',
                        message: 'Message rate limit exceeded.',
                    });
                    return;
                }

                let message: ClientMessage;
                try {
                    message = JSON.parse(rawData.toString('utf8')) as ClientMessage;
                } catch {
                    client.sendJson({
                        type: 'error',
                        code: 'INVALID_JSON',
                        message: 'Message must be valid JSON.',
                    });
                    return;
                }

                handleClientMessage(hub, client, message);
            });

            managed.on('close', () => {
                hub.unregisterClient(connectionId);
            });

            managed.on('error', () => {
                hub.unregisterClient(connectionId);
            });
        });
    };

    const close = (): Promise<void> => {
        clearInterval(heartbeatTimer);

        return new Promise((resolve) => {
            for (const ws of wss.clients) {
                ws.close(1001, 'Server shutting down');
            }
            wss.close(() => resolve());
        });
    };

    return { wss, handleUpgrade, close };
}

function handleClientMessage(
    hub: RealtimeHub,
    client: RealtimeClient,
    message: ClientMessage,
): void {
    try {
        switch (message.type) {
            case 'ping': {
                client.sendJson({
                    type: 'pong',
                    server_time: new Date().toISOString(),
                });
                break;
            }
            case 'subscribe': {
                if (!message.channel) {
                    throw new Error('Missing channel name.');
                }
                const parsed = hub.subscribe(client, message.channel, {
                    recordId: message.record_id ?? null,
                    filters: message.filters,
                    state: message.state,
                });
                client.sendJson({
                    type: 'subscribed',
                    channel: parsed.raw,
                });
                break;
            }
            case 'unsubscribe': {
                if (!message.channel) {
                    throw new Error('Missing channel name.');
                }
                hub.unsubscribe(client, message.channel);
                client.sendJson({
                    type: 'unsubscribed',
                    channel: message.channel,
                });
                break;
            }
            case 'presence.track': {
                if (!message.channel) {
                    throw new Error('Missing presence channel name.');
                }
                const sub = client.subscriptions.get(message.channel.trim());
                if (!sub || sub.parsed.kind !== 'presence') {
                    throw new Error(`Not subscribed to presence channel [${message.channel}].`);
                }
                hub.trackPresence(
                    client,
                    sub.parsed,
                    message.state && typeof message.state === 'object' ? message.state : {},
                );
                break;
            }
            case 'presence.untrack': {
                if (!message.channel) {
                    throw new Error('Missing presence channel name.');
                }
                hub.untrackPresence(client, message.channel);
                break;
            }
            case 'broadcast': {
                if (!message.channel || !message.event) {
                    throw new Error('Broadcast requires both channel and event.');
                }
                hub.relayClientBroadcast(
                    client,
                    message.channel,
                    message.event,
                    message.payload,
                    Boolean(message.self),
                );
                break;
            }
            default: {
                client.sendJson({
                    type: 'error',
                    code: 'UNKNOWN_MESSAGE_TYPE',
                    message: `Unsupported message type [${String((message as { type?: unknown }).type)}].`,
                });
            }
        }
    } catch (err) {
        client.sendJson({
            type: 'error',
            code: 'ACTION_FAILED',
            channel: message.channel,
            message: err instanceof Error ? err.message : 'Action failed.',
        });
    }
}
