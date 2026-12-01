import { createServer, type Server } from 'node:http';
import type { AddressInfo } from 'node:net';
import { RealtimeHub } from './core/hub.js';
import { JsFunctionExecutor } from './functions/executor.js';
import type { WebPushSendFn } from './push/web-push-sender.js';
import { handleInternalRequest } from './transports/internal-api.js';
import { handleSseRequest } from './transports/sse-handler.js';
import { attachWebSocketTransport } from './transports/ws-handler.js';
import type { RealtimeServerConfig } from './types.js';

export interface RealtimeServerOptions {
    webPushSendFn?: WebPushSendFn;
}

export interface RealtimeServerInstance {
    server: Server;
    hub: RealtimeHub;
    jsExecutor: JsFunctionExecutor;
    listen: () => Promise<{ host: string; port: number }>;
    close: () => Promise<void>;
}

export function createRealtimeServer(
    config: RealtimeServerConfig,
    options: RealtimeServerOptions = {},
): RealtimeServerInstance {
    const hub = new RealtimeHub(config.maxChannelsPerConnection);
    const jsExecutor = new JsFunctionExecutor(config);
    const wsTransport = attachWebSocketTransport(hub, config);

    const server = createServer((req, res) => {
        const url = new URL(req.url ?? '/', `http://${req.headers.host ?? 'localhost'}`);

        if (url.pathname === '/sse') {
            handleSseRequest(req, res, url, hub, config);
            return;
        }

        void handleInternalRequest(req, res, url, hub, config, options.webPushSendFn, jsExecutor)
            .then((handled) => {
                if (!handled && !res.writableEnded) {
                    res.writeHead(404, { 'Content-Type': 'application/json; charset=utf-8' });
                    res.end(
                        JSON.stringify({
                            service: 'zenbase-realtime',
                            error: 'Route not found. Available endpoints: /ws, /sse, /health',
                        }),
                    );
                }
            })
            .catch(() => {
                if (!res.writableEnded) {
                    res.writeHead(500, { 'Content-Type': 'application/json; charset=utf-8' });
                    res.end(JSON.stringify({ error: 'Internal server error.' }));
                }
            });
    });

    server.on('upgrade', wsTransport.handleUpgrade);

    const listen = (): Promise<{ host: string; port: number }> =>
        new Promise((resolve, reject) => {
            server.once('error', reject);
            server.listen(config.port, config.host, () => {
                server.off('error', reject);
                const addr = server.address() as AddressInfo;
                resolve({ host: addr.address, port: addr.port });
            });
        });

    const close = async (): Promise<void> => {
        await jsExecutor.close();
        await wsTransport.close();
        server.closeAllConnections();
        await new Promise<void>((resolve) => server.close(() => resolve()));
    };

    return { server, hub, jsExecutor, listen, close };
}
