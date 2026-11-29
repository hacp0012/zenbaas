import webpush from 'web-push';
import type {
    InternalPushDeliveryItem,
    VapidCredentialsInput,
    WebPushSubscriptionInput,
} from '../types.js';

export type WebPushSendFn = (
    subscription: WebPushSubscriptionInput,
    payload: string,
    options: {
        TTL: number;
        urgency: 'normal' | 'high';
        vapidDetails: {
            subject: string;
            publicKey: string;
            privateKey: string;
        };
    },
) => Promise<void>;

const defaultSendFn: WebPushSendFn = async (subscription, payload, options) => {
    await webpush.sendNotification(subscription, payload, options);
};

export interface WebPushBatchResult {
    sentIds: string[];
    goneTokens: string[];
    failed: Record<string, string>;
}

export async function sendWebPushBatch(
    items: InternalPushDeliveryItem[],
    vapid: VapidCredentialsInput | null,
    sendFn: WebPushSendFn = defaultSendFn,
    concurrency: number = 20,
): Promise<WebPushBatchResult> {
    const result: WebPushBatchResult = {
        sentIds: [],
        goneTokens: [],
        failed: {},
    };

    if (items.length === 0) {
        return result;
    }

    if (!vapid || !vapid.public_key || !vapid.private_key) {
        for (const item of items) {
            result.failed[item.message_id] = 'VAPID keys are not configured for this application.';
        }
        return result;
    }

    const queue = [...items];
    const workerCount = Math.min(Math.max(1, concurrency), queue.length);

    const worker = async (): Promise<void> => {
        while (queue.length > 0) {
            const item = queue.shift();
            if (!item) {
                return;
            }

            if (
                !item.subscription ||
                !item.subscription.endpoint ||
                !item.subscription.keys?.p256dh ||
                !item.subscription.keys?.auth
            ) {
                result.failed[item.message_id] = 'Invalid Web Push subscription.';
                continue;
            }

            const serializedPayload = JSON.stringify({
                id: item.message_id,
                seq: item.seq,
                notification: item.notification,
                data: item.data,
                timestamp: item.timestamp,
            });

            try {
                await sendFn(item.subscription, serializedPayload, {
                    TTL: Math.max(60, Math.min(2419200, item.ttl || 86400)),
                    urgency: item.priority === 'high' ? 'high' : 'normal',
                    vapidDetails: {
                        subject: vapid.subject || 'mailto:push@zenbase.local',
                        publicKey: vapid.public_key,
                        privateKey: vapid.private_key,
                    },
                });
                result.sentIds.push(item.message_id);
            } catch (err) {
                const statusCode =
                    typeof err === 'object' && err !== null && 'statusCode' in err
                        ? Number((err as { statusCode?: unknown }).statusCode)
                        : 0;
                const message = err instanceof Error ? err.message : 'Web Push delivery failed.';

                if (statusCode === 404 || statusCode === 410) {
                    if (!result.goneTokens.includes(item.device_token)) {
                        result.goneTokens.push(item.device_token);
                    }
                    result.failed[item.message_id] = `Subscription expired (HTTP ${statusCode}).`;
                } else {
                    result.failed[item.message_id] = message;
                }
            }
        }
    };

    await Promise.all(Array.from({ length: workerCount }, () => worker()));

    return result;
}
