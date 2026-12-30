<script setup lang="ts">
import { useWayIn, wayInTarget } from '@/composables/useWayIn';
import { watchState } from '@/lib/wayIn';
import { X } from 'lucide-vue-next';
import { computed } from 'vue';

/** 30 Dec: the pilot you're waiting for, counting down until it is in range of the exit. */
const { waiting, stopWaiting } = useWayIn();
const text = computed(() => (waiting.value ? watchState(waiting.value.plan).text : null));
</script>

<template>
    <div v-if="waiting" class="flex items-center gap-1 rounded-lg border border-sky-500/50 bg-card/90 px-2 py-1 text-xs shadow-sm backdrop-blur">
        <button type="button" class="hover:text-sky-300" title="You get a message once this pilot can jump in. Click for every way in." @click="wayInTarget = { exitId: waiting.exitId, characterId: waiting.characterId }">
            {{ text }}
        </button>
        <button type="button" class="rounded p-0.5 text-muted-foreground hover:bg-muted hover:text-foreground" title="Stop waiting" @click="stopWaiting()"><X class="size-3" /></button>
    </div>
</template>
