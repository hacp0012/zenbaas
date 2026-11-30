import assert from 'node:assert/strict';
import { mkdtempSync, mkdirSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import test from 'node:test';
import { loadDotEnvIfPresent, resolveCandidateEnvPaths } from '../src/config.js';

test('loads realtime/.env and falls back to parent Laravel .env regardless of cwd', () => {
    const rootDir = mkdtempSync(join(tmpdir(), 'zenbase-rt-env-'));

    try {
        const realtimeDir = join(rootDir, 'realtime');
        const distDir = join(realtimeDir, 'dist');
        const unrelatedCwd = join(rootDir, 'other-cwd');

        mkdirSync(distDir, { recursive: true });
        mkdirSync(unrelatedCwd, { recursive: true });

        // Parent Laravel .env holds the shared secret and a fallback port
        writeFileSync(
            join(rootDir, '.env'),
            'ZENBASE_REALTIME_SECRET=from-laravel-root\nPORT=7000\n',
            'utf8',
        );

        // realtime/.env overrides PORT while leaving secret to fallback (or empty placeholder)
        writeFileSync(
            join(realtimeDir, '.env'),
            'PORT=6002\nZENBASE_REALTIME_SECRET=\nHOST=127.0.0.1\n',
            'utf8',
        );

        const targetEnv: NodeJS.ProcessEnv = {};
        const candidates = resolveCandidateEnvPaths(unrelatedCwd, distDir);
        const loaded = loadDotEnvIfPresent(candidates, targetEnv);

        assert.equal(loaded.length, 2);
        assert.equal(targetEnv.PORT, '6002');
        assert.equal(targetEnv.HOST, '127.0.0.1');
        assert.equal(targetEnv.ZENBASE_REALTIME_SECRET, 'from-laravel-root');
    } finally {
        rmSync(rootDir, { recursive: true, force: true });
    }
});

test('system environment variables take precedence over all .env files', () => {
    const rootDir = mkdtempSync(join(tmpdir(), 'zenbase-rt-env-sys-'));

    try {
        const realtimeDir = join(rootDir, 'realtime');
        const distDir = join(realtimeDir, 'dist');

        mkdirSync(distDir, { recursive: true });
        writeFileSync(
            join(realtimeDir, '.env'),
            'export ZENBASE_REALTIME_SECRET=from-dotenv\nPORT=6002\n',
            'utf8',
        );

        const targetEnv: NodeJS.ProcessEnv = {
            ZENBASE_REALTIME_SECRET: 'from-system-env',
        };

        const candidates = resolveCandidateEnvPaths(distDir, distDir);
        loadDotEnvIfPresent(candidates, targetEnv);

        assert.equal(targetEnv.ZENBASE_REALTIME_SECRET, 'from-system-env');
        assert.equal(targetEnv.PORT, '6002');
    } finally {
        rmSync(rootDir, { recursive: true, force: true });
    }
});
