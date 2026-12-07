import { Head, router, useForm } from '@inertiajs/react';
import {
    Activity,
    AlertTriangle,
    Check,
    Code2,
    Copy,
    Database,
    Plug,
    Power,
    Radio,
    RefreshCw,
    Send,
    ShieldCheck,
    Trash2,
    Users,
    Wifi,
    WifiOff,
    Zap,
} from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import type { FormEvent } from 'react';
import {
    issueInspectorToken,
    sendTestBroadcast,
    update as updateRealtimeSettings,
} from '@/actions/App/Http/Controllers/Dashboard/AppRealtimeController';
import { FloatingSidePanel } from '@/components/floating-side-panel';
import { PrismCodeBlock } from '@/components/prism-code-block';
import { ServiceActivationToggle } from '@/components/service-activation-toggle';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { dashboard } from '@/routes';
import type {
    ZenbaseApp,
    ZenbaseCollectionInfo,
    ZenbaseRealtimeServerStatus,
    ZenbaseRealtimeSettings,
} from '@/types';

type SnippetTab = 'js' | 'dart' | 'sse' | 'function';
type InspectorTransport = 'ws' | 'sse';
type InspectorStatus = 'disconnected' | 'connecting' | 'connected' | 'error';

type LiveLogEntry = {
    id: string;
    timestamp: string;
    direction: 'in' | 'out' | 'system';
    event: string;
    payload: unknown;
};

type PresenceMember = {
    key: string;
    connection_id: string;
    user: { id: string; email: string; name: string | null } | null;
    state: Record<string, unknown>;
    joined_at: string;
};

function getXsrfToken(): string {
    const match = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]*)/);
    return match ? decodeURIComponent(match[1]) : '';
}

export default function ClientAppRealtime({
    app,
    collections = [],
    apiBaseUrl,
    realtimeSettings,
    accountMaxConnections = 10000,
    realtimeServer,
}: {
    app: ZenbaseApp;
    collections?: ZenbaseCollectionInfo[];
    apiBaseUrl: string;
    realtimeSettings: ZenbaseRealtimeSettings;
    accountMaxConnections?: number;
    realtimeServer: ZenbaseRealtimeServerStatus;
}) {
    const form = useForm<ZenbaseRealtimeSettings>({
        enabled: realtimeSettings.enabled,
        allow_db_events: realtimeSettings.allow_db_events,
        allow_presence: realtimeSettings.allow_presence,
        allow_broadcast: realtimeSettings.allow_broadcast,
        require_auth: realtimeSettings.require_auth,
        allowed_collections: realtimeSettings.allowed_collections,
        max_connections: realtimeSettings.max_connections,
        max_payload_kb: realtimeSettings.max_payload_kb,
    });

    const [customCollection, setCustomCollection] = useState('');
    const [copiedUrl, setCopiedUrl] = useState<'ws' | 'sse' | null>(null);
    const [activeSnippet, setActiveSnippet] = useState<SnippetTab>('js');
    const [sidePanel, setSidePanel] = useState<'inspector' | 'snippets' | null>(
        null,
    );

    // Live Inspector state
    const [transport, setTransport] = useState<InspectorTransport>('ws');
    const [inspectorStatus, setInspectorStatus] =
        useState<InspectorStatus>('disconnected');
    const [inspectorError, setInspectorError] = useState<string | null>(null);
    const [channelInput, setChannelInput] = useState<string>(
        collections[0]?.name ? `db:${collections[0].name}` : 'db:messages',
    );
    const [activeChannels, setActiveChannels] = useState<string[]>([]);
    const [presenceMembers, setPresenceMembers] = useState<PresenceMember[]>(
        [],
    );
    const [broadcastChannel, setBroadcastChannel] = useState('broadcast:lobby');
    const [broadcastEvent, setBroadcastEvent] = useState('ping');
    const [broadcastPayload, setBroadcastPayload] = useState(
        '{"message":"Hello from Zenbase Dashboard"}',
    );
    const [sendingBroadcast, setSendingBroadcast] = useState(false);
    const [liveLogs, setLiveLogs] = useState<LiveLogEntry[]>([]);

    const wsRef = useRef<WebSocket | null>(null);
    const sseRef = useRef<EventSource | null>(null);

    const appendLog = (
        direction: LiveLogEntry['direction'],
        event: string,
        payload: unknown,
    ) => {
        setLiveLogs((prev) => [
            {
                id: `${Date.now()}-${Math.random().toString(36).slice(2, 8)}`,
                timestamp: new Date().toLocaleTimeString(),
                direction,
                event,
                payload,
            },
            ...prev.slice(0, 99),
        ]);
    };

    const disconnectInspector = () => {
        if (wsRef.current) {
            wsRef.current.close(1000, 'Dashboard disconnected');
            wsRef.current = null;
        }
        if (sseRef.current) {
            sseRef.current.close();
            sseRef.current = null;
        }
        setActiveChannels([]);
        setPresenceMembers([]);
        setInspectorStatus('disconnected');
    };

    useEffect(() => {
        return () => {
            if (wsRef.current) {
                wsRef.current.close();
            }
            if (sseRef.current) {
                sseRef.current.close();
            }
        };
    }, []);

    const handleSubmit = (event: FormEvent) => {
        event.preventDefault();
        form.put(updateRealtimeSettings.url(app), {
            preserveScroll: true,
        });
    };

    const toggleAllowedCollection = (name: string) => {
        const exists = form.data.allowed_collections.includes(name);
        form.setData(
            'allowed_collections',
            exists
                ? form.data.allowed_collections.filter((item) => item !== name)
                : [...form.data.allowed_collections, name],
        );
    };

    const addCustomCollection = () => {
        const clean = customCollection.trim();
        if (!clean || !/^[a-zA-Z0-9_-]+$/.test(clean)) {
            return;
        }
        if (!form.data.allowed_collections.includes(clean)) {
            form.setData('allowed_collections', [
                ...form.data.allowed_collections,
                clean,
            ]);
        }
        setCustomCollection('');
    };

    const copyEndpoint = async (kind: 'ws' | 'sse', value: string) => {
        await navigator.clipboard.writeText(value);
        setCopiedUrl(kind);
        setTimeout(() => setCopiedUrl(null), 1800);
    };

    const connectInspector = async () => {
        disconnectInspector();
        setInspectorError(null);
        setInspectorStatus('connecting');

        try {
            const response = await fetch(issueInspectorToken.url(app), {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-XSRF-TOKEN': getXsrfToken(),
                },
                credentials: 'same-origin',
            });

            const json = (await response.json()) as {
                data: {
                    token: string;
                    ws_url: string;
                    sse_url: string;
                } | null;
                error: string | null;
            };

            if (!response.ok || !json.data) {
                setInspectorStatus('error');
                setInspectorError(
                    json.error ?? 'Impossible de générer un ticket Realtime.',
                );
                return;
            }

            const { token, ws_url: wsUrl, sse_url: sseUrl } = json.data;

            if (transport === 'ws') {
                const ws = new WebSocket(
                    `${wsUrl}?token=${encodeURIComponent(token)}`,
                );
                wsRef.current = ws;

                ws.onopen = () => {
                    setInspectorStatus('connected');
                    appendLog('system', 'ws.open', { url: wsUrl });
                };

                ws.onmessage = (msgEvent) => {
                    try {
                        const data = JSON.parse(
                            String(msgEvent.data),
                        ) as Record<string, unknown>;
                        const eventType =
                            typeof data.type === 'string'
                                ? data.type
                                : 'message';
                        appendLog('in', eventType, data);

                        if (
                            eventType === 'subscribed' &&
                            typeof data.channel === 'string'
                        ) {
                            setActiveChannels((prev) =>
                                prev.includes(data.channel as string)
                                    ? prev
                                    : [...prev, data.channel as string],
                            );
                        } else if (
                            eventType === 'unsubscribed' &&
                            typeof data.channel === 'string'
                        ) {
                            setActiveChannels((prev) =>
                                prev.filter((c) => c !== data.channel),
                            );
                        } else if (
                            eventType === 'presence.sync' &&
                            Array.isArray(data.members)
                        ) {
                            setPresenceMembers(
                                data.members as PresenceMember[],
                            );
                        } else if (
                            (eventType === 'presence.join' ||
                                eventType === 'presence.update') &&
                            data.member
                        ) {
                            const member = data.member as PresenceMember;
                            setPresenceMembers((prev) => {
                                const filtered = prev.filter(
                                    (m) =>
                                        m.connection_id !==
                                        member.connection_id,
                                );
                                return [...filtered, member];
                            });
                        } else if (
                            eventType === 'presence.leave' &&
                            data.member
                        ) {
                            const member = data.member as PresenceMember;
                            setPresenceMembers((prev) =>
                                prev.filter(
                                    (m) =>
                                        m.connection_id !==
                                        member.connection_id,
                                ),
                            );
                        }
                    } catch {
                        appendLog('in', 'raw', msgEvent.data);
                    }
                };

                ws.onerror = () => {
                    setInspectorStatus('error');
                    setInspectorError(
                        'Erreur de connexion WebSocket. Vérifiez que le serveur Node.js Realtime est démarré.',
                    );
                };

                ws.onclose = (closeEvent) => {
                    appendLog('system', 'ws.close', {
                        code: closeEvent.code,
                        reason: closeEvent.reason,
                    });
                    setInspectorStatus('disconnected');
                    setActiveChannels([]);
                    wsRef.current = null;
                };
            } else {
                const targetChannel = channelInput.trim() || 'db:messages';
                const fullSseUrl = `${sseUrl}?token=${encodeURIComponent(token)}&channels=${encodeURIComponent(targetChannel)}`;
                const source = new EventSource(fullSseUrl);
                sseRef.current = source;

                const onSseEvent = (name: string) => (ev: MessageEvent) => {
                    try {
                        appendLog('in', name, JSON.parse(String(ev.data)));
                    } catch {
                        appendLog('in', name, ev.data);
                    }
                };

                source.addEventListener('connected', (ev) => {
                    setInspectorStatus('connected');
                    setActiveChannels([targetChannel]);
                    onSseEvent('connected')(ev as MessageEvent);
                });
                source.addEventListener(
                    'record.created',
                    onSseEvent('record.created') as EventListener,
                );
                source.addEventListener(
                    'record.updated',
                    onSseEvent('record.updated') as EventListener,
                );
                source.addEventListener(
                    'record.deleted',
                    onSseEvent('record.deleted') as EventListener,
                );
                source.addEventListener(
                    'collection.deleted',
                    onSseEvent('collection.deleted') as EventListener,
                );
                source.onmessage = onSseEvent('message');

                source.onerror = () => {
                    setInspectorStatus('error');
                    setInspectorError(
                        'Flux SSE interrompu ou serveur Realtime injoignable.',
                    );
                };
            }
        } catch (err) {
            setInspectorStatus('error');
            setInspectorError(
                err instanceof Error ? err.message : 'Erreur réseau.',
            );
        }
    };

    const subscribeChannel = () => {
        const ch = channelInput.trim();
        if (
            !ch ||
            !wsRef.current ||
            wsRef.current.readyState !== WebSocket.OPEN
        ) {
            return;
        }
        const message: Record<string, unknown> = {
            type: 'subscribe',
            channel: ch,
        };
        if (ch.startsWith('presence:')) {
            message.state = {
                role: 'dashboard-inspector',
                status: 'online',
            };
        }
        wsRef.current.send(JSON.stringify(message));
        appendLog('out', 'subscribe', message);
    };

    const unsubscribeChannel = (channel: string) => {
        if (!wsRef.current || wsRef.current.readyState !== WebSocket.OPEN) {
            return;
        }
        const message = { type: 'unsubscribe', channel };
        wsRef.current.send(JSON.stringify(message));
        appendLog('out', 'unsubscribe', message);
    };

    const handleSendBroadcast = async (viaServer: boolean) => {
        setInspectorError(null);
        let parsedPayload: Record<string, unknown> = {};

        try {
            const parsed = JSON.parse(broadcastPayload || '{}') as unknown;
            if (
                parsed &&
                typeof parsed === 'object' &&
                !Array.isArray(parsed)
            ) {
                parsedPayload = parsed as Record<string, unknown>;
            } else {
                throw new Error('Le payload doit être un objet JSON.');
            }
        } catch (err) {
            setInspectorError(
                err instanceof Error ? err.message : 'JSON invalide.',
            );
            return;
        }

        if (
            !viaServer &&
            wsRef.current &&
            wsRef.current.readyState === WebSocket.OPEN
        ) {
            const msg = {
                type: 'broadcast',
                channel: broadcastChannel.trim(),
                event: broadcastEvent.trim() || 'ping',
                payload: parsedPayload,
                self: true,
            };
            wsRef.current.send(JSON.stringify(msg));
            appendLog('out', 'broadcast', msg);
            return;
        }

        setSendingBroadcast(true);
        try {
            const res = await fetch(sendTestBroadcast.url(app), {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-XSRF-TOKEN': getXsrfToken(),
                },
                credentials: 'same-origin',
                body: JSON.stringify({
                    channel: broadcastChannel.trim(),
                    event: broadcastEvent.trim() || 'ping',
                    payload: parsedPayload,
                }),
            });

            const json = (await res.json()) as {
                data: unknown;
                error: string | null;
            };

            if (!res.ok) {
                setInspectorError(
                    json.error ?? 'Échec de diffusion Broadcast.',
                );
            } else {
                appendLog('out', 'server.broadcast', {
                    channel: broadcastChannel.trim(),
                    event: broadcastEvent.trim(),
                    payload: parsedPayload,
                });
            }
        } finally {
            setSendingBroadcast(false);
        }
    };

    const originUrl = apiBaseUrl.replace(/\/api\/v1$/, '');
    const sampleCollection = collections[0]?.name ?? 'messages';

    const snippets: Record<
        SnippetTab,
        {
            language:
                | 'php'
                | 'json'
                | 'typescript'
                | 'javascript'
                | 'dart'
                | 'markdown'
                | 'bash';
            code: string;
        }
    > = {
        js: {
            language: 'typescript',
            code: `import { Zenbase } from '@hacp0012/zenbase-sdk';

const zb = new Zenbase({
  endpoint: '${originUrl}',
  apiKey: '${app.public_key}',
});

// 1. DB Realtime sur une collection (avec filtre optionnel)
const unsubscribe = await zb
  .collection('${sampleCollection}')
  .where('status', '==', 'open')
  .subscribe((event) => {
    console.log(event.event, event.record);
  });

// 2. Presence + Broadcast sur un salon
const room = zb.realtime.channel('presence:lobby');
room.onPresence('sync', (members) => console.log('En ligne:', members));
await room.subscribe({ state: { name: 'Alice', status: 'online' } });

const chat = zb.realtime.channel('broadcast:lobby');
chat.onBroadcast('typing', (msg) => console.log('Typing:', msg.payload));
await chat.subscribe();
chat.send('typing', { user: 'Alice' });`,
        },
        dart: {
            language: 'dart',
            code: `import 'package:zenbase_sdk/zenbase_sdk.dart';

final zb = Zenbase(
  ZenbaseConfig(
    endpoint: '${originUrl}',
    apiKey: '${app.public_key}',
  ),
);

// 1. DB Realtime
final sub = await zb.collection('${sampleCollection}').subscribe();
sub.stream.listen((event) {
  print('\${event.event}: \${event.record}');
});

// 2. Presence & Broadcast
final lobby = zb.realtime.channel('presence:lobby');
lobby.presenceStream.listen((e) => print('\${e.type}: \${e.members}'));
await lobby.subscribe(state: {'status': 'online'});`,
        },
        sse: {
            language: 'javascript',
            code: `// 1. Demander un ticket éphémère à Laravel
const { data } = await fetch('${apiBaseUrl}/realtime/token', {
  method: 'POST',
  headers: { 'X-Zenbase-Api-Key': '${app.public_key}' },
}).then((r) => r.json());

// 2. Ouvrir le flux SSE natif (DB Realtime lecture seule)
const sse = new EventSource(
  \`\${data.sse_url}?token=\${encodeURIComponent(data.token)}&channels=db:${sampleCollection}\`,
);

sse.addEventListener('record.created', (e) => {
  console.log('Nouveau document:', JSON.parse(e.data));
});`,
        },
        function: {
            language: 'php',
            code: `<?php

return function (array $event, object $context) {
    // Chaque écriture DB déclenche automatiquement DB Realtime
    $record = $context->database->collection('${sampleCollection}')->create([
        'title' => $event['title'] ?? 'Notification',
    ]);

    // Diffuser un événement Broadcast custom depuis la Web Function
    $context->realtime->broadcast('lobby', 'announcement', [
        'record_id' => $record['id'],
        'message' => 'Nouveau document créé côté serveur !',
    ]);

    return ['created' => $record['id']];
};`,
        },
    };

    return (
        <>
            <Head title={`Realtime — ${app.name}`} />

            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                    <div className="space-y-1">
                        <div className="flex items-center gap-2.5">
                            <Radio className="size-6 text-primary" />
                            <h1 className="text-2xl font-bold tracking-tight">
                                Realtime (WebSocket &amp; SSE)
                            </h1>
                            <Badge
                                variant={
                                    realtimeSettings.enabled
                                        ? 'default'
                                        : 'secondary'
                                }
                                className={
                                    realtimeSettings.enabled
                                        ? 'gap-1.5 bg-emerald-500/15 text-emerald-700 hover:bg-emerald-500/15 dark:text-emerald-300'
                                        : 'gap-1.5'
                                }
                            >
                                <span
                                    className={`size-1.5 rounded-full ${
                                        realtimeSettings.enabled
                                            ? 'bg-emerald-500'
                                            : 'bg-muted-foreground/60'
                                    }`}
                                />
                                {realtimeSettings.enabled
                                    ? 'Activé'
                                    : 'Désactivé'}
                            </Badge>
                        </div>
                        <p className="text-sm text-muted-foreground">
                            Événements DB temps réel, Presence et Broadcast via
                            le serveur Node.js dédié, isolés strictement par
                            application.
                        </p>
                    </div>

                    <div className="flex flex-wrap items-center gap-2">
                        <Button
                            type="button"
                            size="sm"
                            onClick={() => setSidePanel('inspector')}
                        >
                            <Activity className="mr-1.5 size-4" />
                            Inspecteur Live
                            {inspectorStatus === 'connected' && (
                                <span className="ml-1.5 size-2 rounded-full bg-emerald-400" />
                            )}
                        </Button>
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            onClick={() => setSidePanel('snippets')}
                        >
                            <Code2 className="mr-1.5 size-4 text-emerald-600 dark:text-emerald-400" />
                            Intégration
                        </Button>
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            onClick={() =>
                                router.reload({ only: ['realtimeServer'] })
                            }
                        >
                            <RefreshCw className="mr-1.5 size-4" />
                            Actualiser
                        </Button>
                    </div>
                </div>

                {!realtimeServer.configured && (
                    <Card className="border-amber-500/40 bg-amber-500/5">
                        <CardContent className="flex items-start gap-3 pt-6 text-sm">
                            <AlertTriangle className="mt-0.5 size-5 shrink-0 text-amber-500" />
                            <div className="space-y-1">
                                <p className="font-semibold">
                                    Serveur Node.js Realtime non configuré sur
                                    l&apos;instance Laravel
                                </p>
                                <p className="text-muted-foreground">
                                    Définissez{' '}
                                    <code className="rounded bg-muted px-1 py-0.5 text-xs">
                                        ZENBASE_REALTIME_ENABLED=true
                                    </code>{' '}
                                    et un secret partagé{' '}
                                    <code className="rounded bg-muted px-1 py-0.5 text-xs">
                                        ZENBASE_REALTIME_SECRET
                                    </code>{' '}
                                    dans votre fichier <code>.env</code> et dans{' '}
                                    <code>realtime/.env</code>, puis démarrez le
                                    service Node.js.
                                </p>
                            </div>
                        </CardContent>
                    </Card>
                )}

                {/* Status & Live Stats */}
                <div className="grid gap-3 sm:grid-cols-2 md:grid-cols-4">
                    <Card className="gap-1 py-3">
                        <CardHeader className="gap-1 px-4">
                            <CardDescription className="text-xs">
                                Serveur Node.js
                            </CardDescription>
                            <CardTitle className="flex items-center gap-2 text-lg">
                                {realtimeServer.online ? (
                                    <>
                                        <Wifi className="size-4 text-emerald-500" />
                                        En ligne
                                    </>
                                ) : (
                                    <>
                                        <WifiOff className="size-4 text-muted-foreground" />
                                        Hors ligne
                                    </>
                                )}
                            </CardTitle>
                        </CardHeader>
                        <CardContent className="px-4 text-xs text-muted-foreground">
                            {realtimeServer.stats
                                ? `Uptime : ${realtimeServer.stats.uptime_seconds}s`
                                : 'Non joignable sur ZENBASE_REALTIME_INTERNAL_URL'}
                        </CardContent>
                    </Card>

                    <Card className="gap-1 py-3">
                        <CardHeader className="gap-1 px-4">
                            <CardDescription className="text-xs">
                                Connexions actives
                            </CardDescription>
                            <CardTitle className="text-lg">
                                {realtimeServer.stats?.total_connections ?? 0} /{' '}
                                {realtimeSettings.max_connections}
                            </CardTitle>
                        </CardHeader>
                        <CardContent className="px-4 text-xs text-muted-foreground">
                            WS : {realtimeServer.stats?.ws_connections ?? 0} ·
                            SSE : {realtimeServer.stats?.sse_connections ?? 0}
                        </CardContent>
                    </Card>

                    <Card className="gap-1 py-3">
                        <CardHeader className="gap-1 px-4">
                            <CardDescription className="text-xs">
                                Salons actifs
                            </CardDescription>
                            <CardTitle className="text-lg">
                                {realtimeServer.stats?.channels_count ?? 0}
                            </CardTitle>
                        </CardHeader>
                        <CardContent className="px-4 text-xs text-muted-foreground">
                            DB, Presence &amp; Broadcast confondus
                        </CardContent>
                    </Card>

                    <Card className="gap-1 py-3">
                        <CardHeader className="gap-1 px-4">
                            <CardDescription className="text-xs">
                                Membres Presence
                            </CardDescription>
                            <CardTitle className="text-lg">
                                {realtimeServer.stats?.presence_members_count ??
                                    0}
                            </CardTitle>
                        </CardHeader>
                        <CardContent className="px-4 text-xs text-muted-foreground">
                            Suivis en mémoire côté Node.js
                        </CardContent>
                    </Card>
                </div>

                {/* Configuration de l'application */}
                <Card>
                    <CardHeader>
                        <CardTitle className="flex items-center gap-2">
                            <ShieldCheck className="size-5 text-primary" />
                            Configuration de l&apos;application
                        </CardTitle>
                        <CardDescription>
                            Contrôlez les capacités temps réel,
                            l&apos;authentification et les quotas de cette
                            application.
                        </CardDescription>
                    </CardHeader>
                    <CardContent>
                        <form onSubmit={handleSubmit} className="space-y-5">
                            <ServiceActivationToggle
                                id="rt-enabled"
                                icon={Radio}
                                title={`Activer Realtime pour ${app.name}`}
                                description="Autorise la délivrance de tickets HMAC et la diffusion des événements."
                                checked={form.data.enabled}
                                savedChecked={realtimeSettings.enabled}
                                onCheckedChange={(checked) =>
                                    form.setData('enabled', checked)
                                }
                                activeLabel="Activé"
                                inactiveLabel="Désactivé"
                            />

                            <div className="grid gap-3 sm:grid-cols-2">
                                <label className="flex items-start gap-2.5 rounded-md border p-3 text-sm">
                                    <Checkbox
                                        checked={form.data.allow_db_events}
                                        onCheckedChange={(checked) =>
                                            form.setData(
                                                'allow_db_events',
                                                Boolean(checked),
                                            )
                                        }
                                    />
                                    <span>
                                        <span className="flex items-center gap-1.5 font-medium">
                                            <Database className="size-3.5" />
                                            DB Realtime
                                        </span>
                                        <span className="block text-xs text-muted-foreground">
                                            created, updated, deleted
                                        </span>
                                    </span>
                                </label>

                                <label className="flex items-start gap-2.5 rounded-md border p-3 text-sm">
                                    <Checkbox
                                        checked={form.data.allow_presence}
                                        onCheckedChange={(checked) =>
                                            form.setData(
                                                'allow_presence',
                                                Boolean(checked),
                                            )
                                        }
                                    />
                                    <span>
                                        <span className="flex items-center gap-1.5 font-medium">
                                            <Users className="size-3.5" />
                                            Presence
                                        </span>
                                        <span className="block text-xs text-muted-foreground">
                                            Utilisateurs en ligne par salon
                                        </span>
                                    </span>
                                </label>

                                <label className="flex items-start gap-2.5 rounded-md border p-3 text-sm">
                                    <Checkbox
                                        checked={form.data.allow_broadcast}
                                        onCheckedChange={(checked) =>
                                            form.setData(
                                                'allow_broadcast',
                                                Boolean(checked),
                                            )
                                        }
                                    />
                                    <span>
                                        <span className="flex items-center gap-1.5 font-medium">
                                            <Zap className="size-3.5" />
                                            Broadcast
                                        </span>
                                        <span className="block text-xs text-muted-foreground">
                                            Messages éphémères client/serveur
                                        </span>
                                    </span>
                                </label>

                                <label className="flex items-start gap-2.5 rounded-md border p-3 text-sm">
                                    <Checkbox
                                        checked={form.data.require_auth}
                                        onCheckedChange={(checked) =>
                                            form.setData(
                                                'require_auth',
                                                Boolean(checked),
                                            )
                                        }
                                    />
                                    <span>
                                        <span className="font-medium">
                                            Exiger Auth utilisateur
                                        </span>
                                        <span className="block text-xs text-muted-foreground">
                                            Requiert <code>zb_token_</code> avec
                                            clé publique
                                        </span>
                                    </span>
                                </label>
                            </div>

                            <div className="grid gap-4 sm:grid-cols-2">
                                <div className="space-y-1.5">
                                    <Label htmlFor="max-connections">
                                        Connexions simultanées max
                                    </Label>
                                    <Input
                                        id="max-connections"
                                        type="number"
                                        min={1}
                                        max={accountMaxConnections}
                                        value={form.data.max_connections}
                                        onChange={(e) =>
                                            form.setData(
                                                'max_connections',
                                                Math.min(
                                                    accountMaxConnections,
                                                    Math.max(
                                                        1,
                                                        Number(
                                                            e.target.value,
                                                        ) || 1,
                                                    ),
                                                ),
                                            )
                                        }
                                    />
                                    <p className="text-[11px] text-muted-foreground">
                                        Plafond autorisé par votre compte :{' '}
                                        <span className="font-mono font-medium text-foreground">
                                            {accountMaxConnections.toLocaleString(
                                                'fr-FR',
                                            )}
                                        </span>{' '}
                                        appareil(s) simultané(s) par app.
                                    </p>
                                    {form.errors.max_connections && (
                                        <p className="text-xs text-red-500">
                                            {form.errors.max_connections}
                                        </p>
                                    )}
                                </div>
                                <div className="space-y-1.5">
                                    <Label htmlFor="max-payload">
                                        Taille max payload (Ko)
                                    </Label>
                                    <Input
                                        id="max-payload"
                                        type="number"
                                        min={1}
                                        max={256}
                                        value={form.data.max_payload_kb}
                                        onChange={(e) =>
                                            form.setData(
                                                'max_payload_kb',
                                                Number(e.target.value),
                                            )
                                        }
                                    />
                                </div>
                            </div>

                            <div className="space-y-2">
                                <Label>
                                    Collections autorisées (vide = toutes)
                                </Label>
                                <div className="flex flex-wrap gap-2">
                                    {collections.map((col) => {
                                        const selected =
                                            form.data.allowed_collections.includes(
                                                col.name,
                                            );
                                        return (
                                            <Button
                                                key={col.name}
                                                type="button"
                                                size="sm"
                                                variant={
                                                    selected
                                                        ? 'default'
                                                        : 'outline'
                                                }
                                                onClick={() =>
                                                    toggleAllowedCollection(
                                                        col.name,
                                                    )
                                                }
                                            >
                                                {col.name}
                                            </Button>
                                        );
                                    })}
                                    {form.data.allowed_collections
                                        .filter(
                                            (name) =>
                                                !collections.some(
                                                    (c) => c.name === name,
                                                ),
                                        )
                                        .map((name) => (
                                            <Button
                                                key={name}
                                                type="button"
                                                size="sm"
                                                variant="default"
                                                onClick={() =>
                                                    toggleAllowedCollection(
                                                        name,
                                                    )
                                                }
                                            >
                                                {name} ×
                                            </Button>
                                        ))}
                                </div>
                                <div className="flex gap-2">
                                    <Input
                                        placeholder="Ajouter une collection (ex: messages)"
                                        value={customCollection}
                                        onChange={(e) =>
                                            setCustomCollection(e.target.value)
                                        }
                                    />
                                    <Button
                                        type="button"
                                        variant="secondary"
                                        onClick={addCustomCollection}
                                    >
                                        Ajouter
                                    </Button>
                                </div>
                            </div>

                            <div className="flex items-center justify-end gap-3 pt-2">
                                <Button
                                    type="submit"
                                    disabled={form.processing}
                                >
                                    Enregistrer la configuration
                                </Button>
                            </div>
                        </form>
                    </CardContent>
                </Card>
            </div>

            {/* Panneau latéral flottant : Inspecteur Live & Exemples d'intégration */}
            <FloatingSidePanel
                open={sidePanel !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setSidePanel(null);
                    }
                }}
                storageKey="realtime-drawer"
                defaultWidth={640}
                showBackdrop={sidePanel !== 'inspector'}
                icon={
                    sidePanel === 'snippets' ? (
                        <Code2 className="size-4" />
                    ) : (
                        <Activity className="size-4" />
                    )
                }
                title={
                    sidePanel === 'snippets'
                        ? "Exemples d'intégration"
                        : 'Inspecteur Live'
                }
                badge={
                    sidePanel === 'inspector' ? (
                        <Badge
                            variant={
                                inspectorStatus === 'connected'
                                    ? 'default'
                                    : inspectorStatus === 'error'
                                      ? 'destructive'
                                      : 'secondary'
                            }
                            className={
                                inspectorStatus === 'connected'
                                    ? 'bg-emerald-500/15 text-emerald-700 hover:bg-emerald-500/15 dark:text-emerald-300'
                                    : ''
                            }
                        >
                            {inspectorStatus}
                        </Badge>
                    ) : undefined
                }
                description={
                    sidePanel === 'snippets'
                        ? 'Connectez vos applications JS/TS, Dart/Flutter, SSE natif ou Web Functions (JS & PHP) au Realtime Zenbase.'
                        : 'Testez vos flux WebSocket, SSE, Presence et Broadcast en direct.'
                }
                headerExtra={
                    <div className="grid grid-cols-2 rounded-lg border bg-muted/40 p-0.5 text-xs">
                        <button
                            type="button"
                            onClick={() => setSidePanel('inspector')}
                            className={`rounded-md px-3 py-1.5 font-medium transition ${
                                sidePanel === 'inspector'
                                    ? 'bg-background text-foreground shadow-xs'
                                    : 'text-muted-foreground hover:text-foreground'
                            }`}
                        >
                            Inspecteur Live
                        </button>
                        <button
                            type="button"
                            onClick={() => setSidePanel('snippets')}
                            className={`rounded-md px-3 py-1.5 font-medium transition ${
                                sidePanel === 'snippets'
                                    ? 'bg-background text-foreground shadow-xs'
                                    : 'text-muted-foreground hover:text-foreground'
                            }`}
                        >
                            Exemples d&apos;intégration
                        </button>
                    </div>
                }
            >
                {sidePanel === 'inspector' && (
                    <div className="flex flex-col gap-4">
                        <div className="grid gap-2 text-xs">
                            <div className="flex items-center justify-between rounded-md border bg-muted/40 px-3 py-2">
                                <span className="truncate font-mono">
                                    WS: {realtimeServer.ws_url}
                                </span>
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="icon"
                                    className="size-7"
                                    onClick={() =>
                                        copyEndpoint(
                                            'ws',
                                            realtimeServer.ws_url,
                                        )
                                    }
                                >
                                    {copiedUrl === 'ws' ? (
                                        <Check className="size-3.5 text-emerald-500" />
                                    ) : (
                                        <Copy className="size-3.5" />
                                    )}
                                </Button>
                            </div>
                            <div className="flex items-center justify-between rounded-md border bg-muted/40 px-3 py-2">
                                <span className="truncate font-mono">
                                    SSE: {realtimeServer.sse_url}
                                </span>
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="icon"
                                    className="size-7"
                                    onClick={() =>
                                        copyEndpoint(
                                            'sse',
                                            realtimeServer.sse_url,
                                        )
                                    }
                                >
                                    {copiedUrl === 'sse' ? (
                                        <Check className="size-3.5 text-emerald-500" />
                                    ) : (
                                        <Copy className="size-3.5" />
                                    )}
                                </Button>
                            </div>
                        </div>

                        <div className="flex flex-wrap items-center gap-2">
                            <Button
                                type="button"
                                size="sm"
                                variant={
                                    transport === 'ws' ? 'default' : 'outline'
                                }
                                onClick={() => setTransport('ws')}
                                disabled={inspectorStatus === 'connected'}
                            >
                                WebSocket
                            </Button>
                            <Button
                                type="button"
                                size="sm"
                                variant={
                                    transport === 'sse' ? 'default' : 'outline'
                                }
                                onClick={() => setTransport('sse')}
                                disabled={inspectorStatus === 'connected'}
                            >
                                SSE (lecture seule)
                            </Button>
                            <div className="ml-auto flex gap-2">
                                {inspectorStatus === 'connected' ? (
                                    <Button
                                        type="button"
                                        size="sm"
                                        variant="destructive"
                                        onClick={disconnectInspector}
                                    >
                                        <Power className="mr-1.5 size-3.5" />
                                        Déconnecter
                                    </Button>
                                ) : (
                                    <Button
                                        type="button"
                                        size="sm"
                                        onClick={connectInspector}
                                        disabled={
                                            !realtimeSettings.enabled ||
                                            !realtimeServer.configured ||
                                            inspectorStatus === 'connecting'
                                        }
                                    >
                                        <Plug className="mr-1.5 size-3.5" />
                                        Connecter
                                    </Button>
                                )}
                            </div>
                        </div>

                        {inspectorError && (
                            <p className="rounded-md border border-destructive/40 bg-destructive/10 px-3 py-2 text-xs text-destructive">
                                {inspectorError}
                            </p>
                        )}

                        <div className="flex gap-2">
                            <Input
                                value={channelInput}
                                onChange={(e) =>
                                    setChannelInput(e.target.value)
                                }
                                placeholder="db:messages, presence:lobby ou broadcast:lobby"
                                className="font-mono text-xs"
                            />
                            {transport === 'ws' && (
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="secondary"
                                    disabled={inspectorStatus !== 'connected'}
                                    onClick={subscribeChannel}
                                >
                                    S&apos;abonner
                                </Button>
                            )}
                        </div>

                        {activeChannels.length > 0 && (
                            <div className="flex flex-wrap gap-1.5">
                                {activeChannels.map((ch) => (
                                    <Badge
                                        key={ch}
                                        variant="outline"
                                        className="cursor-pointer font-mono text-xs"
                                        onClick={() =>
                                            transport === 'ws' &&
                                            unsubscribeChannel(ch)
                                        }
                                    >
                                        {ch}
                                        {transport === 'ws' ? ' ×' : ''}
                                    </Badge>
                                ))}
                            </div>
                        )}

                        {presenceMembers.length > 0 && (
                            <div className="rounded-md border p-2.5 text-xs">
                                <p className="mb-1.5 font-semibold">
                                    Présence ({presenceMembers.length})
                                </p>
                                <div className="flex flex-wrap gap-1.5">
                                    {presenceMembers.map((m) => (
                                        <Badge
                                            key={m.connection_id}
                                            variant="secondary"
                                            className="font-mono text-[11px]"
                                        >
                                            {m.user?.email ?? m.key}
                                        </Badge>
                                    ))}
                                </div>
                            </div>
                        )}

                        <div className="space-y-2 rounded-md border p-3">
                            <p className="text-xs font-semibold">
                                Tester Broadcast
                            </p>
                            <div className="grid grid-cols-2 gap-2">
                                <Input
                                    value={broadcastChannel}
                                    onChange={(e) =>
                                        setBroadcastChannel(e.target.value)
                                    }
                                    placeholder="broadcast:lobby"
                                    className="font-mono text-xs"
                                />
                                <Input
                                    value={broadcastEvent}
                                    onChange={(e) =>
                                        setBroadcastEvent(e.target.value)
                                    }
                                    placeholder="event"
                                    className="font-mono text-xs"
                                />
                            </div>
                            <Input
                                value={broadcastPayload}
                                onChange={(e) =>
                                    setBroadcastPayload(e.target.value)
                                }
                                className="font-mono text-xs"
                            />
                            <div className="flex justify-end gap-2">
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="outline"
                                    disabled={
                                        sendingBroadcast ||
                                        !realtimeSettings.enabled
                                    }
                                    onClick={() =>
                                        void handleSendBroadcast(true)
                                    }
                                >
                                    <Send className="mr-1.5 size-3.5" />
                                    Publier via Laravel
                                </Button>
                                {transport === 'ws' && (
                                    <Button
                                        type="button"
                                        size="sm"
                                        disabled={
                                            inspectorStatus !== 'connected'
                                        }
                                        onClick={() =>
                                            void handleSendBroadcast(false)
                                        }
                                    >
                                        <Send className="mr-1.5 size-3.5" />
                                        Envoyer via WS
                                    </Button>
                                )}
                            </div>
                        </div>

                        <div className="flex flex-col rounded-md border bg-muted/30">
                            <div className="flex items-center justify-between border-b px-3 py-1.5 text-xs">
                                <span className="font-medium">
                                    Journal d&apos;événements ({liveLogs.length}
                                    )
                                </span>
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="sm"
                                    className="h-6 px-2 text-xs"
                                    onClick={() => setLiveLogs([])}
                                >
                                    <Trash2 className="mr-1 size-3" />
                                    Vider
                                </Button>
                            </div>
                            <div className="max-h-72 overflow-y-auto p-2 font-mono text-[11px]">
                                {liveLogs.length === 0 ? (
                                    <p className="p-2 text-center text-muted-foreground">
                                        Connectez l&apos;inspecteur pour
                                        observer les événements en temps réel.
                                    </p>
                                ) : (
                                    liveLogs.map((entry) => (
                                        <div
                                            key={entry.id}
                                            className="mb-1.5 rounded bg-background/80 p-2"
                                        >
                                            <div className="mb-0.5 flex items-center gap-2">
                                                <span className="text-muted-foreground">
                                                    {entry.timestamp}
                                                </span>
                                                <Badge
                                                    variant="outline"
                                                    className="text-[10px]"
                                                >
                                                    {entry.direction}
                                                </Badge>
                                                <span className="font-semibold text-primary">
                                                    {entry.event}
                                                </span>
                                            </div>
                                            <pre className="overflow-x-auto text-[10px] whitespace-pre-wrap text-muted-foreground">
                                                {JSON.stringify(
                                                    entry.payload,
                                                    null,
                                                    2,
                                                )}
                                            </pre>
                                        </div>
                                    ))
                                )}
                            </div>
                        </div>
                    </div>
                )}

                {sidePanel === 'snippets' && (
                    <div className="space-y-4">
                        <div className="flex flex-wrap gap-1.5">
                            {(
                                [
                                    ['js', 'JS / TS SDK'],
                                    ['dart', 'Dart / Flutter'],
                                    ['sse', 'SSE natif'],
                                    ['function', 'Web Function'],
                                ] as const
                            ).map(([tab, label]) => (
                                <Button
                                    key={tab}
                                    type="button"
                                    size="sm"
                                    variant={
                                        activeSnippet === tab
                                            ? 'default'
                                            : 'outline'
                                    }
                                    onClick={() => setActiveSnippet(tab)}
                                >
                                    {label}
                                </Button>
                            ))}
                        </div>
                        <PrismCodeBlock
                            code={snippets[activeSnippet].code}
                            language={snippets[activeSnippet].language}
                        />
                    </div>
                )}
            </FloatingSidePanel>
        </>
    );
}

ClientAppRealtime.layout = {
    breadcrumbs: [
        {
            title: 'Mes Applications',
            href: dashboard(),
        },
        {
            title: 'Realtime (WS / SSE)',
            href: '#',
        },
    ],
};
