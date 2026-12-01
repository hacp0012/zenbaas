import { Radio, WifiOff } from 'lucide-react';
import { Button } from '@/components/ui/button';
import type { LiveSyncStatus } from '@/hooks/use-live-sync';

export function LiveStatusBadge({
    enabled,
    status,
    lastUpdatedAt,
    isReloading = false,
    onToggle,
    label = 'Live',
}: {
    enabled: boolean;
    status: LiveSyncStatus;
    lastUpdatedAt?: Date | null;
    isReloading?: boolean;
    onToggle: () => void;
    label?: string;
}) {
    const formattedTime = lastUpdatedAt
        ? lastUpdatedAt.toLocaleTimeString('fr-FR', {
              hour: '2-digit',
              minute: '2-digit',
              second: '2-digit',
          })
        : null;

    const statusDescription =
        !enabled || status === 'off'
            ? 'Mode temps réel désactivé (cliquez pour activer)'
            : status === 'live'
              ? `Connecté en temps réel (WebSocket)${formattedTime ? ` · Dernière MAJ ${formattedTime}` : ''}`
              : status === 'polling'
                ? `Synchronisation automatique active (fallback)${formattedTime ? ` · Dernière MAJ ${formattedTime}` : ''}`
                : status === 'connecting'
                  ? 'Connexion au serveur Realtime en cours...'
                  : 'Serveur Realtime hors ligne — utilisez le bouton Refresh';

    return (
        <Button
            type="button"
            size="sm"
            variant={enabled ? 'outline' : 'outline'}
            onClick={onToggle}
            title={statusDescription}
            className={
                enabled && status === 'live'
                    ? 'border-emerald-500/50 bg-emerald-500/10 text-emerald-700 hover:bg-emerald-500/15 dark:text-emerald-300'
                    : enabled && status === 'polling'
                      ? 'border-sky-500/40 bg-sky-500/10 text-sky-700 hover:bg-sky-500/15 dark:text-sky-300'
                      : enabled && status === 'offline'
                        ? 'border-amber-500/40 bg-amber-500/10 text-amber-700 hover:bg-amber-500/15 dark:text-amber-300'
                        : ''
            }
        >
            {enabled && status === 'live' ? (
                <span className="relative mr-1.5 flex size-2">
                    <span className="absolute inline-flex h-full w-full animate-ping rounded-full bg-emerald-400 opacity-75" />
                    <span
                        className={`relative inline-flex size-2 rounded-full ${
                            isReloading ? 'bg-emerald-300' : 'bg-emerald-500'
                        }`}
                    />
                </span>
            ) : enabled && status === 'offline' ? (
                <WifiOff className="mr-1.5 size-3.5 text-amber-500" />
            ) : (
                <Radio
                    className={`mr-1.5 size-3.5 ${
                        enabled && status === 'connecting'
                            ? 'animate-pulse text-emerald-500'
                            : enabled && status === 'polling'
                              ? 'text-sky-500'
                              : 'text-muted-foreground'
                    }`}
                />
            )}
            <span>
                {!enabled
                    ? label
                    : status === 'live'
                      ? `${label} · ON`
                      : status === 'polling'
                        ? `${label} · Auto`
                        : status === 'connecting'
                          ? `${label}…`
                          : `${label} · Off`}
            </span>
        </Button>
    );
}
