import { existsSync, readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import type { RealtimeServerConfig } from './types.js';

const MODULE_DIR = dirname(fileURLToPath(import.meta.url));

/**
 * Resolve candidate `.env` file paths in priority order so the server works regardless of
 * the current working directory (`node dist/index.js`, `cd dist && node index.js`, PM2, systemd, etc.).
 */
export function resolveCandidateEnvPaths(
    cwd: string = process.cwd(),
    moduleDir: string = MODULE_DIR,
): string[] {
    const candidates = [
        resolve(moduleDir, '.env'),
        resolve(moduleDir, '..', '.env'),
        resolve(cwd, '.env'),
        resolve(moduleDir, '..', '..', '.env'),
    ];

    return Array.from(new Set(candidates));
}

function loadDotEnvFile(envPath: string, targetEnv: NodeJS.ProcessEnv = process.env): boolean {
    if (!existsSync(envPath)) {
        return false;
    }

    const lines = readFileSync(envPath, 'utf8').split(/\r?\n/);

    for (const rawLine of lines) {
        let line = rawLine.trim();

        if (!line || line.startsWith('#')) {
            continue;
        }

        if (line.startsWith('export ')) {
            line = line.slice(7).trim();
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

        const existing = targetEnv[key];

        if ((existing === undefined || existing.trim() === '') && value !== '') {
            targetEnv[key] = value;
        }
    }

    return true;
}

export function loadDotEnvIfPresent(
    candidatePaths: string[] = resolveCandidateEnvPaths(),
    targetEnv: NodeJS.ProcessEnv = process.env,
): string[] {
    const loadedPaths: string[] = [];

    for (const envPath of candidatePaths) {
        if (loadDotEnvFile(envPath, targetEnv)) {
            loadedPaths.push(envPath);
        }
    }

    return loadedPaths;
}

export function loadConfig(overrides: Partial<RealtimeServerConfig> = {}): RealtimeServerConfig {
    loadDotEnvIfPresent();

    const secret = (overrides.secret ?? process.env.ZENBASE_REALTIME_SECRET ?? '').trim();

    if (!secret) {
        const searched = resolveCandidateEnvPaths().join(', ');
        throw new Error(
            `[Zenbase Realtime] ZENBASE_REALTIME_SECRET is required. Set it in .env or environment variables (searched: ${searched}).`,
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
        jsFunctionsEnabled:
            overrides.jsFunctionsEnabled ??
            (process.env.ZENBASE_JS_FUNCTIONS_ENABLED ?? 'true').toLowerCase() !== 'false',
        jsFunctionsMaxConcurrent:
            overrides.jsFunctionsMaxConcurrent ??
            Math.max(1, Number(process.env.ZENBASE_JS_FUNCTIONS_MAX_CONCURRENT ?? 8)),
        jsFunctionsDefaultTimeoutMs:
            overrides.jsFunctionsDefaultTimeoutMs ??
            Math.max(250, Math.min(30_000, Number(process.env.ZENBASE_JS_FUNCTIONS_DEFAULT_TIMEOUT_MS ?? 5000))),
        jsFunctionsMaxMemoryMb:
            overrides.jsFunctionsMaxMemoryMb ??
            Math.max(16, Math.min(512, Number(process.env.ZENBASE_JS_FUNCTIONS_MAX_MEMORY_MB ?? 64))),
        jsFunctionsMaxCodeBytes:
            overrides.jsFunctionsMaxCodeBytes ??
            Math.max(1024, Number(process.env.ZENBASE_JS_FUNCTIONS_MAX_CODE_BYTES ?? 131_072)),
    };
}
