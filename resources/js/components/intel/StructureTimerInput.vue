<script setup lang="ts">
import { eveTimerText, parseStructureTimer, timerLeft } from '@/lib/structureTimer';
import { computed, reactive, ref, watch } from 'vue';

/**
 * 28 Dec: a structure's timer: pick the days, hours and minutes EVE shows, or type them
 * ("1d 23h 30m"), or type when it ends in EVE time ("30 Dec 17:30"). The model is when it ends.
 */
const timerAt = defineModel<string>({ required: true });
const emit = defineEmits<{ unread: [unread: boolean] }>();

const text = ref(timerAt.value ? eveTimerText(timerAt.value) : '');
const left = reactive({ days: 0, hours: 0, minutes: 0 });
const unread = computed(() => text.value.trim() !== '' && !timerAt.value);
watch(unread, (value) => emit('unread', value));
/** Cleared or set from outside (another structure). */
watch(timerAt, (value) => {
    if (!value && parseStructureTimer(text.value)) text.value = '';
});

function onText(): void {
    Object.assign(left, { days: 0, hours: 0, minutes: 0 });
    timerAt.value = parseStructureTimer(text.value)?.toISOString() ?? '';
}
function onPick(): void {
    text.value = left.days || left.hours || left.minutes ? `${left.days}d ${left.hours}h ${left.minutes}m` : '';
    timerAt.value = parseStructureTimer(text.value)?.toISOString() ?? '';
}
const PARTS = [
    { key: 'days', label: 'd', upTo: 7 },
    { key: 'hours', label: 'h', upTo: 23 },
    { key: 'minutes', label: 'm', upTo: 59 },
] as const;
const yourTime = (iso: string) => new Date(iso).toLocaleString(undefined, { weekday: 'short', hour: 'numeric', minute: '2-digit' });
</script>

<template>
    <div class="flex flex-col gap-1 text-muted-foreground">
        <span>Time left, as EVE shows it</span>
        <div class="flex flex-wrap items-center gap-1">
            <label v-for="part in PARTS" :key="part.key" class="flex items-center gap-0.5">
                <select v-model.number="left[part.key]" :aria-label="part.key" class="rounded border border-border bg-background px-1 py-1 text-foreground" @change="onPick">
                    <option v-for="n in part.upTo + 1" :key="n" :value="n - 1">{{ n - 1 }}</option>
                </select>
                {{ part.label }}
            </label>
            <input
                v-model="text"
                aria-label="Time left, or when it ends (EVE time)"
                placeholder="or type: 1d 23h, 30 Dec 17:30"
                class="min-w-44 flex-1 rounded border border-border bg-background px-2 py-1 text-foreground"
                @input="onText"
            />
        </div>
        <span v-if="timerAt" class="text-[11px] text-amber-300">Ends {{ eveTimerText(timerAt) }} EVE · {{ yourTime(timerAt) }} your time · {{ timerLeft(timerAt) }}</span>
        <span v-else-if="unread" class="text-[11px] text-red-300">Can't read that. Try "1d 23h" or "30 Dec 17:30".</span>
    </div>
</template>
