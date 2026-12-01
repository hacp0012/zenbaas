import { router } from '@inertiajs/react';
import { useCallback, useEffect, useRef, useState } from 'react';

export type LiveSyncStatus =
    | 'off'
    | 'connecting'
    | 'live'
    | 'polling'
    | 'offline';

export type LiveBroadcastEvent = {
    type?: string;
    channel?: string;
    event?: string;
    payload?: Record<string, unknown>;
    timestamp?: string;
};

export type UseLiveSyncOptions = {
    enabled: boolean;
    tokenUrl: string;
    channels: string[];
    onlyProps: string[];
    throttleMs?: number;
    fallbackPollMs?: number;
    onEvent?: (message: LiveBroadcastEvent) => void;
};

export type UseLiveSyncState = {
    status: LiveSyncStatus;
    lastUpdatedAt: Date | null;
    eventsReceived: number;
    isReloading: boolean;
};

function getXsrfToken(): string {
    if (typeof document === 'undefined') {
        return '';
    }

    const match = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]*)/);

    return match ? decodeURIComponent(match[1]) : '';
}

/**
 * Connects a Zenbase Dashboard view to its isolated Realtime WebSocket namespace,
 * triggers throttled partial Inertia reloads, pauses automatically when the tab is hidden,
 * and degrades gracefully to soft polling or manual refresh if Realtime is offline.
 */
export function useLiveSync({
    enabled,
    tokenUrl,
    channels,
    onlyProps,
    throttleMs = 800,
    fallbackPollMs,
    onEvent,
}: UseLiveSyncOptions): UseLiveSyncState {
    const [status, setStatus] = useState<LiveSyncStatus>(
        enabled ? 'connecting' : 'off',
    );
    const [lastUpdatedAt, setLastUpdatedAt] = useState<Date | null>(null);
    const [eventsReceived, setEventsReceived] = useState(0);
    const [isReloading, setIsReloading] = useState(false);

    const channelsKey = channels.join(',');
    const onlyPropsKey = onlyProps.join(',');

    const onEventRef = useRef(onEvent);
    useEffect(() => {
        onEventRef.current = onEvent;
    }, [onEvent]);

    const onlyPropsRef = useRef(onlyProps);
    useEffect(() => {
        onlyPropsRef.current = onlyProps;
    }, [onlyProps, onlyPropsKey]);

    const reloadingRef = useRef(false);
    const pendingHiddenReloadRef = useRef(false);
    const lastReloadAtRef = useRef(0);
    const throttleTimerRef = useRef<ReturnType<typeof setTimeout> | null>(null);

    const triggerPartialReload = useCallback(() => {
        if (typeof document !== 'undefined' && document.hidden) {
            pendingHiddenReloadRef.current = true;
            return;
        }

        const now = Date.now();
        const elapsed = now - lastReloadAtRef.current;

        const execute = () => {
            if (reloadingRef.current) {
                return;
            }

            reloadingRef.current = true;
            lastReloadAtRef.current = Date.now();
            setIsReloading(true);

            router.reload({
                only: onlyPropsRef.current,
                onFinish: () => {
                    reloadingRef.current = false;
                    setIsReloading(false);
                    setLastUpdatedAt(new Date());
                },
            });
        };

        if (elapsed >= throttleMs) {
            if (throttleTimerRef.current) {
                clearTimeout(throttleTimerRef.current);
                throttleTimerRef.current = null;
            }
            execute();
            return;
        }

        if (!throttleTimerRef.current) {
            const waitMs = Math.max(50, throttleMs - elapsed);
            throttleTimerRef.current = setTimeout(() => {
                throttleTimerRef.current = null;
                execute();
            }, waitMs);
        }
    }, [throttleMs]);

    useEffect(() => {
        if (!enabled) {
            if (throttleTimerRef.current) {
                clearTimeout(throttleTimerRef.current);
                throttleTimerRef.current = null;
            }
            pendingHiddenReloadRef.current = false;
            return;
        }

        let disposed = false;
        let ws: WebSocket | null = null;
        let reconnectTimer: ReturnType<typeof setTimeout> | null = null;
        let pollTimer: ReturnType<typeof setInterval> | null = null;
        let reconnectAttempt = 0;

        const targetChannels = channelsKey
            .split(',')
            .map((c) => c.trim())
            .filter(Boolean);

        const clearTimers = () => {
            if (reconnectTimer) {
                clearTimeout(reconnectTimer);
                reconnectTimer = null;
            }
            if (pollTimer) {
                clearInterval(pollTimer);
                pollTimer = null;
            }
        };

        const startFallbackPolling = () => {
            if (!fallbackPollMs || fallbackPollMs < 3000 || pollTimer) {
                if (!fallbackPollMs) {
                    setStatus('offline');
                }
                return;
            }

            setStatus('polling');
            pollTimer = setInterval(() => {
                if (!disposed && !document.hidden) {
                    triggerPartialReload();
                }
            }, fallbackPollMs);
        };

        const scheduleReconnect = () => {
            if (disposed) {
                return;
            }

            const delays = [1500, 3000, 6000, 15000];
            const delay = delays[Math.min(reconnectAttempt, delays.length - 1)];
            reconnectAttempt += 1;

            if (reconnectAttempt >= 2) {
                startFallbackPolling();
            }

            reconnectTimer = setTimeout(() => {
                if (!disposed && !document.hidden) {
                    void connectWebSocket();
                }
            }, delay);
        };

        const connectWebSocket = async () => {
            if (disposed || typeof WebSocket === 'undefined') {
                startFallbackPolling();
                return;
            }

            setStatus((prev) =>
                prev === 'polling' ? 'polling' : 'connecting',
            );

            try {
                const response = await fetch(tokenUrl, {
                    method: 'POST',
                    headers: {
                        Accept: 'application/json',
                        'Content-Type': 'application/json',
                        'X-XSRF-TOKEN': getXsrfToken(),
                    },
                    credentials: 'same-origin',
                });

                if (disposed) {
                    return;
                }

                if (!response.ok) {
                    startFallbackPolling();
                    return;
                }

                const json = (await response.json()) as {
                    data?: {
                        token?: string;
                        ws_url?: string;
                    } | null;
                };

                const token = json.data?.token;
                const wsUrl = json.data?.ws_url;

                if (!token || !wsUrl) {
                    startFallbackPolling();
                    return;
                }

                const socket = new WebSocket(
                    `${wsUrl}?token=${encodeURIComponent(token)}`,
                );
                ws = socket;

                socket.onopen = () => {
                    if (disposed) {
                        socket.close(1000, 'Disposed');
                        return;
                    }

                    reconnectAttempt = 0;
                    if (pollTimer) {
                        clearInterval(pollTimer);
                        pollTimer = null;
                    }
                    setStatus('live');

                    for (const channel of targetChannels) {
                        socket.send(
                            JSON.stringify({
                                type: 'subscribe',
                                channel,
                            }),
                        );
                    }
                };

                socket.onmessage = (msgEvent) => {
                    if (disposed) {
                        return;
                    }

                    try {
                        const parsed = JSON.parse(
                            String(msgEvent.data),
                        ) as LiveBroadcastEvent;

                        if (parsed.type === 'broadcast') {
                            setEventsReceived((prev) => prev + 1);
                            onEventRef.current?.(parsed);
                            triggerPartialReload();
                        }
                    } catch {
                        // Ignore malformed frames
                    }
                };

                socket.onerror = () => {
                    if (socket.readyState === WebSocket.OPEN) {
                        socket.close();
                    }
                };

                socket.onclose = () => {
                    if (ws === socket) {
                        ws = null;
                    }
                    if (!disposed) {
                        scheduleReconnect();
                    }
                };
            } catch {
                if (!disposed) {
                    scheduleReconnect();
                }
            }
        };

        const handleVisibilityChange = () => {
            if (disposed) {
                return;
            }

            if (!document.hidden) {
                if (pendingHiddenReloadRef.current) {
                    pendingHiddenReloadRef.current = false;
                    triggerPartialReload();
                }
                if (!ws && !reconnectTimer) {
                    void connectWebSocket();
                }
            }
        };

        document.addEventListener('visibilitychange', handleVisibilityChange);
        void connectWebSocket();

        return () => {
            disposed = true;
            document.removeEventListener(
                'visibilitychange',
                handleVisibilityChange,
            );
            clearTimers();
            if (throttleTimerRef.current) {
                clearTimeout(throttleTimerRef.current);
                throttleTimerRef.current = null;
            }
            if (ws) {
                ws.close(1000, 'Live mode disabled');
                ws = null;
            }
        };
    }, [enabled, tokenUrl, channelsKey, fallbackPollMs, triggerPartialReload]);

    return {
        status: enabled ? status : 'off',
        lastUpdatedAt,
        eventsReceived,
        isReloading,
    };
}
