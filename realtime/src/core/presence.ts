import type { PresenceMember, TokenUserClaim } from '../types.js';

export class PresenceStore {
    // internalRoomKey -> (connectionId -> PresenceMember)
    private readonly rooms = new Map<string, Map<string, PresenceMember>>();

    public track(
        internalRoomKey: string,
        connectionId: string,
        user: TokenUserClaim | null,
        state: Record<string, unknown>,
    ): { action: 'join' | 'update'; member: PresenceMember } {
        let room = this.rooms.get(internalRoomKey);

        if (!room) {
            room = new Map<string, PresenceMember>();
            this.rooms.set(internalRoomKey, room);
        }

        const existing = room.get(connectionId);
        const key = user?.id ?? connectionId;

        if (existing) {
            const updated: PresenceMember = {
                ...existing,
                state,
            };
            room.set(connectionId, updated);

            return { action: 'update', member: updated };
        }

        const member: PresenceMember = {
            key,
            connection_id: connectionId,
            user,
            state,
            joined_at: new Date().toISOString(),
        };
        room.set(connectionId, member);

        return { action: 'join', member };
    }

    public untrack(internalRoomKey: string, connectionId: string): PresenceMember | null {
        const room = this.rooms.get(internalRoomKey);

        if (!room) {
            return null;
        }

        const member = room.get(connectionId) ?? null;

        if (member) {
            room.delete(connectionId);
            if (room.size === 0) {
                this.rooms.delete(internalRoomKey);
            }
        }

        return member;
    }

    public list(internalRoomKey: string): PresenceMember[] {
        const room = this.rooms.get(internalRoomKey);

        return room ? Array.from(room.values()) : [];
    }

    public countForApp(appId: string): number {
        const prefix = `app:${appId}:presence:`;
        let total = 0;

        for (const [roomKey, members] of this.rooms.entries()) {
            if (roomKey.startsWith(prefix)) {
                total += members.size;
            }
        }

        return total;
    }
}
