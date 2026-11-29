import { existsSync, readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import type { RealtimeServerConfig } from './types.js';

function loadDotEnvIfPresent(): void {
    const envPath = resolve(process.cwd(), '.env');

    if (!existsSync(envPath)) {
        return;
    }

    const lines = readFileSync(envPath, 'utf8').split(/\r?\n/);

    for (const rawLine of lines) {
        const line = rawLine.trim();

        if (!line || line.startsWith('#')) {
            continue;
        }

        const separatorIdx = line.indexOf('=');

        if (separatorIdx <= 0) {
            continue;
        }

        const key = line.slice(0, separatorIdx).trim();
        let value = line.slice(separatorIdx + 1).trim();

        if (
            (value.startsWith('"') && value.endsWith('"')) ||
            (value.startsWith("'") && value.endsWith("'"))
        ) {
            value = value.slice(1, -1);
        }

        if (!(key in process.env)) {
            process.env[key] = value;
        }
    }
}

export function loadConfig(overrides: Partial<RealtimeServerConfig> = {}): RealtimeServerConfig {
    loadDotEnvIfPresent();

    const secret = (overrides.secret ?? process.env.ZENBASE_REALTIME_SECRET ?? '').trim();

    if (!secret) {
        throw new Error(
            '[Zenbase Realtime] ZENBASE_REALTIME_SECRET is required. Set it in .env or environment variables.',
        );
    }

    return {
        port: overrides.port ?? Number(process.env.PORT ?? 6002),
        host: overrides.host ?? process.env.HOST ?? '0.0.0.0',
        secret,
        heartbeatIntervalMs:
            overrides.heartbeatIntervalMs ?? Number(process.env.HEARTBEAT_INTERVAL_MS ?? 30_000),
        sseKeepaliveIntervalMs:
            overrides.sseKeepaliveIntervalMs ?? Number(process.env.SSE_KEEPALIVE_INTERVAL_MS ?? 25_000),
        maxChannelsPerConnection:
            overrides.maxChannelsPerConnection ?? Number(process.env.MAX_CHANNELS_PER_CONNECTION ?? 50),
        maxMessagesPerSecond:
            overrides.maxMessagesPerSecond ?? Number(process.env.MAX_MESSAGES_PER_SECOND ?? 30),
        internalTimestampToleranceSeconds:
            overrides.internalTimestampToleranceSeconds ??
            Number(process.env.INTERNAL_TIMESTAMP_TOLERANCE_SECONDS ?? 60),
    };
}
