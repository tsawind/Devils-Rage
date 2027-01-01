import { useCameras } from '@/composables/useCameras';
import { displayAlias } from '@/lib/alias';
import { signatureToast as toast } from '@/lib/signatureToast';
import { deleteMapConnection } from '@/map/actions/deleteMapConnection';
import { updateMapConnection } from '@/map/actions/updateMapConnection';
import type { MapStore } from '@/map/store/mapStore';
import type { TMapConnection } from '@/pages/maps';
import { watch } from 'vue';

function pipeName(store: MapStore, connection: TMapConnection): string {
    const end = (id: number) => {
        const system = store.systems.get(id);
        return displayAlias(system?.alias) || system?.solarsystem?.name || '?';
    };
    return `${end(connection.from_map_solarsystem_id)}↔${end(connection.to_map_solarsystem_id)}`;
}

/**
 * 29 Dec (Tsa: "Now you can see what a reduced hole looks like"): a camera saw its hole get smaller
 * after a jump. The map says so and offers to mark it; it never marks it by itself.
 */
export function useHoleShrunkToasts(store: MapStore): void {
    const { activations } = useCameras();
    // Two cameras on one hole say it once.
    const told = new Map<string, number>();
    watch(activations, (list) => {
        for (const item of list) {
            if (item.kind !== 'shrunk' || Date.now() - item.at > 60_000) continue;
            const hole = `${item.connectionId ?? ''}:${item.signatureId ?? ''}`;
            if (Math.abs(item.at - (told.get(hole) ?? 0)) < 60_000) continue;
            told.set(hole, item.at);
            const connection = item.connectionId === null ? undefined : store.connections.get(item.connectionId);
            const status = String(connection?.mass_status ?? 'fresh');
            const known = status === 'reduced' || status === 'critical';
            toast.warning(`◔ ${connection ? pipeName(store, connection) : 'A watched hole'} got smaller`, {
                description: known ? `Seen by ${item.cameraName}. It was marked ${status} already.` : `Seen by ${item.cameraName}, right after a jump: it looks reduced.`,
                action: connection && !known ? { label: 'Mark reduced', onClick: () => updateMapConnection(connection, { mass_status: 'reduced' }) } : undefined,
                duration: 20_000,
            });
        }
    });
}

type TWatching = { id: number; name: string; character: string | null; detect: boolean; blind_since?: string | null; map_connection_id: number | null; signature_id: number | null };

/**
 * Who else watches that hole, by character. 31 Dec: another camera of the same character (its
 * overview) left with it.
 */
export function stillWatching(cameras: readonly TWatching[], hole: { cameraId: number; connectionId: number | null; signatureId?: number | null }, character: string | null): string[] {
    const there = cameras.filter(
        (camera) =>
            camera.id !== hole.cameraId &&
            camera.detect &&
            !camera.blind_since &&
            (character === null || camera.character !== character) &&
            (hole.connectionId !== null ? camera.map_connection_id === hole.connectionId : camera.signature_id === (hole.signatureId ?? null)),
    );
    return [...new Set(there.map((camera) => camera.character ?? camera.name))];
}

/**
 * 30 Dec: a camera's hole left its picture (the pilot warped off, or a window covers it): nobody
 * watches that hole now, and it says so once. Everyone hears it: they may be counting on it.
 */
export function useHoleSightToasts(store: MapStore): void {
    const { activations, cameras } = useCameras();
    const told = new Set<number>();
    watch(activations, (list) => {
        for (const item of list) {
            if ((item.kind !== 'blind' && item.kind !== 'sighted' && item.kind !== 'left') || Date.now() - item.at > 60_000 || told.has(item.eventId)) continue;
            told.add(item.eventId);
            const connection = item.connectionId === null ? undefined : store.connections.get(item.connectionId);
            const hole = connection ? pipeName(store, connection) : 'The watched hole';
            if (item.kind === 'sighted') {
                toast.success(`👁 ${hole} is watched again`, { description: `${item.cameraName} has it back in view.`, duration: 8_000 });
                continue;
            }
            const camera = cameras.value.find((candidate) => candidate.id === item.cameraId);
            const who = camera?.character ?? item.cameraName;
            const others = stillWatching(cameras.value, item, camera?.character ?? null);
            // 31 Dec: gone to another system: that watch is turned off on their client.
            if (item.kind === 'left') {
                toast.warning(`🚶 ${who} left: ${hole} ${others.length ? 'is still watched' : "isn't watched now"}`, {
                    description: others.length ? `By ${others.join(', ')}. Watching is turned off on ${who}'s client.` : `Watching is turned off on ${who}'s client.`,
                    duration: others.length ? 8_000 : 20_000,
                });
                continue;
            }
            toast.warning(`🚫 ${who} doesn't see ${hole} any more`, {
                description: `The hole collapsed, they left the grid, or a window is over it. ${others.length ? `Still watching: ${others.join(', ')}.` : 'Nobody watches that hole now.'}`,
                // 31 Dec: it also looks like this when the hole collapses. Off the map, its watching turns off too.
                action: connection && others.length === 0 ? { label: 'It collapsed', onClick: () => deleteMapConnection(connection) } : undefined,
                duration: 20_000,
            });
        }
    });
}

/**
 * Patch 33: tell everyone on the map when the jump log marks a hole reduced or critical
 * (with Undo, which sets it back by hand), and when it says a hole must have rolled.
 */
export function useMassLogToasts(store: MapStore): void {
    const seen = new Map<number, { status: string; rolled: boolean }>();
    let primed = false;

    const nameOf = (connection: TMapConnection): string => pipeName(store, connection);

    watch(
        () => [...store.connections.values()].map((connection) => `${connection.id}:${connection.mass_status}:${connection.should_have_rolled ? 1 : 0}`).join('|'),
        () => {
            for (const connection of store.connections.values()) {
                const status = String(connection.mass_status ?? 'fresh');
                const rolled = Boolean(connection.should_have_rolled);
                const before = seen.get(connection.id);
                seen.set(connection.id, { status, rolled });
                if (!primed || !before) continue;

                if (before.status !== status && connection.mass_status_from_log && (status === 'reduced' || status === 'critical')) {
                    const previous = before.status;
                    toast.warning(`${nameOf(connection)} ${status === 'critical' ? 'is critical' : 'is reduced'} by the jump log`, {
                        description: 'The mass logged through it proves it (base ship mass, so it is at least this far gone).',
                        action: { label: 'Undo', onClick: () => updateMapConnection(connection, { mass_status: previous }, { undoable: false }) },
                        duration: 15_000,
                    });
                }
                if (!before.rolled && rolled) {
                    toast.error(`${nameOf(connection)} should have rolled`, {
                        description: 'More mass is logged through it than it can ever hold. Check it in game; routes skip it until then.',
                        duration: 20_000,
                    });
                }
            }
            primed = true;
        },
        { immediate: true },
    );
}
