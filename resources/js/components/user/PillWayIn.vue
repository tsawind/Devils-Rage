<script setup lang="ts">
import { useWayIn, wayInTarget } from '@/composables/useWayIn';
import { pillWay } from '@/lib/wayIn';
import { computed } from 'vue';

/** 30 Dec: under a pilot's pill in k-space: gates to the chain, ⚡ gates to jump range. Click: every way in. */
const { characterId } = defineProps<{ characterId: number }>();

const { ways } = useWayIn();
const way = computed(() => pillWay(ways.value.get(characterId)));
</script>

<template>
    <button
        v-if="way"
        type="button"
        class="rounded px-1 font-mono text-[10px] leading-none hover:bg-muted"
        :class="way.inRange ? 'font-semibold text-emerald-400' : 'text-muted-foreground hover:text-foreground'"
        :title="way.title"
        @click.stop="wayInTarget = { exitId: way.exit.id, characterId }"
        @pointerdown.stop
    >
        {{ way.text }}
    </button>
</template>
