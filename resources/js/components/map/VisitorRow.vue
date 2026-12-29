<script setup lang="ts">
import MapVisitorController from '@/actions/App/Http/Controllers/MapVisitorController';
import { refreshWatchBoard } from '@/composables/useWatchBoard';
import { displayAlias } from '@/lib/alias';
import { jsonFetch } from '@/lib/jsonFetch';
import { eveClock, pilotFrom, visitorVerdict, type TVisitor } from '@/lib/watchBoard';
import { computed, ref } from 'vue';
import { toast } from 'vue-sonner';

/** 29 Dec: a ship that isn't ours: where it must be by now, and every scan and jump that says so. */
const props = defineProps<{ visitor: TVisitor }>();

const label = (name: string) => displayAlias(name) || name;
const verdict = computed(() => visitorVerdict(props.visitor, label));
const open = ref(false);
const naming = ref(false);
const pilot = ref('');

const lines = computed(() =>
    [
        ...props.visitor.sightings.map((sighting) => ({
            at: sighting.at,
            text: `${sighting.seen ? 'On scan' : 'Not on scan'} in ${sighting.system ? label(sighting.system) : 'a system off the map'}${sighting.by ? ` (${sighting.by})` : ''}`,
        })),
        ...props.visitor.crossings.map((crossing) => ({ at: crossing.at, text: `Jump seen: ${label(crossing.door)}, not ours` })),
    ].sort((a, b) => Date.parse(b.at) - Date.parse(a.at)),
);

async function save(fields: Record<string, unknown>): Promise<void> {
    const answer = await jsonFetch(MapVisitorController.update(props.visitor.id).url, 'PUT', fields);
    if (!answer) toast.error('Could not save it.');
    await refreshWatchBoard();
}

async function savePilot(): Promise<void> {
    const { name, id } = pilotFrom(pilot.value);
    let found = name;
    if (id) {
        try {
            const response = await fetch(`https://esi.evetech.net/latest/characters/${id}/`);
            found = response.ok ? ((await response.json()) as { name?: string }).name ?? null : null;
        } catch {
            found = null;
        }
    }
    naming.value = false;
    await save({ pilot_name: found ?? (id ? `Pilot ${id}` : null), pilot_id: id });
}

function startNaming(): void {
    pilot.value = props.visitor.pilot ?? '';
    naming.value = true;
}
</script>

<template>
    <div
        class="flex flex-col gap-1 rounded border bg-muted/30 p-2"
        :class="verdict.tone === 'here' ? 'border-red-700/70' : verdict.tone === 'out' ? 'border-emerald-700/70' : 'border-amber-700/70'"
    >
        <div class="flex items-baseline gap-2">
            <b>{{ visitor.type }}</b>
            <span class="min-w-0 truncate text-muted-foreground">{{ visitor.ship || 'name not seen yet' }}</span>
            <a
                v-if="visitor.pilot"
                class="ml-auto shrink-0 underline decoration-dotted"
                target="_blank"
                rel="noopener noreferrer"
                :href="visitor.pilot_id ? `https://zkillboard.com/character/${visitor.pilot_id}/` : `https://zkillboard.com/search/${encodeURIComponent(visitor.pilot)}/`"
                >{{ visitor.pilot }}</a
            >
        </div>
        <b :class="verdict.tone === 'here' ? 'text-red-300' : verdict.tone === 'out' ? 'text-emerald-300' : 'text-amber-300'">{{ verdict.headline }}</b>
        <span v-if="verdict.detail" class="text-muted-foreground">{{ verdict.detail }}</span>
        <form v-if="naming" class="flex gap-1" @submit.prevent="savePilot">
            <input v-model="pilot" class="min-w-0 flex-1 rounded border border-border bg-background px-2 py-1" placeholder="Name or zKillboard link" aria-label="Pilot" maxlength="80" />
            <button type="submit" class="rounded border border-border px-2 hover:bg-muted">Save</button>
        </form>
        <div class="flex gap-3 text-muted-foreground">
            <button type="button" class="hover:text-foreground" @click="open = !open">{{ open ? 'Hide' : 'Show' }} what was seen</button>
            <button type="button" class="hover:text-foreground" @click="startNaming">{{ visitor.pilot ? 'Change pilot' : 'Who is it?' }}</button>
            <button type="button" class="ml-auto hover:text-foreground" title="Never show this ship again" @click="save({ ours: true })">It's ours</button>
        </div>
        <ul v-if="open" class="flex flex-col gap-0.5 border-t border-border pt-1">
            <li v-for="line in lines" :key="`${line.at}${line.text}`" class="flex gap-2">
                <span class="font-mono text-muted-foreground">{{ eveClock(line.at) }}</span>
                <span>{{ line.text }}</span>
            </li>
        </ul>
    </div>
</template>
