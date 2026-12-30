import { UTCDate } from '@date-fns/utc';
import { useNow } from '@vueuse/core';
import { computed } from 'vue';

export function useNowUTC() {
    // Every second: without an interval it ticks with every drawn frame, 60 times a second.
    const now = useNow({ interval: 1000 });
    return computed(() => new UTCDate(now.value));
}
