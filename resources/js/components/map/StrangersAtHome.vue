<script setup lang="ts">
import MapVisitorController from '@/actions/App/Http/Controllers/MapVisitorController';
import { refreshWatchBoard } from '@/composables/useWatchBoard';
import { jsonFetch } from '@/lib/jsonFetch';
import { strangerText, type TStranger } from '@/lib/watchBoard';
import { computed, ref } from 'vue';
import { toast } from 'vue-sonner';

/**
 * 31 Dec: every ship that isn't ours and was in the home system in the last month: who keeps
 * coming back, and who may have logged off in there.
 */
const props = defineProps<{ strangers: TStranger[] }>();

const open = ref(false);
const search = ref('');
const shown = computed(() => {
    const wanted = search.value.trim().toLowerCase();
    return wanted ? props.strangers.filter((stranger) => `${stranger.type} ${stranger.ship} ${stranger.pilot ?? ''}`.toLowerCase().includes(wanted)) : props.strangers;
});

async function ours(stranger: TStranger): Promise<void> {
    if (!(await jsonFetch(MapVisitorController.update(stranger.id).url, 'PUT', { ours: true }))) toast.error('Could not save it.');
    await refreshWatchBoard();
}
</script>

<template>
    <section class="flex flex-col gap-1.5">
        <button type="button" class="flex items-baseline gap-2 text-left" :aria-expanded="open" @click="open = !open">
            <h3 class="text-sm font-semibold">Strangers at home, last 30 days</h3>
            <span class="text-muted-foreground">{{ strangers.length }} · {{ open ? 'hide' : 'show' }}</span>
        </button>
        <template v-if="open">
            <p class="text-muted-foreground">Off the scan isn't gone: cloaked, out of D-scan range or logged off in here looks the same. Times are EVE time.</p>
            <input v-if="strangers.length > 8" v-model="search" class="rounded border border-border bg-background px-2 py-1" placeholder="Ship, pilot or type" aria-label="Search strangers" />
            <div v-for="stranger in shown" :key="stranger.id" class="flex flex-col rounded border border-border bg-muted/30 p-2">
                <div class="flex items-baseline gap-2">
                    <b>{{ stranger.type }}</b>
                    <span class="min-w-0 truncate text-muted-foreground">{{ stranger.ship || 'name not seen' }}</span>
                    <a
                        v-if="stranger.pilot"
                        class="ml-auto shrink-0 underline decoration-dotted"
                        target="_blank"
                        rel="noopener noreferrer"
                        :href="stranger.pilot_id ? `https://zkillboard.com/character/${stranger.pilot_id}/` : `https://zkillboard.com/search/${encodeURIComponent(stranger.pilot)}/`"
                        >{{ stranger.pilot }}</a
                    >
                </div>
                <div class="flex gap-2 text-muted-foreground">
                    <span class="min-w-0 flex-1">{{ strangerText(stranger) }}</span>
                    <button type="button" class="shrink-0 self-start hover:text-foreground" title="Never show this ship again" @click="ours(stranger)">It's ours</button>
                </div>
            </div>
        </template>
    </section>
</template>
