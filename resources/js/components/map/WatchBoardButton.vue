<script setup lang="ts">
import ScanSummary from '@/components/intel/ScanSummary.vue';
import { Popover, PopoverContent, PopoverTrigger } from '@/components/ui/popover';
import { useCameras } from '@/composables/useCameras';
import { useWatchBoard } from '@/composables/useWatchBoard';
import { displayAlias } from '@/lib/alias';
import { eveTimerText, timerLeft } from '@/lib/structureTimer';
import { unwatchedDoors } from '@/lib/watchBoard';
import StrangersAtHome from '@/components/map/StrangersAtHome.vue';
import VisitorRow from '@/components/map/VisitorRow.vue';
import { Timer, UserSearch } from 'lucide-vue-next';
import { computed } from 'vue';

/**
 * 28 Dec: the bar's timer button: every structure timer on this map with its countdown, who
 * watches there and which holes nobody watches, and the latest D-scan of each system.
 */
const { board, now, refused } = useWatchBoard();
const { cameras } = useCameras();

const visitors = computed(() => board.value?.visitors ?? []);
const strangers = computed(() => board.value?.strangers ?? []);
const timers = computed(() => board.value?.timers ?? []);
const next = computed(() => timers.value.find((timer) => Date.parse(timer.timer_at) > now.value) ?? null);
const soon = computed(() => next.value !== null && Date.parse(next.value.timer_at) - now.value < 60 * 60_000);
const left = (iso: string) => timerLeft(iso, new Date(now.value));
const yourTime = (iso: string) => new Date(iso).toLocaleString(undefined, { weekday: 'short', hour: 'numeric', minute: '2-digit' });
const minutesAgo = (iso: string) => {
    const minutes = Math.max(0, Math.round((now.value - Date.parse(iso)) / 60_000));
    return minutes < 60 ? `${minutes} min ago` : `${Math.floor(minutes / 60)} h ago`;
};
const label = (name: string) => displayAlias(name) || name;

/** Systems with a timer: who watches them or their holes, and the holes left open. */
const places = computed(() => {
    const doors = board.value?.doors ?? [];
    const open = unwatchedDoors(doors, cameras.value);
    return [...new Map(timers.value.filter((timer) => timer.map_solarsystem_id !== null).map((timer) => [timer.map_solarsystem_id as number, timer.system])).entries()].map(([id, system]) => {
        const pins = new Set(doors.filter((door) => door.map_solarsystem_id === id).map((door) => door.pin));
        const watchers = cameras.value.filter(
            (camera) => camera.map_solarsystem_id === id || (camera.map_connection_id !== null && pins.has(`c:${camera.map_connection_id}`)) || (camera.signature_id !== null && pins.has(`h:${camera.signature_id}`)),
        );
        return {
            id,
            system,
            watchers: [...new Set(watchers.map((camera) => camera.character ?? camera.owner ?? camera.name))],
            open: open.filter((door) => door.map_solarsystem_id === id),
        };
    });
});
const scans = computed(() => [...(board.value?.scans ?? [])].sort((a, b) => Date.parse(b.at) - Date.parse(a.at)).slice(0, 12));
</script>

<template>
    <Popover v-if="board && !refused">
        <PopoverTrigger as-child>
            <button
                type="button"
                class="flex items-center gap-1 rounded border border-border/50 bg-background p-1.5 text-muted-foreground hover:border-border hover:text-foreground"
                :class="soon ? 'border-red-700 text-red-200' : ''"
                aria-label="Timers, visitors and D-scans"
                :title="next ? `${label(next.system)}: ${next.name ?? next.kind} comes out ${left(next.timer_at)}` : 'Structure timers and the latest D-scans'"
            >
                <Timer class="size-4" :class="next ? 'text-amber-300' : ''" />
                <span v-if="next" class="text-[11px] leading-none font-semibold whitespace-nowrap" :class="soon ? 'text-red-200' : 'text-amber-200'">{{ left(next.timer_at).replace('in ', '') }}</span>
                <span v-if="visitors.length" class="flex items-center gap-0.5 text-[11px] leading-none font-semibold text-orange-300" :title="`${visitors.length} ship${visitors.length === 1 ? '' : 's'} seen that ${visitors.length === 1 ? 'is' : 'are'}n't ours`"
                    ><UserSearch class="size-3.5" />{{ visitors.length }}</span
                >
            </button>
        </PopoverTrigger>
        <PopoverContent class="flex max-h-[80vh] w-[26rem] max-w-[95vw] flex-col gap-3 overflow-auto p-3 text-xs" align="start">
            <section v-if="visitors.length" class="flex flex-col gap-1.5">
                <h3 class="text-sm font-semibold">Visitors</h3>
                <VisitorRow v-for="visitor in visitors" :key="visitor.id" :visitor="visitor" />
            </section>
            <section class="flex flex-col gap-1.5">
                <h3 class="text-sm font-semibold">Timers</h3>
                <p v-if="!timers.length" class="text-muted-foreground">None running. Set one with Timer on a structure in the system's Intel.</p>
                <div v-for="timer in timers" :key="timer.id" class="flex flex-col rounded border border-border bg-muted/30 p-2">
                    <div class="flex items-baseline gap-2">
                        <b>{{ label(timer.system) }}</b>
                        <span class="min-w-0 truncate">{{ timer.name ?? timer.kind }}</span>
                        <b class="ml-auto shrink-0 text-amber-300">{{ left(timer.timer_at) }}</b>
                    </div>
                    <span class="text-muted-foreground"
                        >{{ timer.state === 'hull_timer' ? 'Hull' : timer.state === 'armor_timer' ? 'Armor' : timer.state.replace('_', ' ') }} · {{ eveTimerText(timer.timer_at) }} EVE · {{ yourTime(timer.timer_at) }} your time<template v-if="timer.owner"> · {{ timer.owner }}</template></span
                    >
                </div>
            </section>
            <section v-for="place in places" :key="place.id" class="flex flex-col gap-1">
                <h3 class="font-semibold">Watching {{ label(place.system) }}</h3>
                <span>{{ place.watchers.length ? place.watchers.join(', ') : 'Nobody has a camera there.' }}</span>
                <span v-if="place.open.length" class="text-amber-300">No camera on: {{ place.open.map((door) => door.name).join(' · ') }}</span>
            </section>
            <section class="flex flex-col gap-1.5">
                <h3 class="text-sm font-semibold">Latest D-scans</h3>
                <p v-if="!scans.length" class="text-muted-foreground">None in the last 12 hours. In EVE, click the D-scan list, then Ctrl+A and Ctrl+C.</p>
                <div v-for="scan in scans" :key="scan.id" class="flex flex-col rounded border border-border bg-muted/30 p-2">
                    <div class="flex items-baseline gap-2">
                        <b>{{ label(scan.system) }}</b>
                        <span class="text-muted-foreground">{{ scan.by }}</span>
                        <span class="ml-auto shrink-0 text-muted-foreground">{{ minutesAgo(scan.at) }}</span>
                    </div>
                    <ScanSummary :scan="scan" />
                </div>
            </section>
            <StrangersAtHome v-if="strangers.length" :strangers="strangers" />
        </PopoverContent>
    </Popover>
</template>
