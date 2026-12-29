<script setup lang="ts">
import MapCameraEventController from '@/actions/App/Http/Controllers/MapCameraEventController';
import MapConnectionJumpController from '@/actions/App/Http/Controllers/MapConnectionJumpController';
import BracketIcon from '@/components/fleet/BracketIcon.vue';
import { refreshCameras, useCameras } from '@/composables/useCameras';
import usePermission from '@/composables/usePermission';
import { refreshWatchBoard, useWatchBoard } from '@/composables/useWatchBoard';
import { displayAlias } from '@/lib/alias';
import { stampTime } from '@/lib/cameras/broadcaster';
import { incidentSummary, groupIncidents } from '@/lib/cameras/incidents';
import { agoText, closeJumpCard, directionFrom, jumpCard, suspectsFor } from '@/lib/cameras/jumpCard';
import { openCameraPreview } from '@/lib/cameras/preview';
import { FLEET_RULES, watchJumpMass, type TWatchClass } from '@/lib/fleetRules';
import { jsonFetch } from '@/lib/jsonFetch';
import { visitorVerdict, type TVisitor } from '@/lib/watchBoard';
import { tryUseMapStore } from '@/map/store/mapStore';
import { router } from '@inertiajs/vue3';
import { useIntervalFn } from '@vueuse/core';
import { X } from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';

/**
 * 29 Dec: what happened, in one place: a jump a camera saw, its clip, who it probably was
 * (the watch board's visitors), and one click to log it.
 */
const WIDTH = 340;
const CLIP_WAIT_MS = 45_000;

const { cameras, events } = useCameras();
const { board } = useWatchBoard();
const { canEdit } = usePermission();

const now = ref(Date.now());
useIntervalFn(() => (now.value = Date.now()), 5000);

const event = computed(() => (jumpCard.value ? (events.value.find((item) => item.id === jumpCard.value?.eventId) ?? null) : null));
const incident = computed(() => (event.value ? (groupIncidents(events.value).find((group) => group.events.some((item) => item.id === event.value?.id)) ?? null) : null));
/** The clip and picture hang on the incident's first event. */
const clip = computed(() => event.value?.clip_url ?? incident.value?.head.clip_url ?? null);
const still = computed(() => event.value?.still_url ?? incident.value?.head.still_url ?? null);
const waiting = computed(() => Boolean(event.value && !clip.value && now.value - Date.parse(event.value.happened_at) < CLIP_WAIT_MS));
const connection = computed(() => (event.value?.map_connection_id ? (tryUseMapStore()?.connections.get(event.value.map_connection_id) ?? null) : null));

function nameOf(systemId: number): string {
    const system = tryUseMapStore()?.systems.get(systemId);
    return system ? displayAlias(system.alias) || system.solarsystem.name : '?';
}
const title = computed(() => (connection.value ? `${nameOf(connection.value.from_map_solarsystem_id)} ↔ ${nameOf(connection.value.to_map_solarsystem_id)}` : 'a hole nobody jumped yet'));
const suspects = computed(() =>
    event.value && connection.value ? suspectsFor(event.value.happened_at, [connection.value.from_map_solarsystem_id, connection.value.to_map_solarsystem_id], board.value?.visitors ?? []) : [],
);
const verdictOf = (visitor: TVisitor) => visitorVerdict(visitor, (name) => displayAlias(name) || name);
const live = computed(() => cameras.value.find((camera) => camera.kind !== 'watch' && camera.map_connection_id !== null && camera.map_connection_id === event.value?.map_connection_id) ?? null);

const place = computed(() => {
    const spot = jumpCard.value;
    if (!spot) return {};
    const height = Math.min(520, window.innerHeight - 16);
    return {
        width: `${WIDTH}px`,
        left: `${Math.min(Math.max(8, spot.x + 12), Math.max(8, window.innerWidth - WIDTH - 8))}px`,
        top: `${Math.min(Math.max(8, spot.y + 12), Math.max(8, window.innerHeight - height - 8))}px`,
        maxHeight: `${height}px`,
    };
});

watch(
    () => jumpCard.value?.eventId,
    (id) => {
        if (!id) return;
        now.value = Date.now();
        void refreshCameras();
        void refreshWatchBoard();
    },
);

async function settle(state: 'confirmed' | 'dismissed', extra: Record<string, string> = {}): Promise<void> {
    if (!event.value) return;
    await jsonFetch(MapCameraEventController.update(event.value.id).url, 'PATCH', { state, ...extra });
    await refreshCameras();
    void refreshWatchBoard();
}

/** Logs the jump on the hole's mass log, then marks what the camera saw as logged. */
function log(fields: { direction: string; ship_type_id: number } | { direction: string; mass: number; ship_class: string; fit: { higgs: boolean; prop: boolean; plate: boolean } }, shipClass: string | null): void {
    if (!connection.value) return;
    router.post(
        MapConnectionJumpController.store().url,
        { map_connection_id: connection.value.id, side: 'hostile', ...fields },
        { preserveScroll: true, preserveState: true, only: ['map'], onSuccess: () => void settle('confirmed', { side: 'hostile', ...(shipClass ? { ship_class: shipClass } : {}) }) },
    );
}
function logVisitor(visitor: TVisitor): void {
    if (!connection.value) return;
    log({ direction: directionFrom(visitor.map_solarsystem_id, connection.value), ship_type_id: visitor.type_id }, null);
}
function logClass(shipClass: TWatchClass): void {
    log({ direction: 'unknown', mass: watchJumpMass(shipClass), ship_class: shipClass.key, fit: { higgs: shipClass.higgs, prop: shipClass.prop > 0, plate: shipClass.plate > 0 } }, shipClass.key);
}
async function dismiss(): Promise<void> {
    await settle('dismissed');
    closeJumpCard();
}
</script>

<template>
    <Teleport to="body">
        <div
            v-if="jumpCard"
            class="fixed z-[60] flex flex-col gap-2 overflow-auto rounded-lg border border-fuchsia-500/70 bg-neutral-950/95 p-3 text-xs text-neutral-200 shadow-xl"
            :style="place"
            role="dialog"
            aria-label="Jump seen"
            @keydown.esc="closeJumpCard"
        >
            <div class="flex items-start gap-2">
                <div class="min-w-0">
                    <div class="truncate text-sm font-semibold text-fuchsia-200">⚡ Jump seen · {{ title }}</div>
                    <div v-if="event" class="text-neutral-400">{{ stampTime(new Date(event.happened_at)).slice(11) }} EVE · {{ agoText(Date.parse(event.happened_at), now) }}</div>
                </div>
                <button type="button" class="ml-auto rounded p-1 text-neutral-400 hover:bg-neutral-800" aria-label="Close" @click="closeJumpCard"><X class="size-4" /></button>
            </div>

            <p v-if="!event" class="text-neutral-400">Getting what the camera saw…</p>
            <template v-else>
                <video v-if="clip" :key="clip" :src="clip" class="w-full rounded border border-neutral-800 bg-black" autoplay loop muted playsinline controls />
                <img v-else-if="still" :src="still" class="w-full rounded border border-neutral-800" alt="The hole when it was jumped" />
                <p v-if="!clip && waiting" class="text-neutral-400">The clip is on its way…</p>
                <p v-else-if="!clip && !still" class="text-neutral-400">No clip was kept.</p>

                <div v-for="visitor in suspects" :key="visitor.id" class="flex flex-col gap-1 rounded border border-neutral-700 bg-neutral-900 p-2">
                    <div>
                        {{ suspects.length > 1 ? 'Could be' : 'Probably' }} <b>{{ visitor.pilot ?? visitor.type }}</b
                        ><span class="text-neutral-400"> · {{ visitor.pilot ? `${visitor.type} ` : '' }}{{ visitor.ship ? `“${visitor.ship}”` : '' }}</span>
                    </div>
                    <div class="text-neutral-300">{{ verdictOf(visitor).headline }}</div>
                    <div v-if="verdictOf(visitor).detail" class="text-neutral-400">{{ verdictOf(visitor).detail }}</div>
                    <button v-if="canEdit && event.state === 'new'" type="button" class="self-start rounded border border-emerald-600 px-2 py-0.5 text-emerald-300 hover:bg-emerald-950" @click="logVisitor(visitor)">
                        Yes, log a {{ visitor.type }}
                    </button>
                </div>
                <p v-if="!suspects.length" class="text-neutral-400">No ship that isn't ours was on a scan here before it. A D-scan copied in EVE now may show who came in.</p>

                <p v-if="incident && incident.events.length > 1" class="text-neutral-400">Seen together: {{ incidentSummary(incident.kinds) }}</p>

                <div v-if="event.state === 'confirmed'" class="text-emerald-400">✓ {{ event.side === 'friendly' ? 'One of ours' : 'Logged' }}</div>
                <template v-else-if="canEdit && event.state === 'new'">
                    <div v-if="connection" class="flex flex-wrap items-center gap-1">
                        <span class="text-neutral-400">{{ suspects.length ? 'Or something else:' : 'Log it as:' }}</span>
                        <button
                            v-for="shipClass in FLEET_RULES.watchClasses"
                            :key="shipClass.key"
                            type="button"
                            class="flex h-6 w-7 items-center justify-center rounded border border-neutral-700 text-red-300 hover:bg-neutral-800"
                            :title="shipClass.label"
                            :aria-label="shipClass.label"
                            @click="logClass(shipClass)"
                        >
                            <BracketIcon :kind="shipClass.key" />
                        </button>
                    </div>
                </template>
                <div class="flex items-center gap-3 border-t border-neutral-800 pt-2 text-neutral-400">
                    <button v-if="live" type="button" class="hover:text-neutral-100" @click="(click: MouseEvent) => openCameraPreview(live!.id, click.clientX, click.clientY)">📹 Live picture</button>
                    <a v-if="clip" :href="clip" target="_blank" rel="noopener" class="hover:text-neutral-100">Open the clip</a>
                    <button v-if="canEdit && event.state === 'new'" type="button" class="ml-auto hover:text-neutral-100" @click="dismiss">Not a jump</button>
                </div>
            </template>
        </div>
    </Teleport>
</template>
