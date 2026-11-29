import { loadConfig } from './config.js';
import { createRealtimeServer } from './server.js';

const config = loadConfig();
const instance = createRealtimeServer(config);

instance
    .listen()
    .then(({ host, port }) => {
        console.log(`[Zenbase Realtime] Listening on http://${host}:${port} (WS: /ws, SSE: /sse, Health: /health)`);
    })
    .catch((err) => {
        console.error('[Zenbase Realtime] Failed to start:', err);
        process.exit(1);
    });

const shutdown = async (signal: string): Promise<void> => {
    console.log(`[Zenbase Realtime] Received ${signal}, shutting down gracefully...`);
    await instance.close();
    process.exit(0);
};

process.on('SIGINT', () => void shutdown('SIGINT'));
process.on('SIGTERM', () => void shutdown('SIGTERM'));
