<script setup lang="ts">
import MapCameraClientController from '@/actions/App/Http/Controllers/MapCameraClientController';
import { appCameraControl } from '@/composables/useCameraClients';
import SeoHead from '@/layouts/SeoHead.vue';
import { appDrawsBoxes, closeAppCameraWindow, editClientBoxes } from '@/lib/cameras/appAudio';
import { jsonFetchWhy } from '@/lib/jsonFetch';
import { onBeforeUnmount, onMounted, ref } from 'vue';

/**
 * 30 Nov (Tsa): the client bar's 👁 Watch (desktop app). A small list by the bar: what should
 * this client watch where its character is now? A hole, a structure, the system (not posted as
 * intel) or a hostile fleet. Picking one turns the client's camera on, points it there (the
 * map's Watching follows the camera) and wakes its stream; Share a camera does the rest in the
 * background. The list closes by itself.
 */
type TOption = { pin: string; label: string };
const props = defineProps<{
    map: { id: number; slug: string };
    client: string;
    system: { pin: string; name: string } | null;
    holes: TOption[];
    structures: { label: string }[];
}>();

const said = ref('');
const busy = ref(false);

async function pick(watch: 'hole' | 'structure' | 'system' | 'fleet', pin: string, label: string): Promise<void> {
    busy.value = true;
    said.value = `Starting ${props.client}'s camera…`;
    appCameraControl(props.client, { on: true, pin, watch });
    // Share a camera may still be starting in the background: try for up to 20 s.
    for (let attempt = 0; attempt < 10; attempt++) {
        const answer = await jsonFetchWhy<{ sent: boolean }>(MapCameraClientController.control(props.map.slug).url, 'POST', {
            client: props.client,
            on: true,
            pin,
            watch,
            label,
        });
        if (answer.data?.sent) {
            said.value = `${props.client} is watching ${label}.`;
            setTimeout(closeAppCameraWindow, 900);
            return;
        }
        said.value = answer.message ?? 'Waiting for Share a camera…';
        await new Promise((resolve) => setTimeout(resolve, 2000));
    }
    busy.value = false;
}

function drawBoxes(): void {
    editClientBoxes(props.client);
    setTimeout(closeAppCameraWindow, 200);
}

function stop(): void {
    appCameraControl(props.client, { on: false, pin: '' });
    void jsonFetchWhy(MapCameraClientController.control(props.map.slug).url, 'POST', { client: props.client, on: false, pin: '', watch: 'system', label: 'nothing' });
    said.value = `${props.client} stopped watching.`;
    setTimeout(closeAppCameraWindow, 700);
}

const onKey = (event: KeyboardEvent): void => {
    if (event.key === 'Escape') closeAppCameraWindow();
};
// 30 Nov (Tsa: "it doesn't collapse, got stuck open"): it closes when you click anywhere else.
const onBlur = (): void => {
    if (!busy.value) setTimeout(() => !document.hasFocus() && closeAppCameraWindow(), 200);
};
onMounted(() => {
    window.addEventListener('keydown', onKey);
    window.addEventListener('blur', onBlur);
});
onBeforeUnmount(() => {
    window.removeEventListener('keydown', onKey);
    window.removeEventListener('blur', onBlur);
});
</script>

<template>
    <SeoHead :title="`Watch · ${client}`" description="What this client should watch" />
    <div class="flex h-screen flex-col gap-2 overflow-auto border border-sky-500/60 bg-neutral-950 p-3 text-sm text-neutral-200 select-none">
        <div class="flex items-center gap-2">
            <span class="text-sky-400">👁</span>
            <b class="truncate">{{ client }}</b>
            <span class="text-neutral-500">{{ system ? 'in ' + system.name : 'not on this map' }}</span>
            <span class="grow"></span>
            <button type="button" class="text-neutral-500 hover:text-white" title="Close (Esc)" @click="closeAppCameraWindow()">✕</button>
        </div>
        <template v-if="system">
            <div class="text-xs tracking-wide text-neutral-500 uppercase">Wormhole?</div>
            <button
                v-for="hole in holes"
                :key="hole.pin"
                type="button"
                :disabled="busy"
                class="rounded border border-neutral-800 px-2 py-1 text-left hover:border-sky-500"
                @click="pick('hole', hole.pin, hole.label)"
            >
                {{ hole.label }}
            </button>
            <div v-if="!holes.length" class="text-xs text-neutral-500">No holes mapped in {{ system.name }}.</div>
            <div class="mt-1 text-xs tracking-wide text-neutral-500 uppercase">Structure?</div>
            <button
                v-for="structure in structures"
                :key="structure.label"
                type="button"
                :disabled="busy"
                class="rounded border border-neutral-800 px-2 py-1 text-left hover:border-sky-500"
                @click="pick('structure', system.pin, structure.label)"
            >
                {{ structure.label }}
            </button>
            <div v-if="!structures.length" class="text-xs text-neutral-500">No structures in the intel for {{ system.name }}.</div>
            <div class="mt-1 text-xs tracking-wide text-neutral-500 uppercase">Other</div>
            <button
                type="button"
                :disabled="busy"
                class="rounded border border-neutral-800 px-2 py-1 text-left hover:border-sky-500"
                title="Watch the system; not posted in the intel"
                @click="pick('system', system.pin, system.name)"
            >
                Stream and record everything in {{ system.name }} <span class="text-neutral-500">· not posted to intel</span>
            </button>
            <button
                type="button"
                :disabled="busy"
                class="rounded border border-red-900 px-2 py-1 text-left text-red-300 hover:border-red-500"
                @click="pick('fleet', system.pin, 'hostile fleet in ' + system.name)"
            >
                Hostile fleet <span class="text-neutral-500">· chasing / watching an enemy fleet</span>
            </button>
        </template>
        <div v-else class="text-xs text-neutral-500">The mapper doesn't know where {{ client }} is (log it in to the mapper, or it isn't online).</div>
        <button
            v-if="appDrawsBoxes()"
            type="button"
            class="mt-1 rounded border border-neutral-800 px-2 py-1 text-left hover:border-sky-500"
            title="Where it watches the hole, overview, probe scanner and local: drawn on the client itself"
            @click="drawBoxes()"
        >
            Set its boxes <span class="text-neutral-500">· on the client</span>
        </button>
        <button type="button" class="mt-1 rounded border border-neutral-800 px-2 py-1 text-left text-neutral-400 hover:border-neutral-500" @click="stop()">
            Stop watching
        </button>
        <div class="min-h-[1.2em] text-xs text-sky-300">{{ said }}</div>
    </div>
</template>
