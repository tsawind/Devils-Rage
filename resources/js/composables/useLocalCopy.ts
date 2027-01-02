import MapCopyController from '@/actions/App/Http/Controllers/MapCopyController';
import usePermission from '@/composables/usePermission';
import { desktopApp } from '@/lib/desktopApp';
import { jsonFetch, jsonFetchWhy } from '@/lib/jsonFetch';
import { type TLocalMap, localChangesText, mapOnPc } from '@/lib/localCopy';
import { localMapper } from '@/lib/localMapper';
import { savedMapAt } from '@/lib/mapCopy';
import { serverAway } from '@/lib/serverReconnect';
import { usePage } from '@inertiajs/vue3';
import { useIntervalFn, useTimeoutFn } from '@vueuse/core';
import { toast } from 'vue-sonner';

/** The app's own address for its pages (it checks that this page is the mapper). */
const APP = 'http://drcap.localhost/mapper-';
const FIRST_MS = 25_000;
const EVERY_MS = 10 * 60_000;
const TOAST = 'local-changes';

type TState = { on: boolean; maps?: TLocalMap[] };
type TTaken = { added: number; changed: number; removed: number; left: number };

async function askApp<T>(what: string, body?: unknown): Promise<T | null> {
    try {
        // Plain text: no preflight.
        const response = await fetch(APP + what, body === undefined ? undefined : { method: 'POST', headers: { 'Content-Type': 'text/plain' }, body: JSON.stringify(body) });
        return response.ok ? ((await response.json()) as T) : null;
    } catch {
        return null;
    }
}

/**
 * 1 Jan 2027: in the desktop app, with the mapper on this PC switched on: this map is copied to it
 * every now and then, so it's there when the corp's mapper isn't. What was done on the PC meanwhile
 * goes back from here, once you say so.
 */
export function useLocalCopy(): void {
    const app = desktopApp() as { localMapper?: boolean } | null;
    if (!app?.localMapper || localMapper() || savedMapAt()) return;
    const page = usePage();
    const map = () => (page.props as unknown as { map: { id: number; slug: string } }).map;
    const { canEdit } = usePermission();
    let asked = false;
    let busy = false;

    async function copy(over = false): Promise<boolean> {
        const { id, slug } = map();
        const have = over ? null : mapOnPc((await askApp<TState>('state'))?.maps, id)?.there;
        const answer = await jsonFetch<{ same?: boolean }>(MapCopyController.show(slug, have ? { query: { have } } : undefined).url);
        if (!answer || answer.same) return Boolean(answer);
        return (await askApp(over ? 'copy?over=1' : 'copy', answer)) !== null;
    }

    async function send(): Promise<void> {
        const { id, slug } = map();
        const changes = (await askApp<{ changes: unknown }>(`changes?map=${id}`))?.changes;
        const answer = changes ? await jsonFetchWhy<TTaken>(MapCopyController.takeIn(slug).url, 'POST', changes) : null;
        if (!answer?.data) {
            asked = false;
            toast.error("That didn't go through. Nothing was changed; it's asked again in a while.");
            return;
        }
        toast.success(localChangesText(answer.data));
        await copy(true);
        asked = false;
    }

    async function round(): Promise<void> {
        if (busy || !canEdit.value || serverAway.value) return;
        busy = true;
        try {
            const state = await askApp<TState>('state');
            if (!state?.on) return;
            if (!mapOnPc(state.maps, map().id)?.changed_here) {
                await copy();
                return;
            }
            if (asked) return;
            asked = true;
            toast.info('This map was changed on your PC while the mapper was away', {
                id: TOAST,
                description: "Put those changes on the corp's map? What others changed here meanwhile stays as it is.",
                duration: Number.POSITIVE_INFINITY,
                action: { label: 'Put them on', onClick: () => void send() },
                cancel: {
                    label: 'Throw them away',
                    onClick: () =>
                        void copy(true).then(() => {
                            asked = false;
                        }),
                },
            });
        } finally {
            busy = false;
        }
    }

    useTimeoutFn(() => void round(), FIRST_MS);
    useIntervalFn(() => void round(), EVERY_MS);
}
