<script setup lang="ts">
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import CharacterKeepSafeController from '@/actions/App/Http/Controllers/CharacterKeepSafeController';
import { profileFor, useShipProfiles } from '@/composables/useShipProfiles';
import { loadWay, useWayIn, wayInTarget } from '@/composables/useWayIn';
import { useShowMap } from '@/composables/useShowMap';
import { useWaypoint } from '@/composables/useWaypoint';
import { focusedClipboard } from '@/lib/popOut';
import { jsonFetch } from '@/lib/jsonFetch';
import { exitName, fuelText, gatesWord, killsText, lowText, ly, wayText, whoCanLight, type TCanLight, type TWay, type TWayInPlan } from '@/lib/wayIn';
import { computed, ref, watch } from 'vue';
import { toast } from 'vue-sonner';

/**
 * 30 Dec: "Bring a pilot here": pick one of your pilots and see every way to this exit, by gates
 * and by jump drive, with the recent kills on the way, the fuel, and Set desto.
 */
type TPlan = Extract<TWayInPlan, { ok: true }>;
type TRow = { key: string; kind: 'gates' | 'jump' | 'meet'; title: string; how: string; then: string | null; way: TWay; fuel: number | null };

const page = useShowMap();
const { ways, waiting, wait, stopWaiting } = useWayIn();
const { setRouteWaypoints, onlineCharacters } = useWaypoint();

const open = computed({
    get: () => wayInTarget.value !== null,
    set: (value: boolean) => {
        if (!value) wayInTarget.value = null;
    },
});

// Jump ships first, then who is online, then by name.
const pilots = computed(() =>
    [...ways.value.values()].sort((a, b) => Number(b.hull !== null) - Number(a.hull !== null) || Number(b.online) - Number(a.online) || a.name.localeCompare(b.name)),
);
const picked = ref<string>('');
const plan = ref<TWayInPlan | null>(null);
const loading = ref(false);

watch(
    wayInTarget,
    (target) => {
        if (!target) return;
        plan.value = null;
        const wanted = target.characterId ?? pilots.value[0]?.character_id;
        picked.value = wanted ? String(wanted) : '';
    },
    { immediate: true },
);

// Asked again when the pilot moves (its distance changes) while the card is open.
const position = computed(() => {
    const way = ways.value.get(Number(picked.value));
    return way ? `${way.system.id}:${way.ship ?? ''}` : '';
});
let request = 0;
watch(
    [() => wayInTarget.value?.exitId ?? null, picked, position],
    async ([exitId, pilot]) => {
        const slug = page.props.map?.slug;
        const mine = ++request;
        if (exitId === null || !pilot || !slug) return;
        loading.value = true;
        const answer = await loadWay(slug, Number(pilot), exitId);
        if (mine !== request) return;
        loading.value = false;
        plan.value = answer ?? { ok: false, reason: 'The mapper didn’t answer. Close this and try again.' };
    },
    { immediate: true },
);

const good = computed<TPlan | null>(() => (plan.value?.ok ? plan.value : null));
const jump = computed(() => good.value?.jump ?? null);
const landing = computed(() => jump.value?.landing ?? null);
const intoLanding = computed(() => (landing.value ? `${landing.value.name}${landing.value.gates > 0 ? `, then ${gatesWord(landing.value.gates)}` : ''}` : ''));

const rows = computed<TRow[]>(() => {
    const current = good.value;
    if (!current || current.here) return [];
    const list: TRow[] = [];
    const drive = current.jump;
    if (drive && !drive.now) {
        const same = drive.fastest === null;
        if (drive.safest) {
            list.push({ key: 'safest', kind: 'jump', title: same ? 'Best' : 'Safest', how: `${gatesWord(drive.safest.gates)} to ${drive.safest.to.name}`, then: `jump ${ly(drive.safest.ly)} to ${intoLanding.value}`, way: drive.safest, fuel: drive.safest.fuel });
        }
        if (drive.fastest) {
            list.push({ key: 'fastest', kind: 'jump', title: 'Fewest gates', how: `${gatesWord(drive.fastest.gates)} to ${drive.fastest.to.name}`, then: `jump ${ly(drive.fastest.ly)} to ${intoLanding.value}`, way: drive.fastest, fuel: drive.fastest.fuel });
        }
        if (drive.meet) {
            const meet = drive.meet;
            list.push({
                key: 'meet',
                kind: 'meet',
                title: 'Cyno pilot moves',
                how: meet.gates === 0 ? `Jump from ${meet.to.name} right away` : `${gatesWord(meet.gates)} to ${meet.to.name}`,
                then: `cyno ${gatesWord(meet.cyno_gates)} out in ${meet.cyno.name}: ${ly(meet.first_ly)}, then ${ly(meet.second_ly)} to ${intoLanding.value}`,
                way: meet,
                fuel: meet.fuel,
            });
        }
    }
    if (current.gates?.safest) {
        list.push({ key: 'gates-safest', kind: 'gates', title: current.gates.fastest ? 'Gates, safest' : 'Gates only', how: `${gatesWord(current.gates.safest.gates)} to ${current.exit.name}`, then: null, way: current.gates.safest, fuel: null });
    }
    if (current.gates?.fastest) {
        list.push({ key: 'gates-fastest', kind: 'gates', title: 'Gates, shortest', how: `${gatesWord(current.gates.fastest.gates)} to ${current.exit.name}`, then: null, way: current.gates.fastest, fuel: null });
    }
    return list;
});
const hops = computed(() => {
    const found = jump.value?.hops ?? null;
    // Two jumps from where the pilot is: "Cyno pilot moves" already says it.
    if (found?.stops.length === 2 && jump.value?.meet?.gates === 0) return null;
    return found && found.stops.length > 1 ? found : null;
});

// 31 Dec: who can light it, from the fits SeAT has (only that exact ship's own).
const fits = useShipProfiles(page.props.map?.slug ?? '');
const keptSafe = ref(new Map<number, boolean>());
watch(
    () => (jump.value?.lighters ?? []).map((lighter) => `${lighter.character_id}:${lighter.ship_type_id ?? 0}`).join(','),
    () => {
        const members = (jump.value?.lighters ?? []).flatMap((lighter) => (lighter.ship_type_id === null ? [] : [{ character_id: lighter.character_id, ship_type_id: lighter.ship_type_id }]));
        void fits.readOnce(members);
    },
);
const lighters = computed(() => {
    const drive = jump.value;
    if (!drive) return [];
    const list = drive.lighters.map((lighter) => ({ ...lighter, keep_safe: keptSafe.value.get(lighter.character_id) ?? lighter.keep_safe }));
    return whoCanLight(drive.hull, list, (lighter) => {
        const profile = lighter.ship_type_id === null ? null : profileFor(lighter.character_id, lighter.ship_type_id);
        return profile?.source === 'seat' ? profile.modules : null;
    });
});
const CAN: Record<TCanLight, { text: string; tone: string }> = {
    yes: { text: 'cyno fitted', tone: 'text-emerald-400' },
    unknown: { text: 'fit not known: check', tone: 'text-amber-400' },
    wrong: { text: 'a cyno this ship can’t land on', tone: 'text-amber-400' },
    none: { text: 'no cyno fitted', tone: 'text-muted-foreground' },
};
async function keepSafe(id: number, on: boolean): Promise<void> {
    keptSafe.value = new Map(keptSafe.value).set(id, on);
    const answer = await jsonFetch<{ keep_safe: boolean }>(CharacterKeepSafeController.update(id).url, 'PUT', { keep_safe: on });
    if (answer) return;
    keptSafe.value = new Map(keptSafe.value).set(id, !on);
    toast.error('That wasn’t saved. Try again.');
}

const canSetDesto = computed(() => onlineCharacters.value.some((character) => character.id === good.value?.pilot.id));
const isWaiting = computed(() => waiting.value !== null && waiting.value.characterId === good.value?.pilot.id && waiting.value.exitId === good.value?.exit.id);

function setDesto(row: TRow): void {
    if (!good.value || row.way.waypoints.length === 0) return;
    setRouteWaypoints(row.way.waypoints, [good.value.pilot.id]);
}

async function copy(row: TRow | null): Promise<void> {
    if (!good.value) return;
    const text = wayText(good.value, row?.kind ?? 'hops', row?.way ?? null);
    try {
        await focusedClipboard().writeText(text);
        toast.success('Copied', { description: text });
    } catch {
        toast.message('Way in', { description: text });
    }
}

function fatigueLeft(ends: string): string | null {
    const minutes = Math.round((Date.parse(ends) - Date.now()) / 60_000);
    if (minutes <= 0) return null;
    return minutes >= 60 ? `${Math.floor(minutes / 60)}h ${minutes % 60}m` : `${minutes}m`;
}
const fatigue = computed(() => (jump.value?.fatigue_ends ? fatigueLeft(jump.value.fatigue_ends) : null));
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent class="max-h-[85vh] overflow-y-auto sm:max-w-xl">
            <DialogHeader>
                <DialogTitle class="font-display">Bring a pilot to {{ good ? exitName(good.exit) : 'this exit' }}</DialogTitle>
                <DialogDescription v-if="good">
                    {{ good.pilot.name }} is in {{ good.pilot.system.name }} ({{ good.pilot.system.security.toFixed(1) }}){{ good.pilot.ship ? `, ${good.pilot.ship}` : '' }}{{ good.pilot.online ? '' : ', offline' }}.
                </DialogDescription>
                <DialogDescription v-else>Pick one of your pilots in k-space.</DialogDescription>
            </DialogHeader>

            <Select v-if="pilots.length" v-model="picked">
                <SelectTrigger class="w-full"><SelectValue placeholder="Pick a pilot" /></SelectTrigger>
                <SelectContent>
                    <SelectItem v-for="pilot in pilots" :key="pilot.character_id" :value="String(pilot.character_id)">
                        {{ pilot.name }} · {{ pilot.ship ?? 'ship not known' }} · {{ pilot.system.name }}{{ pilot.online ? '' : ' · offline' }}
                    </SelectItem>
                </SelectContent>
            </Select>
            <p v-else class="text-sm text-muted-foreground">None of your pilots is in k-space right now.</p>

            <p v-if="loading && !plan" class="text-sm text-muted-foreground">Working out the ways in…</p>
            <p v-else-if="plan && !plan.ok" class="text-sm text-amber-400">{{ plan.reason }}</p>

            <template v-if="good">
                <p v-if="good.here" class="text-sm text-emerald-400">{{ good.pilot.name }} is already there.</p>
                <p v-if="!good.linked" class="text-sm text-amber-400">This system isn’t linked to home on the map any more.</p>
                <p v-if="good.fits === 'no'" class="text-sm font-medium text-red-400">Too big: a hole between here and home is too small for this ship.</p>
                <p v-else-if="good.fits === 'unknown' && jump" class="text-sm text-amber-400">Check the holes to home first: the size of one isn’t known.</p>

                <div v-if="jump?.now" class="rounded-md border border-emerald-500/50 bg-emerald-500/10 p-3 text-sm">
                    <b class="text-emerald-400">In jump range now:</b> {{ ly(jump.now.ly) }} to {{ intoLanding }}<template v-if="fuelText(jump.now.fuel)">, {{ fuelText(jump.now.fuel) }}</template>.
                </div>

                <div v-for="row in rows" :key="row.key" class="grid gap-1 rounded-md border p-3 text-sm">
                    <div class="flex items-start gap-2">
                        <div class="min-w-0 flex-1">
                            <div class="flex flex-wrap items-baseline gap-x-2">
                                <span class="font-semibold">{{ row.title }}</span>
                                <span v-if="row.way.gates > 0" class="text-xs" :class="row.way.low === 0 ? 'text-emerald-400' : 'text-amber-400'">{{ lowText(row.way.low) }}</span>
                            </div>
                            <div>{{ row.how }}<template v-if="row.then">, {{ row.then }}</template></div>
                        </div>
                        <Button v-if="row.way.gates > 0" size="sm" variant="secondary" :disabled="!canSetDesto" :title="canSetDesto ? 'Waypoints in game that keep autopilot on this way' : 'Only for a pilot that is online'" @click="setDesto(row)">Set desto</Button>
                        <Button size="sm" variant="ghost" @click="copy(row)">Copy</Button>
                    </div>
                    <div v-if="row.fuel !== null || row.way.kills.length" class="text-xs text-muted-foreground">
                        <span v-if="row.fuel !== null">{{ fuelText(row.fuel) }}</span>
                        <span v-if="row.fuel !== null && row.way.kills.length"> · </span>
                        <span v-if="row.way.kills.length" class="text-amber-400">Kills in EVE’s last hourly numbers: {{ killsText(row.way.kills) }}</span>
                    </div>
                </div>

                <div v-if="hops" class="grid gap-1 rounded-md border p-3 text-sm">
                    <div class="flex items-start gap-2">
                        <div class="min-w-0 flex-1">
                            <div class="font-semibold">No gates, {{ hops.stops.length }} jumps</div>
                            <div>Cynos in {{ hops.stops.map((stop) => `${stop.name} ${stop.security.toFixed(1)} (${ly(stop.ly)})`).join(' → ') }}</div>
                        </div>
                        <Button size="sm" variant="ghost" @click="copy(null)">Copy</Button>
                    </div>
                    <div v-if="fuelText(hops.fuel)" class="text-xs text-muted-foreground">{{ fuelText(hops.fuel) }}</div>
                </div>
                <p v-if="jump && !jump.landing" class="text-sm text-muted-foreground">No jump in: a cyno can’t be lit in {{ good.exit.name }}.</p>
                <p v-if="!good.here && !rows.length && !hops && !jump?.now" class="text-sm text-muted-foreground">No way there by gates{{ jump ? ' or jump drive' : '' }}.</p>

                <div v-if="jump" class="grid gap-0.5 text-xs text-muted-foreground">
                    <span>{{ jump.hull }}, Jump Drive Calibration {{ jump.jdc }}{{ jump.assumed ? ' (guessed: skills not shared with the mapper)' : '' }}: {{ ly(jump.range_ly) }}. Lands on {{ jump.cyno }}.</span>
                    <span v-if="fatigue" class="text-amber-400">Jump fatigue: {{ fatigue }} left.</span>
                </div>

                <div v-if="landing" class="grid gap-1 rounded-md border p-3 text-sm">
                    <div class="font-semibold">Who can light in {{ landing.name }}</div>
                    <p v-if="!lighters.length" class="text-muted-foreground">None of your other pilots is online in k-space.</p>
                    <div v-for="lighter in lighters" :key="lighter.character_id" class="flex items-center gap-2" :class="{ 'opacity-60': lighter.keep_safe }">
                        <div class="min-w-0 flex-1">
                            <span class="font-medium">{{ lighter.name }}</span>
                            <span class="text-muted-foreground"> · {{ lighter.ship ?? 'ship not known' }} · {{ lighter.gates === 0 ? 'already there' : `${gatesWord(lighter.gates)} away in ${lighter.system.name}` }}</span>
                            <span v-if="lighter.keep_safe" class="text-red-400"> · too valuable to light</span>
                            <span v-else :class="CAN[lighter.can].tone"> · {{ CAN[lighter.can].text }}{{ lighter.cynos.length ? ` (${lighter.cynos.join(', ')})` : '' }}</span>
                        </div>
                        <Button size="sm" variant="ghost" :title="lighter.keep_safe ? 'May light a cyno again' : 'Never suggest this pilot for a cyno'" @click="keepSafe(lighter.character_id, !lighter.keep_safe)">
                            {{ lighter.keep_safe ? 'May light' : 'Too valuable' }}
                        </Button>
                    </div>
                </div>

                <div v-if="!good.here && !jump?.now && (rows.length || hops)" class="flex justify-end">
                    <Button v-if="isWaiting" size="sm" variant="secondary" @click="stopWaiting()">Stop waiting</Button>
                    <Button v-else size="sm" @click="wait(good), (open = false)">{{ jump ? 'Tell me when in range' : 'Tell me on arrival' }}</Button>
                </div>
            </template>
        </DialogContent>
    </Dialog>
</template>
