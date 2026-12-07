import { Head, router, useForm } from '@inertiajs/react';
import {
    AlertTriangle,
    Bell,
    Check,
    Code2,
    Copy,
    Download,
    Eye,
    EyeOff,
    History,
    KeyRound,
    RefreshCw,
    Send,
    ShieldCheck,
    Smartphone,
    Tag,
    Trash2,
    Wifi,
    WifiOff,
} from 'lucide-react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import {
    destroyDevice,
    downloadServiceWorker,
    regeneratePushKey,
    regenerateVapidKeys,
    sendTestNotification,
    update as updatePushSettings,
} from '@/actions/App/Http/Controllers/Dashboard/AppPushController';
import { FloatingSidePanel } from '@/components/floating-side-panel';
import { LiveStatusBadge } from '@/components/live-status-badge';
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
import { useLiveSync } from '@/hooks/use-live-sync';
import { dashboard } from '@/routes';
import type {
    ZenbaseApp,
    ZenbasePushOverview,
    ZenbasePushSettings,
} from '@/types';

type SnippetTab = 'js' | 'dart' | 'rest' | 'function' | 'unifiedpush';
type TestTargetType = 'all' | 'topic' | 'token' | 'user_id';

function getXsrfToken(): string {
    const match = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]*)/);
    return match ? decodeURIComponent(match[1]) : '';
}

export default function ClientAppPush({
    app,
    apiBaseUrl,
    pushKey,
    pushSettings,
    accountMaxDevices = 100,
    pushOverview,
    pushServer,
    unifiedPushBaseUrl,
}: {
    app: ZenbaseApp;
    apiBaseUrl: string;
    pushKey: string;
    pushSettings: ZenbasePushSettings;
    accountMaxDevices?: number;
    pushOverview: ZenbasePushOverview;
    pushServer: { configured: boolean; online: boolean };
    unifiedPushBaseUrl: string;
}) {
    const form = useForm({
        enabled: pushSettings.enabled,
        require_auth_to_register: pushSettings.require_auth_to_register,
        allow_secret_key_send: pushSettings.allow_secret_key_send,
        allow_public_key_send: pushSettings.allow_public_key_send,
        allow_web_push: pushSettings.allow_web_push,
        allow_ws_push: pushSettings.allow_ws_push,
        allow_unifiedpush: pushSettings.allow_unifiedpush,
        default_ttl_seconds: pushSettings.default_ttl_seconds,
        max_devices: pushSettings.max_devices,
        vapid_subject: pushSettings.vapid_subject,
    });

    const [revealPushKey, setRevealPushKey] = useState(false);
    const [copiedField, setCopiedField] = useState<string | null>(null);
    const [activeSnippet, setActiveSnippet] = useState<SnippetTab>('js');
    const [sidePanel, setSidePanel] = useState<
        'test' | 'history' | 'snippets' | null
    >(null);
    const [liveEnabled, setLiveEnabled] = useState(false);

    const liveSync = useLiveSync({
        enabled: liveEnabled,
        tokenUrl: `/dashboard/apps/${app.id}/dashboard-realtime/token`,
        channels: ['broadcast:push'],
        onlyProps: ['pushOverview'],
        throttleMs: 1000,
        fallbackPollMs: 15000,
    });

    // Test console state
    const [targetType, setTargetType] = useState<TestTargetType>('all');
    const [targetValue, setTargetValue] = useState('');
    const [testTitle, setTestTitle] = useState(`Test Push — ${app.name}`);
    const [testBody, setTestBody] = useState(
        'Notification souveraine envoyée depuis Zenbase Push.',
    );
    const [testClickAction, setTestClickAction] = useState('/');
    const [testDataJson, setTestDataJson] = useState('{"source":"dashboard"}');
    const [sendingTest, setSendingTest] = useState(false);
    const [testError, setTestError] = useState<string | null>(null);
    const [testReport, setTestReport] = useState<Record<
        string,
        unknown
    > | null>(null);

    const copyText = async (key: string, value: string) => {
        await navigator.clipboard.writeText(value);
        setCopiedField(key);
        setTimeout(() => setCopiedField(null), 1800);
    };

    const handleSaveSettings = (event: FormEvent) => {
        event.preventDefault();
        form.put(updatePushSettings.url(app), { preserveScroll: true });
    };

    const handleRegeneratePushKey = () => {
        router.post(regeneratePushKey.url(app), {}, { preserveScroll: true });
    };

    const handleRegenerateVapid = () => {
        router.post(regenerateVapidKeys.url(app), {}, { preserveScroll: true });
    };

    const handleDeleteDevice = (deviceId: string) => {
        router.delete(destroyDevice.url({ app: app.id, deviceId }), {
            preserveScroll: true,
        });
    };

    const handleSendTest = async (event: FormEvent) => {
        event.preventDefault();
        setTestError(null);
        setTestReport(null);

        let parsedData: Record<string, unknown> = {};
        try {
            const parsed = JSON.parse(testDataJson || '{}') as unknown;
            if (
                parsed &&
                typeof parsed === 'object' &&
                !Array.isArray(parsed)
            ) {
                parsedData = parsed as Record<string, unknown>;
            } else {
                throw new Error('Le champ `data` doit être un objet JSON.');
            }
        } catch (err) {
            setTestError(err instanceof Error ? err.message : 'JSON invalide.');
            return;
        }

        setSendingTest(true);
        try {
            const res = await fetch(sendTestNotification.url(app), {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-XSRF-TOKEN': getXsrfToken(),
                },
                credentials: 'same-origin',
                body: JSON.stringify({
                    target_type: targetType,
                    target_value:
                        targetType === 'all' ? null : targetValue.trim(),
                    title: testTitle.trim(),
                    body: testBody.trim(),
                    click_action: testClickAction.trim() || null,
                    data: parsedData,
                    priority: 'high',
                }),
            });

            const json = (await res.json()) as {
                data: Record<string, unknown> | null;
                error: string | null;
            };

            if (!res.ok || !json.data) {
                setTestError(json.error ?? "Échec lors de l'envoi test.");
            } else {
                setTestReport(json.data);
                router.reload({ only: ['pushOverview'] });
            }
        } catch (err) {
            setTestError(err instanceof Error ? err.message : 'Erreur réseau.');
        } finally {
            setSendingTest(false);
        }
    };

    const originUrl = apiBaseUrl.replace(/\/api\/v1$/, '');
    const maskedPushKey = `${pushKey.slice(0, 16)}••••••••••••••••••••${pushKey.slice(-4)}`;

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

// 1. Enregistrer l'appareil (Web Push VAPID auto si navigateur, sinon WS Store & Forward)
const { data: device } = await zb.push.getToken({
  serviceWorkerPath: '/zenbase-sw.js',
  deviceName: 'Chrome Web',
});

// 2. S'abonner à un topic (comme FCM)
await zb.push.subscribeToTopic('orders');

// 3. Recevoir en direct + rejouer automatiquement les messages manqués hors-ligne
const stop = await zb.push.onMessage((msg) => {
  console.log(msg.notification.title, msg.notification.body, msg.data);
});`,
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

// 1. Obtenir le token souverain zb_push_... (persisté automatiquement si tokenStorage configuré)
final res = await zb.push.getToken(deviceName: 'Flutter Android');
print('Push Token: \${res.data?.token}');

// 2. S'abonner à un topic
await zb.push.subscribeToTopic('orders');

// 3. Écouter en direct + replay Store & Forward hors-ligne
await zb.push.startListening();
zb.push.onMessage.listen((msg) {
  print('\${msg.notification.title}: \${msg.notification.body}');
});`,
        },
        rest: {
            language: 'bash',
            code: `# Envoi depuis n'importe quel backend / package tiers avec la clé Push dédiée uniquement
curl -X POST "${apiBaseUrl}/push/send" \\
  -H "Content-Type: application/json" \\
  -H "X-Zenbase-Push-Key: ${revealPushKey ? pushKey : 'VOTRE_CLE_ZB_PUSH_KEY'}" \\
  -d '{
    "to": { "topic": "orders" },
    "notification": {
      "title": "Nouvelle commande #42",
      "body": "Paiement de 49,00 EUR confirmé",
      "click_action": "/orders/42"
    },
    "data": { "order_id": "42" },
    "priority": "high",
    "ttl": 86400
  }'`,
        },
        function: {
            language: 'php',
            code: `<?php

return function (array $event, object $context) {
    // Envoyer à un topic (tous les appareils abonnés)
    $report = $context->push->sendToTopic(
        topic: 'orders',
        title: 'Commande #' . ($event['order_id'] ?? '42'),
        body: 'Votre commande est prête.',
        data: ['order_id' => $event['order_id'] ?? '42'],
    );

    // Ou envoyer à tous les appareils d'un utilisateur connecté
    if ($context->auth->check()) {
        $context->push->sendToUser(
            userId: (string) $context->auth->id(),
            title: 'Confirmation reçue',
            body: 'Merci pour votre achat !',
        );
    }

    return $report;
};`,
        },
        unifiedpush: {
            language: 'bash',
            code: `# 1. Découverte UnifiedPush (spec v1)
curl "${unifiedPushBaseUrl}/zb_push_VOTRE_DEVICE_TOKEN"
# => {"unifiedpush":{"version":1}}

# 2. Envoi d'un push standard UnifiedPush depuis n'importe quel serveur compatible
curl -X POST "${unifiedPushBaseUrl}/zb_push_VOTRE_DEVICE_TOKEN" \\
  -H "Content-Type: application/json" \\
  -d '{"title":"Alerte","message":"Livré via passerelle souveraine Zenbase UnifiedPush"}'`,
        },
    };

    return (
        <>
            <Head title={`Push Notifications — ${app.name}`} />

            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                    <div className="space-y-1">
                        <div className="flex items-center gap-2.5">
                            <Bell className="size-6 text-primary" />
                            <h1 className="text-2xl font-bold tracking-tight">
                                Zenbase Push (100 % Souverain)
                            </h1>
                            <Badge
                                variant={
                                    pushSettings.enabled
                                        ? 'default'
                                        : 'secondary'
                                }
                                className={
                                    pushSettings.enabled
                                        ? 'gap-1.5 bg-emerald-500/15 text-emerald-700 hover:bg-emerald-500/15 dark:text-emerald-300'
                                        : 'gap-1.5'
                                }
                            >
                                <span
                                    className={`size-1.5 rounded-full ${
                                        pushSettings.enabled
                                            ? 'bg-emerald-500'
                                            : 'bg-muted-foreground/60'
                                    }`}
                                />
                                {pushSettings.enabled ? 'Activé' : 'Désactivé'}
                            </Badge>
                        </div>
                        <p className="text-sm text-muted-foreground">
                            Service de notifications push autonome façon FCM :
                            clé serveur dédiée, Web Push VAPID sans compte
                            tiers, Store &amp; Forward WebSocket/SSE et
                            passerelle UnifiedPush.
                        </p>
                    </div>

                    <div className="flex flex-wrap items-center gap-2">
                        <LiveStatusBadge
                            enabled={liveEnabled}
                            status={liveSync.status}
                            lastUpdatedAt={liveSync.lastUpdatedAt}
                            isReloading={liveSync.isReloading}
                            onToggle={() => setLiveEnabled((prev) => !prev)}
                        />
                        <Button
                            type="button"
                            size="sm"
                            onClick={() => setSidePanel('test')}
                        >
                            <Send className="mr-1.5 size-4" />
                            Envoyer un test
                        </Button>
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            onClick={() => setSidePanel('history')}
                        >
                            <History className="mr-1.5 size-4 text-emerald-600 dark:text-emerald-400" />
                            Historique ({pushOverview.recent_messages.length})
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
                            asChild
                        >
                            <a href={downloadServiceWorker.url(app)}>
                                <Download className="mr-1.5 size-4" />
                                zenbase-sw.js
                            </a>
                        </Button>
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            onClick={() =>
                                router.reload({
                                    only: ['pushOverview', 'pushServer'],
                                })
                            }
                        >
                            <RefreshCw className="mr-1.5 size-4" />
                            Actualiser
                        </Button>
                    </div>
                </div>

                {!pushServer.configured && (
                    <Card className="border-amber-500/40 bg-amber-500/5">
                        <CardContent className="flex items-start gap-3 pt-6 text-sm">
                            <AlertTriangle className="mt-0.5 size-5 shrink-0 text-amber-500" />
                            <div className="space-y-1">
                                <p className="font-semibold">
                                    Serveur Node.js Realtime/Push non configuré
                                </p>
                                <p className="text-muted-foreground">
                                    Les notifications restent enregistrées en
                                    file Store &amp; Forward (SQLite), mais la
                                    livraison instantanée WS/SSE et Web Push
                                    VAPID nécessite{' '}
                                    <code>ZENBASE_REALTIME_ENABLED=true</code>{' '}
                                    et le service <code>realtime/</code> actif.
                                </p>
                            </div>
                        </CardContent>
                    </Card>
                )}

                {/* KPIs */}
                <div className="grid gap-3 sm:grid-cols-2 md:grid-cols-4">
                    <Card className="gap-1 py-3">
                        <CardHeader className="gap-1 px-4">
                            <CardDescription className="text-xs">
                                Appareils enregistrés
                            </CardDescription>
                            <CardTitle className="flex items-center gap-2 text-lg">
                                <Smartphone className="size-4 text-primary" />
                                {pushOverview.stats.devices_count} /{' '}
                                {pushSettings.max_devices}
                            </CardTitle>
                        </CardHeader>
                        <CardContent className="px-4 text-xs text-muted-foreground">
                            Tokens souverains <code>zb_push_...</code>
                        </CardContent>
                    </Card>

                    <Card className="gap-1 py-3">
                        <CardHeader className="gap-1 px-4">
                            <CardDescription className="text-xs">
                                Topics actifs
                            </CardDescription>
                            <CardTitle className="flex items-center gap-2 text-lg">
                                <Tag className="size-4 text-primary" />
                                {pushOverview.stats.topics_count}
                            </CardTitle>
                        </CardHeader>
                        <CardContent className="px-4 text-xs text-muted-foreground">
                            Canaux de diffusion thématiques
                        </CardContent>
                    </Card>

                    <Card className="gap-1 py-3">
                        <CardHeader className="gap-1 px-4">
                            <CardDescription className="text-xs">
                                Livrés / En attente
                            </CardDescription>
                            <CardTitle className="text-lg">
                                {pushOverview.stats.delivered_count} /{' '}
                                {pushOverview.stats.queued_count}
                            </CardTitle>
                        </CardHeader>
                        <CardContent className="px-4 text-xs text-muted-foreground">
                            Échecs : {pushOverview.stats.failed_count}
                        </CardContent>
                    </Card>

                    <Card className="gap-1 py-3">
                        <CardHeader className="gap-1 px-4">
                            <CardDescription className="text-xs">
                                Moteur Push Node.js
                            </CardDescription>
                            <CardTitle className="flex items-center gap-2 text-lg">
                                {pushServer.online ? (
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
                            WebSocket, SSE &amp; Web Push VAPID
                        </CardContent>
                    </Card>
                </div>

                {/* Dedicated Push Server Key & VAPID Keys */}
                <Card>
                    <CardHeader>
                        <CardTitle className="flex items-center gap-2">
                            <KeyRound className="size-5 text-primary" />
                            Identifiants souverains Push (Clé dédiée &amp;
                            VAPID)
                        </CardTitle>
                        <CardDescription>
                            Partagez uniquement la clé{' '}
                            <code>zb_push_key_...</code> à vos backends ou
                            packages tiers : elle n&apos;autorise que
                            l&apos;envoi de notifications (aucun accès DB/Auth).
                        </CardDescription>
                    </CardHeader>
                    <CardContent className="grid gap-4 md:grid-cols-2">
                        <div className="space-y-2 rounded-lg border p-3.5">
                            <div className="flex items-center justify-between">
                                <Label className="text-xs font-semibold tracking-wide text-muted-foreground uppercase">
                                    Clé serveur Push dédiée (X-Zenbase-Push-Key)
                                </Label>
                                <div className="flex gap-1">
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        size="icon"
                                        className="size-7"
                                        onClick={() =>
                                            setRevealPushKey((v) => !v)
                                        }
                                    >
                                        {revealPushKey ? (
                                            <EyeOff className="size-3.5" />
                                        ) : (
                                            <Eye className="size-3.5" />
                                        )}
                                    </Button>
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        size="icon"
                                        className="size-7"
                                        onClick={() =>
                                            void copyText('push_key', pushKey)
                                        }
                                    >
                                        {copiedField === 'push_key' ? (
                                            <Check className="size-3.5 text-emerald-500" />
                                        ) : (
                                            <Copy className="size-3.5" />
                                        )}
                                    </Button>
                                </div>
                            </div>
                            <p className="rounded bg-muted px-2.5 py-1.5 font-mono text-xs break-all">
                                {revealPushKey ? pushKey : maskedPushKey}
                            </p>
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                onClick={handleRegeneratePushKey}
                            >
                                <RefreshCw className="mr-1.5 size-3.5" />
                                Régénérer la clé Push
                            </Button>
                        </div>

                        <div className="space-y-2 rounded-lg border p-3.5">
                            <div className="flex items-center justify-between">
                                <Label className="text-xs font-semibold tracking-wide text-muted-foreground uppercase">
                                    Clé publique VAPID (Web Push navigateur/PWA)
                                </Label>
                                {pushSettings.vapid_public_key && (
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        size="icon"
                                        className="size-7"
                                        onClick={() =>
                                            void copyText(
                                                'vapid',
                                                pushSettings.vapid_public_key ??
                                                    '',
                                            )
                                        }
                                    >
                                        {copiedField === 'vapid' ? (
                                            <Check className="size-3.5 text-emerald-500" />
                                        ) : (
                                            <Copy className="size-3.5" />
                                        )}
                                    </Button>
                                )}
                            </div>
                            <p className="rounded bg-muted px-2.5 py-1.5 font-mono text-xs break-all">
                                {pushSettings.vapid_public_key ??
                                    "Sera générée automatiquement à l'activation de Zenbase Push."}
                            </p>
                            <div className="flex flex-wrap gap-2">
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    onClick={handleRegenerateVapid}
                                >
                                    <RefreshCw className="mr-1.5 size-3.5" />
                                    {pushSettings.vapid_public_key
                                        ? 'Régénérer paire VAPID'
                                        : 'Générer paire VAPID'}
                                </Button>
                            </div>
                        </div>
                    </CardContent>
                </Card>

                {/* Settings + Registered Devices */}
                <div className="grid gap-6 lg:grid-cols-2">
                    <Card>
                        <CardHeader>
                            <CardTitle className="flex items-center gap-2">
                                <ShieldCheck className="size-5 text-primary" />
                                Configuration Zenbase Push
                            </CardTitle>
                            <CardDescription>
                                Transports autorisés, politique de sécurité
                                d&apos;envoi et rétention Store &amp; Forward.
                            </CardDescription>
                        </CardHeader>
                        <CardContent>
                            <form
                                onSubmit={handleSaveSettings}
                                className="space-y-4"
                            >
                                <ServiceActivationToggle
                                    id="push-enabled"
                                    icon={Bell}
                                    title={`Activer Zenbase Push pour ${app.name}`}
                                    description="Active les endpoints d'enregistrement, topics, Store & Forward et l'envoi de notifications."
                                    checked={form.data.enabled}
                                    savedChecked={pushSettings.enabled}
                                    onCheckedChange={(checked) =>
                                        form.setData('enabled', checked)
                                    }
                                    activeLabel="Activé"
                                    inactiveLabel="Désactivé"
                                />

                                <div className="grid gap-2.5 sm:grid-cols-2">
                                    <label className="flex items-start gap-2.5 rounded-md border p-3 text-sm">
                                        <Checkbox
                                            checked={form.data.allow_web_push}
                                            onCheckedChange={(checked) =>
                                                form.setData(
                                                    'allow_web_push',
                                                    Boolean(checked),
                                                )
                                            }
                                        />
                                        <span>
                                            <span className="font-medium">
                                                Web Push VAPID
                                            </span>
                                            <span className="block text-xs text-muted-foreground">
                                                Navigateurs &amp; PWA (onglet
                                                fermé)
                                            </span>
                                        </span>
                                    </label>

                                    <label className="flex items-start gap-2.5 rounded-md border p-3 text-sm">
                                        <Checkbox
                                            checked={form.data.allow_ws_push}
                                            onCheckedChange={(checked) =>
                                                form.setData(
                                                    'allow_ws_push',
                                                    Boolean(checked),
                                                )
                                            }
                                        />
                                        <span>
                                            <span className="font-medium">
                                                WS / SSE Store &amp; Forward
                                            </span>
                                            <span className="block text-xs text-muted-foreground">
                                                Flutter, Desktop, Android, IoT
                                            </span>
                                        </span>
                                    </label>

                                    <label className="flex items-start gap-2.5 rounded-md border p-3 text-sm">
                                        <Checkbox
                                            checked={
                                                form.data.allow_unifiedpush
                                            }
                                            onCheckedChange={(checked) =>
                                                form.setData(
                                                    'allow_unifiedpush',
                                                    Boolean(checked),
                                                )
                                            }
                                        />
                                        <span>
                                            <span className="font-medium">
                                                Passerelle UnifiedPush
                                            </span>
                                            <span className="block text-xs text-muted-foreground">
                                                Endpoint standard{' '}
                                                <code>/up/</code>
                                            </span>
                                        </span>
                                    </label>

                                    <label className="flex items-start gap-2.5 rounded-md border p-3 text-sm">
                                        <Checkbox
                                            checked={
                                                form.data
                                                    .require_auth_to_register
                                            }
                                            onCheckedChange={(checked) =>
                                                form.setData(
                                                    'require_auth_to_register',
                                                    Boolean(checked),
                                                )
                                            }
                                        />
                                        <span>
                                            <span className="font-medium">
                                                Auth requise à
                                                l&apos;enregistrement
                                            </span>
                                            <span className="block text-xs text-muted-foreground">
                                                Exige un <code>zb_token_</code>
                                            </span>
                                        </span>
                                    </label>

                                    <label className="flex items-start gap-2.5 rounded-md border p-3 text-sm">
                                        <Checkbox
                                            checked={
                                                form.data.allow_secret_key_send
                                            }
                                            onCheckedChange={(checked) =>
                                                form.setData(
                                                    'allow_secret_key_send',
                                                    Boolean(checked),
                                                )
                                            }
                                        />
                                        <span>
                                            <span className="font-medium">
                                                Autoriser aussi zb_sec_
                                            </span>
                                            <span className="block text-xs text-muted-foreground">
                                                En plus de{' '}
                                                <code>zb_push_key_</code>
                                            </span>
                                        </span>
                                    </label>

                                    <label className="flex items-start gap-2.5 rounded-md border p-3 text-sm">
                                        <Checkbox
                                            checked={
                                                form.data.allow_public_key_send
                                            }
                                            onCheckedChange={(checked) =>
                                                form.setData(
                                                    'allow_public_key_send',
                                                    Boolean(checked),
                                                )
                                            }
                                        />
                                        <span>
                                            <span className="font-medium">
                                                Autoriser envoi zb_pub_
                                            </span>
                                            <span className="block text-xs text-muted-foreground">
                                                Non recommandé en production
                                            </span>
                                        </span>
                                    </label>
                                </div>

                                <div className="grid gap-3 sm:grid-cols-2">
                                    <div className="space-y-1.5">
                                        <Label htmlFor="push-ttl">
                                            TTL par défaut (secondes)
                                        </Label>
                                        <Input
                                            id="push-ttl"
                                            type="number"
                                            min={60}
                                            max={2419200}
                                            value={
                                                form.data.default_ttl_seconds
                                            }
                                            onChange={(e) =>
                                                form.setData(
                                                    'default_ttl_seconds',
                                                    Number(e.target.value),
                                                )
                                            }
                                        />
                                    </div>
                                    <div className="space-y-1.5">
                                        <Label htmlFor="push-max-devices">
                                            Quota appareils max
                                        </Label>
                                        <Input
                                            id="push-max-devices"
                                            type="number"
                                            min={1}
                                            max={accountMaxDevices}
                                            value={form.data.max_devices}
                                            onChange={(e) =>
                                                form.setData(
                                                    'max_devices',
                                                    Math.min(
                                                        accountMaxDevices,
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
                                                {accountMaxDevices.toLocaleString(
                                                    'fr-FR',
                                                )}
                                            </span>{' '}
                                            appareil(s) par app.
                                        </p>
                                        {form.errors.max_devices && (
                                            <p className="text-xs text-red-500">
                                                {form.errors.max_devices}
                                            </p>
                                        )}
                                    </div>
                                </div>

                                <div className="space-y-1.5">
                                    <Label htmlFor="vapid-subject">
                                        Sujet VAPID (mailto: ou https://)
                                    </Label>
                                    <Input
                                        id="vapid-subject"
                                        value={form.data.vapid_subject}
                                        onChange={(e) =>
                                            form.setData(
                                                'vapid_subject',
                                                e.target.value,
                                            )
                                        }
                                    />
                                </div>

                                <div className="flex justify-end pt-1">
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

                    {/* Registered Devices */}
                    <Card>
                        <CardHeader>
                            <CardTitle className="flex items-center gap-2">
                                <Smartphone className="size-5 text-primary" />
                                Appareils enregistrés (
                                {pushOverview.devices.length})
                            </CardTitle>
                            <CardDescription>
                                Topics actifs :{' '}
                                {pushOverview.topics.length > 0
                                    ? pushOverview.topics
                                          .map(
                                              (t) =>
                                                  `${t.topic} (${t.subscribers_count})`,
                                          )
                                          .join(', ')
                                    : 'aucun'}
                            </CardDescription>
                        </CardHeader>
                        <CardContent className="space-y-2">
                            {pushOverview.devices.length === 0 ? (
                                <p className="py-6 text-center text-sm text-muted-foreground">
                                    Aucun appareil enregistré pour le moment.
                                </p>
                            ) : (
                                pushOverview.devices.map((device) => (
                                    <div
                                        key={device.id}
                                        className="flex items-center justify-between gap-3 rounded-md border p-3 text-xs"
                                    >
                                        <div className="min-w-0 space-y-1">
                                            <div className="flex flex-wrap items-center gap-1.5">
                                                <Badge variant="outline">
                                                    {device.platform}
                                                </Badge>
                                                <span className="font-semibold">
                                                    {device.device_name ??
                                                        'Appareil sans nom'}
                                                </span>
                                                <span className="text-muted-foreground">
                                                    ack #{device.last_seq_acked}
                                                </span>
                                            </div>
                                            <p className="truncate font-mono text-[11px] text-muted-foreground">
                                                {device.token}
                                            </p>
                                            {device.topics.length > 0 && (
                                                <div className="flex flex-wrap gap-1">
                                                    {device.topics.map((t) => (
                                                        <Badge
                                                            key={t}
                                                            variant="secondary"
                                                            className="text-[10px]"
                                                        >
                                                            #{t}
                                                        </Badge>
                                                    ))}
                                                </div>
                                            )}
                                        </div>
                                        <Button
                                            type="button"
                                            variant="ghost"
                                            size="icon"
                                            onClick={() =>
                                                handleDeleteDevice(device.id)
                                            }
                                        >
                                            <Trash2 className="size-4 text-destructive" />
                                        </Button>
                                    </div>
                                ))
                            )}
                        </CardContent>
                    </Card>
                </div>
            </div>

            {/* Panneau latéral flottant : Console test, Historique & Intégration SDK */}
            <FloatingSidePanel
                open={sidePanel !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setSidePanel(null);
                    }
                }}
                storageKey="push-drawer"
                defaultWidth={620}
                icon={
                    sidePanel === 'history' ? (
                        <History className="size-4" />
                    ) : sidePanel === 'snippets' ? (
                        <Code2 className="size-4" />
                    ) : (
                        <Send className="size-4" />
                    )
                }
                title={
                    sidePanel === 'history'
                        ? `Historique des livraisons (${pushOverview.recent_messages.length})`
                        : sidePanel === 'snippets'
                          ? 'Intégration SDK & Packages tiers'
                          : "Console d'envoi test"
                }
                description={
                    sidePanel === 'history'
                        ? 'Suivi Store & Forward : queued → delivered → acked.'
                        : sidePanel === 'snippets'
                          ? 'Connectez vos apps Web, PWA, Flutter, backends externes ou apps UnifiedPush.'
                          : 'Envoyez immédiatement une notification vers un appareil, un topic, un utilisateur ou tous les appareils enregistrés.'
                }
                headerExtra={
                    <div className="grid grid-cols-3 rounded-lg border bg-muted/40 p-0.5 text-xs">
                        <button
                            type="button"
                            onClick={() => setSidePanel('test')}
                            className={`rounded-md px-2.5 py-1.5 font-medium transition ${
                                sidePanel === 'test'
                                    ? 'bg-background text-foreground shadow-xs'
                                    : 'text-muted-foreground hover:text-foreground'
                            }`}
                        >
                            Envoi test
                        </button>
                        <button
                            type="button"
                            onClick={() => setSidePanel('history')}
                            className={`rounded-md px-2.5 py-1.5 font-medium transition ${
                                sidePanel === 'history'
                                    ? 'bg-background text-foreground shadow-xs'
                                    : 'text-muted-foreground hover:text-foreground'
                            }`}
                        >
                            Historique ({pushOverview.recent_messages.length})
                        </button>
                        <button
                            type="button"
                            onClick={() => setSidePanel('snippets')}
                            className={`rounded-md px-2.5 py-1.5 font-medium transition ${
                                sidePanel === 'snippets'
                                    ? 'bg-background text-foreground shadow-xs'
                                    : 'text-muted-foreground hover:text-foreground'
                            }`}
                        >
                            Intégration
                        </button>
                    </div>
                }
            >
                {sidePanel === 'test' && (
                    <form onSubmit={handleSendTest} className="space-y-4">
                        <div className="flex flex-wrap gap-1.5">
                            {(
                                [
                                    ['all', 'Tous les appareils'],
                                    ['topic', 'Topic'],
                                    ['token', 'Token appareil'],
                                    ['user_id', 'User ID'],
                                ] as const
                            ).map(([type, label]) => (
                                <Button
                                    key={type}
                                    type="button"
                                    size="sm"
                                    variant={
                                        targetType === type
                                            ? 'default'
                                            : 'outline'
                                    }
                                    onClick={() => setTargetType(type)}
                                >
                                    {label}
                                </Button>
                            ))}
                        </div>

                        {targetType !== 'all' && (
                            <div className="space-y-1.5">
                                <Label>
                                    {targetType === 'topic'
                                        ? 'Nom du topic (ex: orders)'
                                        : targetType === 'token'
                                          ? 'Token appareil (zb_push_...)'
                                          : 'UUID utilisateur tenant'}
                                </Label>
                                <Input
                                    value={targetValue}
                                    onChange={(e) =>
                                        setTargetValue(e.target.value)
                                    }
                                    className="font-mono text-xs"
                                    required
                                />
                            </div>
                        )}

                        <div className="space-y-1.5">
                            <Label htmlFor="test-title">Titre</Label>
                            <Input
                                id="test-title"
                                value={testTitle}
                                onChange={(e) => setTestTitle(e.target.value)}
                                required
                            />
                        </div>

                        <div className="space-y-1.5">
                            <Label htmlFor="test-body">Message</Label>
                            <Input
                                id="test-body"
                                value={testBody}
                                onChange={(e) => setTestBody(e.target.value)}
                                required
                            />
                        </div>

                        <div className="grid gap-3 sm:grid-cols-2">
                            <div className="space-y-1.5">
                                <Label htmlFor="test-click">
                                    URL au clic (click_action)
                                </Label>
                                <Input
                                    id="test-click"
                                    value={testClickAction}
                                    onChange={(e) =>
                                        setTestClickAction(e.target.value)
                                    }
                                />
                            </div>
                            <div className="space-y-1.5">
                                <Label htmlFor="test-data">
                                    Données JSON (data)
                                </Label>
                                <Input
                                    id="test-data"
                                    value={testDataJson}
                                    onChange={(e) =>
                                        setTestDataJson(e.target.value)
                                    }
                                    className="font-mono text-xs"
                                />
                            </div>
                        </div>

                        {testError && (
                            <p className="rounded-md border border-destructive/40 bg-destructive/10 px-3 py-2 text-xs text-destructive">
                                {testError}
                            </p>
                        )}

                        {testReport && (
                            <div className="rounded-md border border-emerald-500/30 bg-emerald-500/5 p-3 font-mono text-xs">
                                <p className="mb-1 font-semibold text-emerald-600 dark:text-emerald-400">
                                    Notification traitée :
                                </p>
                                <pre className="overflow-x-auto">
                                    {JSON.stringify(testReport, null, 2)}
                                </pre>
                            </div>
                        )}

                        <div className="flex justify-end">
                            <Button
                                type="submit"
                                disabled={sendingTest || !pushSettings.enabled}
                            >
                                <Send className="mr-1.5 size-4" />
                                Envoyer la notification test
                            </Button>
                        </div>
                    </form>
                )}

                {sidePanel === 'history' && (
                    <div className="space-y-2">
                        {pushOverview.recent_messages.length === 0 ? (
                            <p className="py-10 text-center text-sm text-muted-foreground">
                                Aucune notification envoyée pour le moment.
                            </p>
                        ) : (
                            pushOverview.recent_messages.map((msg) => (
                                <div
                                    key={msg.id}
                                    className="space-y-1 rounded-md border p-3 text-xs"
                                >
                                    <div className="flex items-center justify-between gap-2">
                                        <span className="font-semibold">
                                            #{msg.seq}{' '}
                                            {msg.notification.title ??
                                                '(Data only)'}
                                        </span>
                                        <div className="flex items-center gap-1.5">
                                            {msg.transport_used && (
                                                <Badge
                                                    variant="outline"
                                                    className="text-[10px]"
                                                >
                                                    {msg.transport_used}
                                                </Badge>
                                            )}
                                            <Badge
                                                variant={
                                                    msg.status === 'failed'
                                                        ? 'destructive'
                                                        : msg.status ===
                                                                'acked' ||
                                                            msg.status ===
                                                                'delivered'
                                                          ? 'default'
                                                          : 'secondary'
                                                }
                                                className="text-[10px]"
                                            >
                                                {msg.status}
                                            </Badge>
                                        </div>
                                    </div>
                                    {msg.notification.body && (
                                        <p className="text-muted-foreground">
                                            {msg.notification.body}
                                        </p>
                                    )}
                                    <p className="truncate font-mono text-[10px] text-muted-foreground">
                                        {msg.device_token}
                                    </p>
                                </div>
                            ))
                        )}
                    </div>
                )}

                {sidePanel === 'snippets' && (
                    <div className="space-y-4">
                        <div className="flex flex-wrap gap-1.5">
                            {(
                                [
                                    ['js', 'JS / TS SDK'],
                                    ['dart', 'Dart / Flutter'],
                                    ['rest', 'HTTP (Clé Push)'],
                                    ['function', 'Web Function'],
                                    ['unifiedpush', 'UnifiedPush'],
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

ClientAppPush.layout = {
    breadcrumbs: [
        {
            title: 'Mes Applications',
            href: dashboard(),
        },
        {
            title: 'Push Notifications',
            href: '#',
        },
    ],
};
