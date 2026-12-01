import type { IncomingMessage, ServerResponse } from 'node:http';
import { verifyInternalRequest } from '../auth/token.js';
import type { RealtimeHub } from '../core/hub.js';
import {
    JsFunctionsDisabledError,
    TooManyConcurrentFunctionsError,
    type JsFunctionExecutor,
} from '../functions/executor.js';
import { sendWebPushBatch, type WebPushSendFn } from '../push/web-push-sender.js';
import type {
    InternalPublishPayload,
    InternalPushDeliverPayload,
    InternalPushDeliverResult,
    InternalPushDeliveryItem,
    JsFunctionResumePayload,
    JsFunctionStartPayload,
    RealtimeServerConfig,
} from '../types.js';

const MAX_INTERNAL_BODY_BYTES = 1024 * 1024; // 1 MB

function sendJson(res: ServerResponse, statusCode: number, body: unknown): void {
    res.writeHead(statusCode, { 'Content-Type': 'application/json; charset=utf-8' });
    res.end(JSON.stringify(body));
}

function readRawBody(req: IncomingMessage): Promise<string> {
    return new Promise((resolve, reject) => {
        const chunks: Buffer[] = [];
        let totalBytes = 0;

        req.on('data', (chunk: Buffer) => {
            totalBytes += chunk.length;
            if (totalBytes > MAX_INTERNAL_BODY_BYTES) {
                reject(new Error('Request body too large.'));
                req.destroy();
                return;
            }
            chunks.push(chunk);
        });

        req.on('end', () => resolve(Buffer.concat(chunks).toString('utf8')));
        req.on('error', reject);
    });
}

export async function handleInternalRequest(
    req: IncomingMessage,
    res: ServerResponse,
    url: URL,
    hub: RealtimeHub,
    config: RealtimeServerConfig,
    webPushSendFn?: WebPushSendFn,
    jsExecutor?: JsFunctionExecutor,
): Promise<boolean> {
    if (url.pathname === '/health' && req.method === 'GET') {
        const health = hub.getGlobalHealth();
        sendJson(res, 200, {
            ...health,
            ...(jsExecutor ? { js_functions: jsExecutor.getStats() } : {}),
        });
        return true;
    }

    if (url.pathname === '/internal/stats' && req.method === 'GET') {
        const timestamp = req.headers['x-zenbase-timestamp'] as string | undefined;
        const signature = req.headers['x-zenbase-signature'] as string | undefined;
        const rawQuery = url.search.startsWith('?') ? url.search.slice(1) : '';

        if (
            !verifyInternalRequest(
                config.secret,
                timestamp,
                signature,
                rawQuery,
                config.internalTimestampToleranceSeconds,
            )
        ) {
            sendJson(res, 401, { error: 'Invalid internal signature.' });
            return true;
        }

        const appId = url.searchParams.get('app_id');
        if (!appId) {
            sendJson(res, 422, { error: 'Missing app_id query parameter.' });
            return true;
        }

        sendJson(res, 200, hub.getAppStats(appId));
        return true;
    }

    if (url.pathname === '/internal/publish' && req.method === 'POST') {
        let rawBody: string;
        try {
            rawBody = await readRawBody(req);
        } catch (err) {
            sendJson(res, 413, { error: err instanceof Error ? err.message : 'Payload too large.' });
            return true;
        }

        const timestamp = req.headers['x-zenbase-timestamp'] as string | undefined;
        const signature = req.headers['x-zenbase-signature'] as string | undefined;

        if (
            !verifyInternalRequest(
                config.secret,
                timestamp,
                signature,
                rawBody,
                config.internalTimestampToleranceSeconds,
            )
        ) {
            sendJson(res, 401, { error: 'Invalid internal signature.' });
            return true;
        }

        let payload: InternalPublishPayload;
        try {
            payload = JSON.parse(rawBody) as InternalPublishPayload;
        } catch {
            sendJson(res, 400, { error: 'Invalid JSON payload.' });
            return true;
        }

        if (!payload || typeof payload !== 'object' || !payload.app_id) {
            sendJson(res, 422, { error: 'Missing app_id in publish payload.' });
            return true;
        }

        if (payload.kind === 'db') {
            const delivered = hub.publishInternalDbEvent(payload);
            sendJson(res, 200, { ok: true, delivered });
            return true;
        }

        if (payload.kind === 'broadcast') {
            const delivered = hub.publishInternalBroadcast(payload);
            sendJson(res, 200, { ok: true, delivered });
            return true;
        }

        sendJson(res, 422, { error: 'Unsupported publish kind.' });
        return true;
    }

    if (url.pathname === '/internal/push/deliver' && req.method === 'POST') {
        let rawBody: string;
        try {
            rawBody = await readRawBody(req);
        } catch (err) {
            sendJson(res, 413, { error: err instanceof Error ? err.message : 'Payload too large.' });
            return true;
        }

        const timestamp = req.headers['x-zenbase-timestamp'] as string | undefined;
        const signature = req.headers['x-zenbase-signature'] as string | undefined;

        if (
            !verifyInternalRequest(
                config.secret,
                timestamp,
                signature,
                rawBody,
                config.internalTimestampToleranceSeconds,
            )
        ) {
            sendJson(res, 401, { error: 'Invalid internal signature.' });
            return true;
        }

        let payload: InternalPushDeliverPayload;
        try {
            payload = JSON.parse(rawBody) as InternalPushDeliverPayload;
        } catch {
            sendJson(res, 400, { error: 'Invalid JSON payload.' });
            return true;
        }

        if (!payload || typeof payload !== 'object' || !payload.app_id || !Array.isArray(payload.items)) {
            sendJson(res, 422, { error: 'Missing app_id or items array.' });
            return true;
        }

        const deliveredLiveIds: string[] = [];
        const offlineIds: string[] = [];
        const webPushQueue: InternalPushDeliveryItem[] = [];

        for (const item of payload.items) {
            // Try instant WS/SSE push first (even for web clients currently open on the page)
            const liveDelivered = hub.deliverLivePush(payload.app_id, item);

            if (item.platform === 'web' && item.subscription) {
                // Also dispatch OS/Browser Web Push so background tabs & closed browsers wake up
                webPushQueue.push(item);
                if (liveDelivered) {
                    deliveredLiveIds.push(item.message_id);
                }
            } else if (liveDelivered) {
                deliveredLiveIds.push(item.message_id);
            } else {
                offlineIds.push(item.message_id);
            }
        }

        const webPushReport = await sendWebPushBatch(
            webPushQueue,
            payload.vapid,
            webPushSendFn,
        );

        const result: InternalPushDeliverResult = {
            ok: true,
            delivered_live_ids: deliveredLiveIds,
            webpush_sent_ids: webPushReport.sentIds,
            offline_ids: offlineIds,
            gone_tokens: webPushReport.goneTokens,
            failed: webPushReport.failed,
        };

        sendJson(res, 200, result);
        return true;
    }

    if (url.pathname === '/internal/functions/start' && req.method === 'POST') {
        if (!jsExecutor) {
            sendJson(res, 503, { error: 'JavaScript functions executor is not initialized.' });
            return true;
        }

        let rawBody: string;
        try {
            rawBody = await readRawBody(req);
        } catch (err) {
            sendJson(res, 413, { error: err instanceof Error ? err.message : 'Payload too large.' });
            return true;
        }

        const timestamp = req.headers['x-zenbase-timestamp'] as string | undefined;
        const signature = req.headers['x-zenbase-signature'] as string | undefined;

        if (
            !verifyInternalRequest(
                config.secret,
                timestamp,
                signature,
                rawBody,
                config.internalTimestampToleranceSeconds,
            )
        ) {
            sendJson(res, 401, { error: 'Invalid internal signature.' });
            return true;
        }

        let payload: JsFunctionStartPayload;
        try {
            payload = JSON.parse(rawBody) as JsFunctionStartPayload;
        } catch {
            sendJson(res, 400, { error: 'Invalid JSON payload.' });
            return true;
        }

        if (!payload || typeof payload !== 'object' || typeof payload.code !== 'string') {
            sendJson(res, 422, { error: 'Missing code in function start payload.' });
            return true;
        }

        try {
            const step = await jsExecutor.start(payload);
            sendJson(res, 200, step);
        } catch (err) {
            if (err instanceof TooManyConcurrentFunctionsError) {
                sendJson(res, 429, { error: err.message });
                return true;
            }
            if (err instanceof JsFunctionsDisabledError) {
                sendJson(res, 503, { error: err.message });
                return true;
            }
            sendJson(res, 500, {
                error: err instanceof Error ? err.message : 'Failed to execute JavaScript function.',
            });
        }
        return true;
    }

    if (url.pathname === '/internal/functions/resume' && req.method === 'POST') {
        if (!jsExecutor) {
            sendJson(res, 503, { error: 'JavaScript functions executor is not initialized.' });
            return true;
        }

        let rawBody: string;
        try {
            rawBody = await readRawBody(req);
        } catch (err) {
            sendJson(res, 413, { error: err instanceof Error ? err.message : 'Payload too large.' });
            return true;
        }

        const timestamp = req.headers['x-zenbase-timestamp'] as string | undefined;
        const signature = req.headers['x-zenbase-signature'] as string | undefined;

        if (
            !verifyInternalRequest(
                config.secret,
                timestamp,
                signature,
                rawBody,
                config.internalTimestampToleranceSeconds,
            )
        ) {
            sendJson(res, 401, { error: 'Invalid internal signature.' });
            return true;
        }

        let payload: JsFunctionResumePayload;
        try {
            payload = JSON.parse(rawBody) as JsFunctionResumePayload;
        } catch {
            sendJson(res, 400, { error: 'Invalid JSON payload.' });
            return true;
        }

        if (
            !payload ||
            typeof payload !== 'object' ||
            typeof payload.session_id !== 'string' ||
            !Array.isArray(payload.results)
        ) {
            sendJson(res, 422, { error: 'Missing session_id or results array.' });
            return true;
        }

        const step = await jsExecutor.resume(payload);
        if (!step) {
            sendJson(res, 404, { error: 'Function execution session not found or expired.' });
            return true;
        }

        sendJson(res, 200, step);
        return true;
    }

    return false;
}
