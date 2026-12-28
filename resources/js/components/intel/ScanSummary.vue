<script setup lang="ts">
import { countsText, type TScan } from '@/lib/watchBoard';
import { computed } from 'vue';

/** 28 Dec: a D-scan in two lines: how many ships of which classes, probes, and what changed. */
const { scan } = defineProps<{ scan: Partial<TScan> }>();

const classes = computed(() => (scan.classes ?? []).slice(0, 6).map((group) => `${group.count} ${group.name}`));
const came = computed(() => countsText(scan.change?.came ?? {}, 6));
const went = computed(() => countsText(scan.change?.went ?? {}, 6));
</script>

<template>
    <div class="flex flex-col gap-0.5">
        <span :title="countsText(scan.ship_types ?? {}, 40)">
            <b>{{ scan.ships ? `${scan.ships} ship${scan.ships === 1 ? '' : 's'}` : 'No ships' }}</b>
            <template v-if="classes.length"> · {{ classes.join(', ') }}</template>
            <b v-if="scan.combat_probes" class="text-red-300"> · {{ scan.combat_probes }} combat probes</b>
            <template v-if="scan.core_probes"> · {{ scan.core_probes }} core probes</template>
        </span>
        <span v-if="came || went">
            <span v-if="came" class="text-red-300">+ {{ came }}</span>
            <template v-if="came && went"> · </template>
            <span v-if="went" class="text-sky-300">− {{ went }}</span>
        </span>
        <span v-else-if="scan.change" class="text-muted-foreground">Same ships as the scan before</span>
    </div>
</template>
