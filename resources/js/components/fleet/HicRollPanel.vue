<script setup lang="ts">
import HicRollView from '@/components/fleet/HicRollView.vue';
import type { TFleetShip } from '@/composables/useFleet';
import { addLook, hicRollId, looksAt, rollNow, rollPilots, saveLooks } from '@/composables/useHicRoll';
import { useJumpingHot } from '@/composables/useJumpingHot';
import type { TRollTarget } from '@/composables/useRollHole';
import { profileFor } from '@/composables/useShipProfiles';
import { hicRoll, type TRollNow } from '@/lib/hicRoll';
import { updateMapConnection } from '@/map/actions/updateMapConnection';
import { useIntervalFn, useLocalStorage } from '@vueuse/core';
import { computed, ref, watch } from 'vue';

/** 30 Dec: the HIC roll helper on one pipe: follows the jump log, says the next step (lib/hicRoll). */
const { target, ships, ends } = defineProps<{ target: TRollTarget; ships: TFleetShip[]; ends: { home: number | null; far: number | null } }>();

const at = ref(Date.now());
useIntervalFn(() => (at.value = Date.now()), 1000);

const looks = computed(() => looksAt(target.id));
const statusLogged = computed(() => Math.max(0, target.logged - (target.connection.jumps_mass_since_status ?? 0)));
const crew = computed(() => rollPilots(ships, target.connection.jumps ?? [], ends, at.value));
const now = computed(() => ({
    ...rollNow(
        { total: target.hole.total, maxJump: target.hole.maxJump, status: target.hole.status ?? 'fresh', statusLogged: statusLogged.value },
        target.logged,
        looks.value,
    ),
    lastDirection: crew.value.lastDirection,
}));
const advice = computed(() => hicRoll(crew.value.pilots, now.value));

const notes = computed(() => {
    const list: string[] = [];
    if (!now.value.consistent)
        list.push(
            "The log and what was seen don't fit together: a jump is missing from the log, or a mark is wrong. Counting from the hole's type only.",
        );
    const guessed = ships.filter(
        (ship) =>
            (profileFor(ship.character_id, ship.ship_type_id)?.source ?? 'hull') === 'hull' &&
            crew.value.pilots.some((pilot) => pilot.id === ship.character_id),
    );
    if (guessed.length) list.push(`No fit known for ${guessed.map((ship) => ship.name).join(', ')}: their masses are guesses (no Higgs counted).`);
    if (crew.value.away.length) list.push(`Not at the hole: ${crew.value.away.join(', ')}.`);
    return list;
});

function look(status: TRollNow['status']): void {
    saveLooks(target.id, addLook(looks.value, status, target.logged));
    if (status !== (target.hole.status ?? 'fresh')) updateMapConnection(target.connection, { mass_status: status });
}

const auto = useLocalStorage('hic-roll-auto-switch', true);
const { hot, thread, setHot, setThread } = useJumpingHot();
watch(
    [() => advice.value.mode, auto],
    ([mode, on]) => {
        if (!on || !mode) return;
        if (hot.value !== (mode === 'hot')) setHot(mode === 'hot');
        if (thread.value !== (mode === 'thread')) setThread(mode === 'thread');
    },
    { immediate: true },
);
</script>

<template>
    <HicRollView
        :advice="advice"
        :pilots="crew.pilots"
        :now="now"
        :notes="notes"
        :auto="auto"
        @look="look"
        @again="saveLooks(target.id, [])"
        @auto="auto = $event"
        @stop="hicRollId = null"
    />
</template>
