import MapCameraClientController from '@/actions/App/Http/Controllers/MapCameraClientController';
import { appSignal } from '@/lib/desktopApp';
import { jsonFetch } from '@/lib/jsonFetch';
import { ref } from 'vue';

/**
 * Patch 62k: the EVE clients your share window has up on this map (one per shared window),
 * for the pilot tabs and the hole watcher: turn a client's cameras on / off and pick the hole
 * it watches. One copy per page; the map reloads it when your share window reports a change.
 */
export type TCameraClient = { name: string; on: boolean; pin: string; boxes: number; live: number };
export type TCameraPlace = { id: number; name: string };
export type TCameraPlaces = { systems: TCameraPlace[]; connections: TCameraPlace[]; holes: TCameraPlace[] };

const slug = ref<string | null>(null);
const clients = ref<TCameraClient[]>([]);
const places = ref<TCameraPlaces>({ systems: [], connections: [], holes: [] });
let loading: Promise<void> | null = null;

export async function refreshCameraClients(): Promise<void> {
    if (!slug.value) return;
    loading ??= (async () => {
        const answer = await jsonFetch<{ clients: TCameraClient[]; places: TCameraPlaces }>(MapCameraClientController.index(slug.value!).url);
        if (answer) {
            clients.value = answer.clients;
            places.value = answer.places;
        }
    })().finally(() => (loading = null));
    await loading;
}

/** Ask the share window to change a client: on / off, and / or what it watches. */
export async function controlCameraClient(name: string, change: { on?: boolean; pin?: string }): Promise<boolean> {
    if (!slug.value) return false;
    // Show it at once; the share window's report confirms (or puts it back).
    clients.value = clients.value.map((client) => (client.name === name ? { ...client, ...change } : client));
    // 30 Nov (Tsa: "I unchecked Camera on and it still shows it's on"): in the desktop app the
    // share window is also told straight away by the app, not only over the mapper's messages.
    appCameraControl(name, change);
    const answer = await jsonFetch<{ sent: boolean }>(MapCameraClientController.control(slug.value).url, 'POST', { client: name, ...change });
    if (!answer?.sent) void refreshCameraClients();
    return Boolean(answer?.sent);
}

/** 30 Nov: the same ask, through the desktop app (ignored outside it). */
export function appCameraControl(name: string, change: { on?: boolean; pin?: string; watch?: string }): void {
    const query = new URLSearchParams({ client: name });
    if (change.on !== undefined) query.set('on', change.on ? '1' : '0');
    if (change.pin !== undefined) query.set('pin', change.pin);
    if (change.watch) query.set('watch', change.watch);
    appSignal('camera-control?' + query.toString());
}

/**
 * 28 Dec: one of your open clients starts watching a place ('c:12', 'h:5', 's:3'). Share a
 * camera may still be starting (it runs without its window), so it's asked for up to 20 s.
 */
export async function startWatching(name: string, pin: string, label: string): Promise<boolean> {
    if (!slug.value) return false;
    const watch = pin.startsWith('s:') ? 'system' : 'hole';
    for (let attempt = 0; attempt < 10; attempt++) {
        appCameraControl(name, { on: true, pin, watch });
        const answer = await jsonFetch<{ sent: boolean }>(MapCameraClientController.control(slug.value).url, 'POST', { client: name, on: true, pin, watch, label });
        await new Promise((resolve) => setTimeout(resolve, 2000));
        await refreshCameraClients();
        if (answer?.sent && cameraClientFor(name)?.on) return true;
    }
    return false;
}

/** The client of yours called this (your character's name), if your share window has it. */
export function cameraClientFor(name: string | null | undefined): TCameraClient | null {
    return name ? (clients.value.find((client) => client.name === name) ?? null) : null;
}

/** "Daisy → Alpha" for a pin ('c:12', 'h:5', 's:3'). */
export function cameraPlaceName(pin: string): string {
    const [kind, id] = pin.split(':');
    const list = kind === 'h' ? places.value.holes : kind === 'c' ? places.value.connections : kind === 's' ? places.value.systems : [];
    return list.find((place) => place.id === Number(id))?.name ?? '';
}

export function useCameraClients(mapSlug?: string) {
    if (mapSlug && slug.value !== mapSlug) {
        slug.value = mapSlug;
        clients.value = [];
        void refreshCameraClients();
    }
    return { clients, places };
}
