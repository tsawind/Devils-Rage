<script setup lang="ts">
import HomeSystemController from '@/actions/App/Http/Controllers/HomeSystemController';
import SolarsystemClass from '@/components/solarsystem/SolarsystemClass.vue';
import SolarsystemPicker from '@/components/solarsystem/SolarsystemPicker.vue';
import { Button } from '@/components/ui/button';
import { useShowMap } from '@/composables/useShowMap';
import { useStaticData } from '@/composables/useStaticData';
import { createMapSolarsystem } from '@/map/actions/createMapSolarsystem';
import { useMapStore } from '@/map/store/mapStore';
import { router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

/**
 * 1 Jan 2027: a map with nothing on it says what to do first: pick the system you live in, or one
 * to start from. Jumps are only added from a system that is on the map, so without this an empty
 * map stays empty. Gone as soon as there is a system on it.
 */
const store = useMapStore();
const page = useShowMap();
const { staticData, loadStaticData } = useStaticData();
void loadStaticData();

const picked = ref(0);
const saving = ref(false);

/** Where your pilots are now, wormholes first. */
const around = computed(() => {
    const ids = new Set((page.props.map_characters ?? []).map((character) => character.status?.solarsystem_id ?? 0));
    const systems = (staticData.value?.solarsystems ?? []).filter((solarsystem) => ids.has(solarsystem.id));
    return systems.sort((a, b) => Number(/^J\d{6}$/.test(b.name)) - Number(/^J\d{6}$/.test(a.name)) || a.name.localeCompare(b.name)).slice(0, 4);
});

/** Near the top left: the chain grows right and down from it. */
function start(grid: number) {
    return { position_x: grid * 10, position_y: grid * 10 };
}

function startFrom(solarsystem_id: number): void {
    const { position_x, position_y } = start(store.config.value.grid_size);
    createMapSolarsystem(solarsystem_id, { x: position_x, y: position_y });
}

function settle(solarsystem_id: number): void {
    const meta = store.meta.value;
    if (!meta || !solarsystem_id || saving.value) return;
    const grid = store.config.value.grid_size;
    router.post(
        HomeSystemController.settle(meta.slug).url,
        { solarsystem_id, ...start(grid) },
        {
            preserveState: true,
            preserveScroll: true,
            onStart: () => (saving.value = true),
            onFinish: () => (saving.value = false),
        },
    );
}
</script>

<template>
    <div class="pointer-events-none absolute inset-0 z-10 flex items-center justify-center p-4">
        <div class="pointer-events-auto w-full max-w-sm space-y-4 rounded-lg border bg-card p-5 text-card-foreground shadow-lg" data-testid="empty-map-start">
            <div class="space-y-1">
                <h2 class="text-base font-semibold">Which system do you live in?</h2>
                <p class="text-sm text-muted-foreground">It goes on the map as your home, and the chain grows from there.</p>
            </div>
            <div v-if="around.length" class="space-y-1.5">
                <p class="text-xs text-muted-foreground">Your pilots are in</p>
                <div class="flex flex-wrap gap-2">
                    <Button v-for="solarsystem in around" :key="solarsystem.id" size="sm" variant="outline" :disabled="saving" @click="picked = solarsystem.id">
                        <SolarsystemClass :solarsystem_class="solarsystem.class" :name="solarsystem.name" />
                        {{ solarsystem.name }}
                    </Button>
                </div>
            </div>
            <form class="space-y-3" @submit.prevent="settle(picked)">
                <SolarsystemPicker v-model="picked" placeholder="Search for a system…" />
                <div class="flex flex-wrap gap-2">
                    <Button type="submit" size="sm" :disabled="!picked || saving">Make it my home</Button>
                    <Button type="button" size="sm" variant="secondary" :disabled="!picked || saving" @click="startFrom(picked)">Only start from it</Button>
                </div>
            </form>
            <p class="border-t pt-3 text-xs text-muted-foreground">From there, systems your pilots jump to are added by themselves.</p>
        </div>
    </div>
</template>
