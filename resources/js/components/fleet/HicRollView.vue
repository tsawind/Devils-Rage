<script setup lang="ts">
import type { TRollAdvice, TRollMode, TRollNow, TRollPilot } from '@/lib/hicRoll';
import { massText } from '@/lib/massPlan';
import { computed } from 'vue';

/** 30 Dec: the HIC roll helper's card: what to do now, who jumps, what's left, and what you see. */
const { advice, pilots, now, notes, auto } = defineProps<{
    advice: TRollAdvice;
    pilots: TRollPilot[];
    now: TRollNow;
    notes: string[];
    auto: boolean;
}>();
const emit = defineEmits<{ look: [status: TRollNow['status']]; again: []; stop: []; auto: [value: boolean] }>();

const MODE: Record<TRollMode, { text: string; tone: string }> = {
    hot: { text: 'HOT', tone: 'bg-red-600/80 text-white' },
    cold: { text: 'COLD', tone: 'bg-sky-700/80 text-white' },
    thread: { text: '🧵 ENTANGLERS', tone: 'bg-purple-700/80 text-white' },
};
const TONE: Record<TRollAdvice['step'], string> = {
    out: 'border-amber-500/70',
    home: 'border-amber-500/70',
    thread: 'border-red-500',
    last: 'border-red-500',
    closer: 'border-sky-500',
    wait: 'border-neutral-500',
    none: 'border-neutral-600',
};
const outside = computed(() => pilots.filter((pilot) => pilot.side === 'out'));
const atHome = computed(() => pilots.filter((pilot) => pilot.side === 'home'));
const next = computed(() => new Set(advice.pilots.map((pilot) => pilot.id)));
const percent = (value: number): string =>
    value <= 0
        ? "can't close it yet"
        : value >= 1
          ? 'closes it for sure'
          : `closes it ${Math.min(99, Math.max(1, Math.round(value * 100)))}% of the time`;
const LOOKS: { status: TRollNow['status']; label: string; tone: string }[] = [
    { status: 'fresh', label: 'Still full size', tone: 'border-emerald-600 text-emerald-300' },
    { status: 'reduced', label: 'It shrank', tone: 'border-amber-500 text-amber-300' },
    { status: 'critical', label: 'CRIT', tone: 'border-red-500 text-red-300' },
];
const RANK = { fresh: 0, reduced: 1, critical: 2 } as const;
const looks = computed(() => LOOKS.filter((look) => RANK[look.status] >= RANK[now.status]));
</script>

<template>
    <div class="grid gap-2 rounded-md border-2 bg-black/30 p-2.5 text-xs" :class="TONE[advice.step]" data-testid="hic-roll">
        <div class="flex flex-wrap items-center gap-2">
            <strong class="text-base leading-tight">{{ advice.title }}</strong>
            <span v-if="advice.mode" class="rounded px-1.5 py-0.5 text-[11px] font-bold" :class="MODE[advice.mode].tone">{{
                MODE[advice.mode].text
            }}</span>
            <span v-if="advice.closes !== null" class="text-[11px] text-sky-300">{{ percent(advice.closes) }}</span>
        </div>
        <p class="text-muted-foreground">{{ advice.detail }}</p>

        <div class="grid grid-cols-2 gap-2">
            <div
                v-for="side in [
                    { title: 'Outside', list: outside },
                    { title: 'Home', list: atHome },
                ]"
                :key="side.title"
                class="min-w-0"
            >
                <div class="mb-0.5 text-[11px] text-muted-foreground">{{ side.title }} · {{ side.list.length }}</div>
                <div class="flex flex-wrap gap-1">
                    <span
                        v-for="pilot in side.list"
                        :key="pilot.id"
                        class="max-w-full truncate rounded border px-1.5 py-0.5"
                        :class="next.has(pilot.id) ? 'border-amber-400 bg-amber-500/15 text-foreground' : 'border-border text-muted-foreground'"
                        :title="`${massText(pilot.hot)} hot · ${massText(pilot.cold)} cold${pilot.thread === null ? ' · no entanglers' : ` · ${massText(pilot.thread)} threading`}`"
                        >{{ pilot.name }}</span
                    >
                </div>
            </div>
        </div>

        <div class="flex flex-wrap items-center gap-1.5">
            <span :class="advice.look ? 'font-semibold text-foreground' : 'text-muted-foreground'">The hole now:</span>
            <button
                v-for="look in looks"
                :key="look.status"
                type="button"
                class="rounded border px-2 py-0.5 font-semibold"
                :class="look.tone"
                @click="emit('look', look.status)"
            >
                {{ look.label }}
            </button>
        </div>
        <p class="font-mono text-[11px] text-muted-foreground">
            {{ massText(now.logged) }} through · {{ massText(now.low) }}–{{ massText(now.high) }} left
        </p>
        <p v-for="note in notes" :key="note" class="text-[11px] text-amber-300">{{ note }}</p>
        <div class="flex flex-wrap items-center gap-3 text-[11px] text-muted-foreground">
            <label
                class="flex items-center gap-1"
                title="Sets the JUMPING switch (hot, cold, entanglers) for each step, so every jump is logged with the right mass"
            >
                <input type="checkbox" :checked="auto" @change="emit('auto', ($event.target as HTMLInputElement).checked)" /> Set the JUMPING switch
                for me
            </label>
            <button
                type="button"
                class="underline"
                title="Forget what you saw of this hole and work it out again from the log"
                @click="emit('again')"
            >
                Forget my looks
            </button>
            <button type="button" class="ml-auto rounded border border-border px-2 py-0.5" @click="emit('stop')">Stop</button>
        </div>
    </div>
</template>
