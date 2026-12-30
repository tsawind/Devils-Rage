import WayInController from '@/actions/App/Http/Controllers/WayInController';
import { useShowMap } from '@/composables/useShowMap';
import useUser from '@/composables/useUser';
import { jsonFetch } from '@/lib/jsonFetch';
import { exitName, watchState, type TPilotWay, type TWayInPlan } from '@/lib/wayIn';
import { tryUseMapStore } from '@/map/store/mapStore';
import { useDebounceFn } from '@vueuse/core';
import { computed, ref, watch } from 'vue';
import { toast } from 'vue-sonner';

/**
 * 30 Dec: how far your pilots in k-space are from the chain (asked again when one of them moves
 * or changes ship, or an exit comes or goes), the "Bring a pilot here" card, and the one pilot
 * you're waiting for ("tell me when in range").
 */
const ways = ref(new Map<number, TPilotWay>());

/** The card: which exit, and which pilot was picked (null: the card picks). */
export const wayInTarget = ref<{ exitId: number; characterId: number | null } | null>(null);

type TWaiting = { characterId: number; exitId: number; plan: Extract<TWayInPlan, { ok: true }> };
const waiting = ref<TWaiting | null>(null);

export async function loadWay(mapSlug: string, characterId: number, exitId: number): Promise<TWayInPlan | null> {
    return jsonFetch<TWayInPlan>(WayInController.show(mapSlug, { query: { to: exitId, character: characterId } }).url);
}

export function useWayIn() {
    return {
        ways,
        waiting,
        wait: (plan: Extract<TWayInPlan, { ok: true }>) => (waiting.value = { characterId: plan.pilot.id, exitId: plan.exit.id, plan }),
        stopWaiting: () => (waiting.value = null),
    };
}

/** Once per page (the main window): keeps the distances and the pilot you wait for up to date. */
export function useWayInUpdates(): void {
    const page = useShowMap();
    const user = useUser();
    const slug = computed(() => page.props.map?.slug ?? null);

    // Your own pilots in k-space: where and in what.
    const pilots = computed(() => {
        const mine = new Set((user.value?.characters ?? []).map((character) => character.id));
        return (page.props.map_characters ?? [])
            .filter((character) => mine.has(character.id) && (character.status?.solarsystem_id ?? 31_000_000) < 31_000_000)
            .map((character) => `${character.id}:${character.status?.solarsystem_id}:${character.status?.ship_type?.id ?? 0}`)
            .sort()
            .join(',');
    });
    // The chain's k-space systems, and what links them (a hole that goes, or gets its size).
    const exits = computed(() => {
        const store = tryUseMapStore();
        if (!store) return '';
        const systems = [...store.systems.values()].filter((system) => system.solarsystem_id < 31_000_000).map((system) => `${system.solarsystem_id}:${system.alias ?? ''}`);
        if (systems.length === 0) return '';
        const links = [...store.connections.values()].map((link) => `${link.id}:${link.ship_size ?? ''}`);
        return `${systems.sort().join(',')}|${links.sort().join(',')}`;
    });

    async function refresh(): Promise<void> {
        const map = slug.value;
        if (!map) return;
        if (!pilots.value || !exits.value) {
            ways.value = new Map();
        } else {
            const answer = await jsonFetch<{ pilots: TPilotWay[] }>(WayInController.index(map).url);
            if (answer && map === slug.value) ways.value = new Map(answer.pilots.map((pilot) => [pilot.character_id, pilot]));
        }
        await checkWaiting(map);
    }

    async function checkWaiting(map: string): Promise<void> {
        const current = waiting.value;
        if (!current) return;
        const plan = await loadWay(map, current.characterId, current.exitId);
        if (!plan || waiting.value !== current) return;
        if (!plan.ok) {
            // Into wormhole space (made it), or the exit is gone from the map.
            waiting.value = null;
            toast.info(`No longer waiting for ${current.plan.pilot.name}`, { description: plan.reason });
            return;
        }
        const state = watchState(plan);
        if (!state.ready) {
            waiting.value = { ...current, plan };
            return;
        }
        waiting.value = null;
        toast.success(state.text, {
            description: plan.jump?.now ? `Light the cyno in ${plan.jump.landing?.name ?? exitName(plan.exit)} when everyone is ready.` : undefined,
            duration: 60_000,
        });
    }

    const soon = useDebounceFn(() => void refresh(), 1_200, { maxWait: 5_000 });
    watch([slug, pilots, exits], () => void soon(), { immediate: true });
}
