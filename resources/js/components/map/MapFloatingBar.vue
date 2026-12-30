<script setup lang="ts">
import AltPill from '@/components/user/AltPill.vue';
import MainPill from '@/components/user/MainPill.vue';
import WaitingChip from '@/components/user/WaitingChip.vue';
import useUser from '@/composables/useUser';
import { useWayInUpdates } from '@/composables/useWayIn';
import { soloTab } from '@/lib/windowDriver';

/**
 * Patch 23 / 25: your alt and main float as pills, top-right of the map.
 * Patch 42b: always there (the slim bar replaced the site header); not in an ALT WINDOW (that window is one character).
 */
const user = useUser();

// 30 Dec: how far your pilots in k-space are from the chain.
useWayInUpdates();
</script>

<template>
    <div v-if="user && !soloTab" class="absolute top-2 right-2 z-40 flex items-start gap-2">
        <WaitingChip />
        <AltPill />
        <MainPill />
    </div>
</template>
