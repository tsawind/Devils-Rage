<script setup lang="ts">
import WatchBoardController from '@/actions/App/Http/Controllers/WatchBoardController';
import LocalSummary from '@/components/intel/LocalSummary.vue';
import ScanSummary from '@/components/intel/ScanSummary.vue';
import { Dialog, DialogDescription, DialogScrollContent, DialogTitle } from '@/components/ui/dialog';
import { localBusy, localError, localHistory, localScan, localTarget, pasteLocal, readLocal } from '@/composables/useLocalScan';
import { useStaticSolarsystems } from '@/composables/useStaticSolarsystems';
import { inDesktopApp } from '@/lib/desktopApp';
import { jsonFetch } from '@/lib/jsonFetch';
import { localHeadline, localNames, type TLocalScan } from '@/lib/localList';
import { eveClock, type TBoardScan, type TWatchBoard } from '@/lib/watchBoard';
import { useEventListener } from '@vueuse/core';
import { computed, ref, watch } from 'vue';

/** 31 Dec: the Local window: paste a member list, see who they are; the latest D-scan beside it. */
const open = computed({
    get: () => localTarget.value !== null,
    set: (value: boolean) => {
        if (!value) localTarget.value = null;
    },
});
const { resolveSolarsystem } = useStaticSolarsystems();
const nameOf = (scan: TLocalScan) => (scan.solarsystem_id ? (resolveSolarsystem(scan.solarsystem_id)?.name ?? 'a system') : 'no system');
const others = computed(() => localHistory.value.filter((scan) => scan !== localScan.value && scan.at !== localScan.value?.at).slice(0, 8));

const dscan = ref<TBoardScan | null>(null);
watch(
    () => [localTarget.value?.slug, localScan.value?.at] as const,
    async ([slug]) => {
        dscan.value = null;
        if (!slug) return;
        const board = await jsonFetch<TWatchBoard>(WatchBoardController.show(slug).url);
        const name = localScan.value ? nameOf(localScan.value) : null;
        dscan.value = board?.scans.find((scan) => scan.system === name || scan.system === localTarget.value?.label) ?? null;
    },
    { immediate: true },
);

const text = ref('');
function send(value: string): void {
    if (!localTarget.value) return;
    if (!localNames(value)) {
        localError.value = "That isn't a Local list. Click a name in Local, press Ctrl+A, then Ctrl+C.";
        return;
    }
    text.value = '';
    // In the app only what it hands back goes out (hidden characters taken off).
    if (inDesktopApp()) pasteLocal(value, localTarget.value);
    else void readLocal(value, localTarget.value);
}
useEventListener(
    () => (open.value ? document : null),
    'paste',
    (event: ClipboardEvent) => {
        const value = event.clipboardData?.getData('text/plain') ?? '';
        if (!value) return;
        event.preventDefault();
        event.stopPropagation();
        send(value);
    },
    { capture: true },
);
</script>

<template>
    <Dialog v-if="localTarget" v-model:open="open">
        <DialogScrollContent local class="w-[min(820px,96vw)] max-w-[min(820px,96vw)] gap-3 p-4 sm:max-w-[min(820px,96vw)]">
            <div class="flex flex-wrap items-baseline gap-2 pr-8">
                <DialogTitle class="text-base">Local · {{ localTarget.label }}</DialogTitle>
                <DialogDescription class="text-xs">In EVE: click a name in Local, Ctrl+A, Ctrl+C. Then Ctrl+V here.</DialogDescription>
            </div>
            <p v-if="localError" class="rounded bg-red-950/60 px-2 py-1 text-xs text-red-200" role="alert">{{ localError }}</p>
            <p v-if="localBusy" class="text-xs text-muted-foreground" role="status">Looking them up…</p>

            <template v-if="localScan">
                <div class="flex flex-wrap items-baseline gap-x-3 gap-y-1 text-xs">
                    <b class="text-sm">{{ localHeadline(localScan) }}</b>
                    <span v-if="localScan.ours" class="text-sky-300">{{ localScan.ours }} of us</span>
                    <span class="text-muted-foreground">{{ eveClock(localScan.at) }} EVE<template v-if="localScan.by"> · {{ localScan.by }}</template></span>
                </div>
                <div v-if="dscan" class="rounded-md border border-sky-900 bg-sky-950/30 px-2 py-1.5 text-xs">
                    <span class="text-muted-foreground">D-scan there, {{ eveClock(dscan.at) }} EVE</span>
                    <ScanSummary :scan="dscan" />
                </div>
                <LocalSummary :key="localScan.at" :scan="localScan" />
            </template>
            <div v-else-if="!localBusy" class="rounded-md border border-dashed border-border p-6 text-center text-xs text-muted-foreground">
                No list yet. In wormholes Local only shows who has spoken, so this is for known space.
            </div>

            <details class="text-xs">
                <summary class="cursor-pointer text-muted-foreground">Type or paste the names yourself</summary>
                <form class="mt-2 flex flex-col gap-2" @submit.prevent="send(text)">
                    <textarea v-model="text" rows="4" aria-label="Names, one per line" placeholder="One name per line" class="rounded border border-border bg-background px-2 py-1 font-mono" />
                    <button type="submit" :disabled="localBusy || !text.trim()" class="self-end rounded bg-red-700 px-3 py-1 font-semibold text-white disabled:opacity-50">Look them up</button>
                </form>
            </details>
            <div v-if="others.length" class="flex flex-col gap-1 text-xs">
                <span class="text-[11px] font-semibold tracking-wider text-muted-foreground uppercase">Earlier today</span>
                <button v-for="scan in others" :key="`${scan.entry_id}${scan.at}`" type="button" class="flex gap-2 truncate rounded px-1.5 py-1 text-left hover:bg-muted" @click="localScan = scan">
                    <span class="font-mono text-muted-foreground">{{ eveClock(scan.at) }}</span><b>{{ nameOf(scan) }}</b><span class="truncate text-muted-foreground">{{ localHeadline(scan) }}</span>
                </button>
            </div>
        </DialogScrollContent>
    </Dialog>
</template>
