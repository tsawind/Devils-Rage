<script setup lang="ts">
import { holeTypeCode } from '@/lib/chainNumbering';
import { usePilotNames } from '@/composables/usePilotNames';
import { isDark } from '@/composables/useIsDark';
import EdgeBadges from '@/map/components/edges/EdgeBadges.vue';
import EdgeCameraMarks from '@/map/components/edges/EdgeCameraMarks.vue';
import { useCameras } from '@/composables/useCameras';
import { badgeSize, type EdgeIndicator } from '@/map/components/edges/badgeWidth';
import { scalePoint } from '@/map/core/coords';
import { setPillSize, usePillSpots } from '@/map/store/pillLayout';
import { tryUseMapStore } from '@/map/store/mapStore';
import { copyForwardBookmark, forwardSides } from '@/map/holeBookmark';
import { useMinuteNow } from '@/composables/useMinuteNow';
import { holeAge } from '@/lib/holeAge';
import { uncheckedFor } from '@/lib/holeChecked';
import { guessHole } from '@/map/holeGuess';
import { describeEstimate, estimateConnectionMass, formatMass, isFrigateHole, massHints, pipeWidth } from '@/lib/massEstimate';
import { SHIP_SIZE_LETTERS } from '@/lib/shipSize';
import { edgePathAndCenter, lightningPath, loopMarkPoint } from '@/map/core/geometry/paths';
import type { EdgeGeometry } from '@/map/core/types';
import type { TMapConnection } from '@/pages/maps';
import type { TShipSize } from '@/types/models';
import { computed, inject, onBeforeUnmount, watch, type Ref } from 'vue';

type Props = {
    geometry: EdgeGeometry;
    /**
     * The connection being drawn, or null for the pending "new connection" ghost:
     * with no connection every status field reads undefined, which reproduces the
     * old bare `<MapConnection :from :to />` (neutral dashed curve, no badges).
     */
    connection?: TMapConnection | null;
    isOnRoute?: boolean;
    rallyDirection?: 'forward' | 'reverse' | null;
    /** Combat chain color: a glowing band behind the line in that color. */
    chainColor?: string | null;
    /** Patch 35: the static being rage rolled: a pulsing red band. */
    rolling?: boolean;
    /** A loop (patch 12): not how either end was found. Patch 39: a lightning mark mid-pipe. */
    isLoop?: boolean;
    /** Pipes drawn this much thinner (patch 13: compact combat lanes). */
    pipeScale?: number;
    /** Patch 17: draw only the halo under the pipe (the first pass in the edge layer). */
    haloOnly?: boolean;
    /** Patch 17/18: the two systems' classes (and the K162 side's), for a guessed size while the hole's type is unknown. */
    endClasses?: readonly [string | null, string | null] | null;
    k162Class?: string | null;
    /** Patch 18b: which end the static comes from; doubt = one of two holes of its type ("Static?"). */
    staticEnd?: { side: 'from' | 'to'; doubt: boolean } | null;
    scale: number;
};

// Patch 40c: who is watching, for the 👁 on the pill.
const { detail: pilotDetail } = usePilotNames();
const {
    geometry,
    connection = null,
    isOnRoute = false,
    rallyDirection = null,
    chainColor = null,
    rolling = false,
    isLoop = false,
    pipeScale = 1,
    endClasses = null,
    k162Class = null,
    staticEnd = null,
    haloOnly = false,
    scale,
} = defineProps<Props>();

const emit = defineEmits<{
    (e: 'connectionContextMenu', event: MouseEvent): void;
    (e: 'connectionClick', event: MouseEvent): void;
}>();

const isStargate = computed(() => connection?.type === 'stargate');

/** 'elbow' is the tree-style rounded elbow + slim stroke; 'curve' the original free-layout style. */
const isOrthogonal = computed(() => geometry.kind === 'elbow');

const massStatus = computed(() => connection?.mass_status);
const lifetime = computed(() => connection?.lifetime_status);

/** The SVG path and badge-cluster centre in screen pixels; the one place scale is applied. */
const path = computed(() => edgePathAndCenter(geometry, scale));
/** Patch 39: the loop's lightning mark, mid-pipe. */
const loopMark = computed(() => (isLoop ? lightningPath(loopMarkPoint(geometry, scale)) : ''));

const scaledFrom = computed(() => scalePoint(geometry.from, scale));
const scaledTo = computed(() => scalePoint(geometry.to, scale));

/**
 * Stargates carry the column default of 'large' without it meaning anything,
 * so only wormholes get a size letter.
 */
function getShipSizeLabel(size?: TShipSize | null): string | null {
    if (!size || isStargate.value) return null;

    return SHIP_SIZE_LETTERS[size];
}

const indicators = computed<EdgeIndicator[]>(() => {
    const items: EdgeIndicator[] = [];

    // Patch 21: the static sits inside the pill. Patch 54: in yellow ("Static?" dashed yellow when in doubt).
    if (staticEnd) {
        items.push({
            type: 'static',
            label: staticEnd.doubt ? 'Static?' : 'Static',
            strong: staticEnd.doubt,
            fill: 'var(--color-yellow-500)',
            stroke: 'var(--color-yellow-600)',
            copy: forwardCopy.value === 'on' ? 'on' : undefined,
        });
    }

    if (isStargate.value) {
        items.push({
            type: 'gate',
            fill: 'var(--color-sky-500)',
            stroke: 'var(--color-sky-600)',
        });
    }

    if (connection?.preserve_mass) {
        items.push({
            type: 'preserve',
            fill: 'var(--color-emerald-500)',
            stroke: 'var(--color-emerald-600)',
        });
    }

    // Patch 18: the pipe's size is a guess (patch 20: with the size when the possible holes agree).
    if (guessedMass.value) {
        const sized = !connection?.ship_size && guess.value?.size ? ` ${SHIP_SIZE_LETTERS[guess.value.size]}` : '';
        items.push({ type: 'text', label: `≈${sized}`, fill: 'var(--color-neutral-400)', stroke: 'var(--color-neutral-500)' });
    }

    const shipSizeLabel = getShipSizeLabel(connection?.ship_size);
    if (shipSizeLabel) {
        items.push({
            type: 'text',
            label: shipSizeLabel,
            fill: 'var(--color-neutral-500)',
            stroke: 'var(--color-neutral-600)',
            // Patch 21: a plain left / right arrow (from where it opened toward its K162 exit).
            arrow: arrowDirection.value,
        });
    }

    // Patch 37: the logged jumps may have pushed it into the next band: an amber "?".
    if (hints.value.mayBe || hints.value.shouldBe) items.push({ type: 'checknow', fill: 'var(--color-amber-400)', stroke: 'var(--color-amber-500)' });

    // Patch 37: nobody checked, jumped or changed it for 4 h: a light purple "?".
    if (unchecked.value) items.push({ type: 'unchecked', fill: 'var(--color-purple-400)', stroke: 'var(--color-purple-500)' });

    // Patch 21: the hole's type on the second line of the pill.
    // 29 Dec: the special types without mass data (J377) are named too.
    const special = (connection?.signatures ?? []).map((signature) => holeTypeCode(signature)).find((code) => code && !code.startsWith('K162'));
    const typeName = holeType.value?.name ?? special ?? ((connection?.signatures ?? []).some((signature) => signature.wormhole?.name?.startsWith('K162')) ? 'K162' : null);
    if (typeName && !isStargate.value) {
        items.push({ type: 'text', role: 'type', label: typeName, fill: 'var(--color-neutral-500)', stroke: 'var(--color-neutral-600)', copy: forwardCopy.value ?? undefined });
    } else if (!isStargate.value && connection && forwardCopy.value) {
        // Patch 37: an untyped jumped hole still gets its copy chip.
        items.push({ type: 'text', role: 'type', label: '???', fill: 'var(--color-neutral-500)', stroke: 'var(--color-neutral-600)', copy: forwardCopy.value });
    }

    if (massStatus.value && massStatus.value !== 'fresh') {
        items.push({
            type: 'weight',
            fill: massStatus.value === 'critical' ? 'var(--color-red-500)' : 'var(--color-amber-500)',
            stroke: massStatus.value === 'critical' ? 'var(--color-red-600)' : 'var(--color-amber-600)',
        });
    }

    // Patch 33: the jump log says more went through than this hole can ever hold.
    if (connection?.should_have_rolled) {
        items.push({ type: 'eol', label: 'ROLLED?', strong: true, fill: 'var(--color-red-700)', stroke: 'var(--color-red-800)' });
    }

    // Patch 37: closure imminent: a pulsing dark-red CLOSING.
    if (lifetime.value === 'imminent') {
        items.push({ type: 'eol', label: 'CLOSING', strong: true, closing: true, fill: 'var(--color-red-800)', stroke: 'var(--color-red-900)' });
    }
    // Patch 21: end of life inside the pill, in purple ("EOL!" when critical).
    else if (lifetime.value === 'eol' || lifetime.value === 'critical') {
        const critical = lifetime.value === 'critical';
        items.push({ type: 'eol', label: critical ? 'EOL!' : 'EOL', strong: critical, fill: critical ? 'var(--color-fuchsia-600)' : 'var(--color-purple-700)', stroke: 'var(--color-purple-800)' });
    } else if (lifetime.value && lifetime.value !== 'healthy') {
        items.push({ type: 'clock', fill: 'var(--color-purple-500)', stroke: 'var(--color-purple-600)' });
    }
    // Patch 16: a faint clock once the hole is near the end of its type's lifetime and nobody checked.
    else if (age.value?.likelyEol) {
        items.push({ type: 'clock', fill: 'var(--color-purple-500)', stroke: 'var(--color-purple-600)', faint: true });
    }

    // Patch 40c: watching is a little 👁 hovering on the pill (EdgeBadges); "every jump logged" shows as ✓ log.
    if (connection?.mass_counting_since) items.push({ type: 'eol', label: '✓ log', fill: 'var(--color-sky-700)', stroke: 'var(--color-sky-800)' });

    // Patch 37: someone is "⚖ Adding mass…" on this hole.
    if (connection?.mass_session) {
        const by = (connection.mass_session.by ?? '').split(' ')[0].slice(0, 9);
        items.push({ type: 'eol', label: by ? `⚖ ${by}` : '⚖', fill: 'var(--color-sky-600)', stroke: 'var(--color-sky-700)' });
    }

    return items;
});

// ---- Direction (patch 13) -----------------------------------------------------
// A hole opens on one side and exits as a K162 on the other: the arrow next to
// the size letter points from where it opened toward its exit.

/** The map system the hole opened in, or null when neither side's type is known. */
const spawnSystemId = computed<number | null>(() => {
    if (!connection) return null;
    for (const signature of connection.signatures ?? []) {
        const name = signature.wormhole?.name;
        if (!name) continue;
        if (!name.startsWith('K162')) return signature.map_solarsystem_id;
        // The K162 side is the exit: it opened on the other side.
        return signature.map_solarsystem_id === connection.from_map_solarsystem_id ? connection.to_map_solarsystem_id : connection.from_map_solarsystem_id;
    }
    return null;
});

/** Screen angle (degrees) of the arrow, from the side it opened on toward the exit. */
const arrowAngle = computed<number | null>(() => {
    const spawn = spawnSystemId.value;
    if (spawn === null || !connection) return null;
    const forward = spawn === connection.from_map_solarsystem_id;
    const from = forward ? scaledFrom.value : scaledTo.value;
    const to = forward ? scaledTo.value : scaledFrom.value;
    return (Math.atan2(to.y - from.y, to.x - from.x) * 180) / Math.PI;
});

/**
 * Patch 21: left / right on the pill. Patch 23: a hub lane runs straight up or down, so its
 * pill points up or down.
 */
const arrowDirection = computed<'left' | 'right' | 'up' | 'down' | null>(() => {
    const angle = arrowAngle.value;
    if (angle === null) return null;
    if (geometry.kind === 'elbow' && geometry.pillAt) return angle > 0 ? 'down' : 'up';
    return Math.abs(angle) <= 90 ? 'right' : 'left';
});

// ---- Mass pipe (patch 12) -----------------------------------------------------
// The line is drawn as a pipe: its outline is the hole's size when new, the
// lighter band what could be left at most, the solid core what is left at least.

/** The hole's type from either side's signature (never the K162 side). */
const holeType = computed(() => {
    for (const signature of connection?.signatures ?? []) {
        const wormhole = signature.wormhole;
        if (wormhole && !wormhole.name.startsWith('K162') && wormhole.total_mass > 0) return wormhole;
    }
    return null;
});

/**
 * Patch 18: no type known yet: a guessed pipe; a frigate size stays thin.
 * Patch 20: from the hole types that fit both ends (and which end is the K162):
 * one left = "probably N432" drawn as that type, several of one size = that size.
 */
const guess = computed(() => {
    if (isStargate.value || !connection || holeType.value || connection.ship_size === 'frigate' || !endClasses) return null;
    const [fromClass, toClass] = endClasses;
    const spawnClass = k162Class ? (k162Class === fromClass ? toClass : fromClass) : null;
    return guessHole({ k162Class, spawnClasses: spawnClass ? [spawnClass] : null, endClasses });
});
const guessedMass = computed(() => guess.value?.total ?? null);

const estimate = computed(() => {
    if (isStargate.value || !connection) return null;
    const total = holeType.value?.total_mass ?? guessedMass.value;
    if (!total) return null;
    // Patch 33: every logged jump is mass gone; the ones since the status was set also count against its band.
    return estimateConnectionMass(total, connection, massStatus.value);
});

/** Patch 37: should be Crit / Reduced by now (amber-red pipe), or may have crossed a line (amber "?"). */
const hints = computed(() =>
    connection
        ? massHints({
              estimate: estimate.value,
              totalMass: holeType.value?.total_mass ?? guessedMass.value,
              status: massStatus.value,
              jumpedSinceStatus: connection.jumps_mass_since_status ?? connection.jumps_mass_sum,
          })
        : { shouldBe: null, mayBe: null },
);

const pipe = computed(() => {
    const current = estimate.value;
    if (!current) return null;
    const factor = Math.min(scale, 1.5) * pipeScale;
    // Patch 20: dark ink pipes in light mode.
    const color =
        massStatus.value === 'critical'
            ? '#ef4444'
            : hints.value.shouldBe === 'critical'
              ? '#ea580c'
              : massStatus.value === 'reduced'
                ? '#f59e0b'
                : isDark.value
                  ? '#a3a3a3'
                  : '#57534e';
    // Frigate holes always draw thin, whatever their mass (patch 13).
    const width = (mass: number) => (isFrigateHole(holeType.value?.maximum_jump_mass) ? (mass > 0 ? 2 : 0) : pipeWidth(mass) * factor);
    return {
        outline: width(current.capacity) + 2,
        hollow: width(current.capacity),
        max: width(current.max),
        min: width(current.min),
        color,
    };
});

// ---- Age (patch 16) -------------------------------------------------------------
const now = useMinuteNow();
/** Patch 37: how long nobody checked, jumped or changed this hole, once it is 4 h or more. */
const unchecked = computed(() => (connection && !isStargate.value ? uncheckedFor(connection, now.value) : null));
const age = computed(() => {
    if (!connection || isStargate.value) return null;
    return holeAge({
        seen: [connection.created_at, ...(connection.signatures ?? []).map((signature) => signature.created_at)],
        now: now.value,
        maximumLifetime: holeType.value?.maximum_lifetime ?? null,
        lifetimeStatus: connection.lifetime_status,
        lifetimeUpdatedAt: connection.lifetime_status_updated_at,
    });
});

/** Patch 37: an old chain's pipe that came back with a reconnect: faded until someone jumps, marks or checks it. */
const fromMemory = computed(() => Boolean(connection?.from_memory));

const pipeTitle = computed(() => {
    const memory = fromMemory.value ? 'From an old chain (came back with a reconnect): may be gone, check it in game' : null;
    const title = pipeTitleWithCheck.value;
    if (!memory) return title;
    return title ? `${memory} · ${title}` : memory;
});

const pipeTitleWithCheck = computed(() => {
    const base = pipeTitleBase.value;
    if (!unchecked.value) return base;
    const note = `Not checked for ${unchecked.value}: look at Show Info (right-click → ✓ Checked in game)`;
    return base ? `${note} · ${base}` : note;
});

const pipeTitleBase = computed(() => {
    if (!connection) return undefined;
    const seen = age.value ? `${age.value.label}${age.value.likelyEol ? ' · likely EOL' : ''}` : null;
    const current = estimate.value;
    if (!current) return seen ?? undefined;
    const jumps = connection.jumps_count ?? 0;
    if (!holeType.value) {
        const probably = guess.value?.name ? `probably ${guess.value.name} (only hole that fits; frigate holes aside) · ` : '';
        return `Type not known: ${probably}guessed ${formatMass(guessedMass.value ?? 0)} kg hole · ${describeEstimate(current)} · ${jumps} ${jumps === 1 ? 'jump' : 'jumps'} logged${seen ? ` · ${seen}` : ''}`;
    }
    return `${holeType.value.name}: ${describeEstimate(current)} · ${formatMass(holeType.value.total_mass)} kg hole · ${jumps} ${jumps === 1 ? 'jump' : 'jumps'} logged (${formatMass(connection.jumps_mass_sum ?? 0)} kg)${seen ? ` · ${seen}` : ''}`;
});

// ---- Pill (patch 21) ---------------------------------------------------------------
// One pill per pipe, placed with all the others (clear of bends, boxes and other pills).
const store = tryUseMapStore();

/** Patch 37: the pill's green type chip copies the forward bookmark (faint while the near-side sig isn't pasted). */
const forwardCopy = computed<'on' | 'faint' | null>(() => {
    if (!store || !connection || isStargate.value || haloOnly) return null;
    const sides = forwardSides(store, connection);
    if (!sides) return null;
    return sides.pasted ? 'on' : 'faint';
});
const pillSpots = store ? usePillSpots(store) : null;
const pillId = computed(() => (store && connection && !haloOnly ? geometry.id : null));
watch(
    [pillId, () => badgeSize(indicators.value)],
    ([id, size], previous) => {
        if (!store) return;
        const before = previous?.[0] ?? null;
        if (before !== null && before !== id) setPillSize(store, before, null);
        if (id !== null) setPillSize(store, id, size);
    },
    { immediate: true },
);
onBeforeUnmount(() => {
    if (store && pillId.value !== null) setPillSize(store, pillId.value, null);
});
const pill = computed(() => {
    const spot = pillId.value !== null ? pillSpots?.value?.get(pillId.value) : null;
    return spot ? { center: { x: spot.x, y: spot.y }, dot: spot.dot } : { center: path.value.center, dot: false };
});

// Patch 62: cameras (only drawn once the map has any camera or activity, so plain maps pay nothing).
const { pipeActivity, pipeCameras } = useCameras();
const cameraWatch = computed(() => Boolean(connection && (pipeCameras.value.has(connection.id) || pipeActivity.value.has(connection.id))));
const pillSize = computed(() => badgeSize(indicators.value));

function getDashArray(): string | undefined {
    if (!massStatus.value) return '0';
    if (lifetime.value === 'eol' || lifetime.value === 'critical' || lifetime.value === 'imminent') return '2,6';
    return undefined;
}

/** Patch 37: the map's pill layer (above every pipe); not there in tests or the drag ghost. */
const pillLayer = inject<Readonly<Ref<SVGGElement | null>> | null>('edgePillLayer', null);
const pillTarget = computed(() => pillLayer?.value ?? null);
</script>

<template>
    <!-- Patch 17: halo pass (drawn for every pipe before any pipe): a thin dark gap around it, so a
         dotted pipe crossing it reads as passing under, without cutting into neighbouring pipes -->
    <path
        v-if="haloOnly"
        v-show="pipe"
        :d="path.d"
        fill="none"
        :stroke-width="(pipe?.outline ?? 0) + 5"
        stroke-linejoin="round"
        class="pointer-events-none stroke-stone-100 dark:stroke-neutral-950"
    />
    <g v-else pointer-events="visiblePainted" class="group text-stone-600 dark:text-neutral-700" :opacity="fromMemory ? 0.4 : undefined">
        <!-- Patch 35: the static being rage rolled glows red -->
        <path
            v-if="rolling"
            :d="path.d"
            stroke="#dc2626"
            fill="none"
            :stroke-width="isOrthogonal ? 14 : 18"
            stroke-linejoin="round"
            stroke-linecap="round"
            class="rage-pipe pointer-events-none"
        />
        <!-- Combat chain: a soft band in the chain's color behind the connection, so the chain reads as one colored path. -->
        <template v-if="chainColor">
            <path :d="path.d" :stroke="chainColor" fill="none" :stroke-width="isOrthogonal ? 9 : 14" stroke-opacity="0.18" stroke-linejoin="round" stroke-linecap="round" />
            <path :d="path.d" :stroke="chainColor" fill="none" :stroke-width="isOrthogonal ? 4 : 7" stroke-opacity="0.55" stroke-linejoin="round" stroke-linecap="round" />
        </template>
        <!-- Mass pipe: outline = size when new, light band = could be up to, solid core = at least -->
        <template v-if="pipe">
            <path
                :d="path.d"
                stroke="currentColor"
                fill="none"
                :stroke-width="pipe.outline"
                stroke-opacity="0.5"
                stroke-linejoin="round"
                :stroke-dasharray="fromMemory ? '3,4' : undefined"
                class="pointer-events-none"
            />
            <path :d="path.d" fill="none" :stroke-width="pipe.hollow" stroke-linejoin="round" class="pointer-events-none stroke-stone-100 dark:stroke-neutral-950" />
            <path v-if="pipe.max > 0" :d="path.d" :stroke="pipe.color" fill="none" :stroke-width="pipe.max" stroke-opacity="0.35" stroke-linejoin="round" class="pointer-events-none" />
            <path v-if="pipe.min > 0" :d="path.d" :stroke="pipe.color" fill="none" :stroke-width="pipe.min" stroke-linejoin="round" class="pointer-events-none" />
        </template>
        <!-- Stargates are permanent, so they draw a single solid line instead of the wormhole's mass/lifetime styling. -->
        <path
            v-if="isStargate"
            :d="path.d"
            stroke="currentColor"
            fill="none"
            :stroke-width="isOrthogonal ? 1.5 : 4"
            stroke-linejoin="round"
            stroke-linecap="round"
            :data-highlighted="isOnRoute"
            class="cursor-pointer text-sky-500 transition-colors duration-200 ease-in-out group-hover:text-sky-400"
        />
        <path
            v-if="!isStargate && (massStatus === 'fresh' || lifetime === 'eol' || lifetime === 'critical')"
            :d="path.d"
            stroke="currentColor"
            fill="none"
            :stroke-width="isOrthogonal ? 1.5 : 4"
            stroke-linejoin="round"
            stroke-linecap="round"
            :stroke-dasharray="getDashArray()"
            :data-lifetime="lifetime"
            :data-highlighted="isOnRoute"
            class="cursor-pointer text-stone-600 transition-colors duration-200 ease-in-out group-hover:text-stone-500 dark:text-neutral-700 dark:group-hover:text-neutral-600"
        />
        <path
            v-if="!isStargate && massStatus !== 'fresh'"
            :d="path.d"
            stroke="currentColor"
            fill="none"
            :stroke-width="isOrthogonal ? 1.5 : 4"
            stroke-linejoin="round"
            stroke-linecap="round"
            stroke-dasharray="2,6"
            stroke-dashoffset="4"
            :data-connection-status="massStatus"
            :data-highlighted="isOnRoute"
            class="cursor-pointer transition-colors duration-200 ease-in-out"
        />
        <!-- Patch 39: a loop (not how either end was found): a lightning zigzag in the middle, in the pipe's own colours -->
        <g v-if="isLoop" class="pointer-events-none">
            <title>A loop: this hole joins two systems already on the map</title>
            <path :d="loopMark" fill="none" :stroke-width="7" stroke-linejoin="round" stroke-linecap="round" class="stroke-stone-100 dark:stroke-neutral-950" />
            <path :d="loopMark" fill="none" stroke="currentColor" :stroke-width="2.5" stroke-linejoin="round" stroke-linecap="round" class="text-stone-500 dark:text-neutral-400" />
        </g>
        <!-- Rally route animated overlay -->
        <template v-if="rallyDirection">
            <path
                :d="path.d"
                stroke="var(--color-pink-400)"
                fill="none"
                :stroke-width="isOrthogonal ? 4 : 6"
                stroke-linejoin="round"
                stroke-opacity="0.3"
            />
            <path
                :d="path.d"
                stroke="var(--color-pink-400)"
                fill="none"
                :stroke-width="isOrthogonal ? 1.5 : 3"
                stroke-linejoin="round"
                stroke-linecap="round"
                stroke-dasharray="8,12"
                :class="rallyDirection === 'reverse' ? 'rally-route-animated-reverse' : 'rally-route-animated'"
            />
        </template>
        <path
            :d="path.d"
            stroke="transparent"
            fill="none"
            stroke-width="24"
            class="hover-path cursor-pointer transition-colors duration-200"
            @contextmenu="(event) => emit('connectionContextMenu', event)"
            @click="(event) => emit('connectionClick', event)"
            @pointerdown.stop
        >
            <title v-if="pipeTitle">{{ pipeTitle }}</title>
        </path>
        <!-- Patch 37: drawn after the wide click path, so clicks on the pill (and its copy chip) reach it -->
        <!-- Connection status indicators -->
        <!-- Patch 37: pills sit on their own layer above every pipe (a later pipe never covers one) -->
        <Teleport defer :to="pillTarget ?? 'body'" :disabled="!pillTarget">
            <g class="text-stone-600 dark:text-neutral-700" :opacity="fromMemory ? 0.4 : undefined">
                <EdgeBadges
                    :indicators="indicators"
                    :center="pill.center"
                    :dot="pill.dot"
                    :scale="scale"
                    :clickable="Boolean(connection)"
                    :title="pipeTitle"
                    :watcher="connection?.mass_watched_at ? pilotDetail(connection.mass_watched_by_name) || 'someone' : null"
                    @open="(event) => emit('connectionClick', event)"
                    @menu="(event) => emit('connectionContextMenu', event)"
                    @copy="() => store && connection && copyForwardBookmark(store, connection)"
                />
                <!-- Patch 62: a camera on this hole (📹) and the purple Activation with its cloak countdown -->
                <EdgeCameraMarks
                    v-if="connection && !haloOnly && cameraWatch"
                    :connection-id="connection.id"
                    :center="pill.center"
                    :dot="pill.dot"
                    :pill-width="pillSize.width"
                    :pill-height="pillSize.height"
                    :scale="scale"
                />
            </g>
        </Teleport>
        <!-- Original style draws solid endpoints; the orthogonal style meets the node edge instead. -->
        <template v-if="!isOrthogonal">
            <circle :cx="scaledFrom.x" :cy="scaledFrom.y" r="4" fill="currentColor" />
            <circle :cx="scaledTo.x" :cy="scaledTo.y" r="4" fill="currentColor" />
        </template>
    </g>
</template>

<style scoped>
.rage-pipe {
    animation: rage-pipe 1.2s ease-in-out infinite;
}
@keyframes rage-pipe {
    0%,
    100% {
        stroke-opacity: 0.2;
    }
    50% {
        stroke-opacity: 0.6;
    }
}
@media (prefers-reduced-motion: reduce) {
    .rage-pipe {
        animation: none;
        stroke-opacity: 0.35;
    }
}

[data-lifetime='critical'] {
    color: var(--color-red-500);
}

.group:hover [data-lifetime='critical'] {
    color: var(--color-red-400);
}

[data-connection-status='critical'] {
    color: var(--color-red-500);
}

.group:hover [data-connection-status='critical'] {
    color: var(--color-red-400);
}

[data-lifetime='eol'] {
    color: var(--color-purple-500);
}

.group:hover [data-lifetime='eol'] {
    color: var(--color-purple-400);
}

[data-connection-status='reduced'] {
    color: var(--color-orange-500);
}

.group:hover [data-connection-status='reduced'] {
    color: var(--color-orange-400);
}

[data-highlighted='true'] {
    color: var(--color-amber-500);
}

.group:hover [data-highlighted='true'] {
    color: var(--color-amber-400);
}

.rally-route-animated {
    animation: rally-march 0.8s linear infinite;
}

.rally-route-animated-reverse {
    animation: rally-march-reverse 0.8s linear infinite;
}

@keyframes rally-march {
    to {
        stroke-dashoffset: -20;
    }
}

@keyframes rally-march-reverse {
    to {
        stroke-dashoffset: 20;
    }
}
</style>
