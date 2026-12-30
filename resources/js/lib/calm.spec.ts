import { useNowUTC } from '@/composables/useNowUTC';
import { followFocus } from '@/lib/calm';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { effectScope } from 'vue';

describe('a mapper nobody is working in', () => {
    afterEach(() => void vi.useRealTimers());

    it('is calm while its window has no focus', () => {
        const classes = new Set<string>();
        const classList = { toggle: (name: string, on: boolean) => (on ? classes.add(name) : classes.delete(name)) };
        let focused = false;
        const target = Object.assign(new EventTarget(), { document: { hasFocus: () => focused, documentElement: { classList } } });
        followFocus(target as unknown as Window);
        expect(classes.has('calm')).toBe(true);
        focused = true;
        target.dispatchEvent(new Event('focus'));
        expect(classes.has('calm')).toBe(false);
        // A click into something inside the page: still ours.
        target.dispatchEvent(new Event('blur'));
        expect(classes.has('calm')).toBe(false);
        focused = false;
        target.dispatchEvent(new Event('blur'));
        expect(classes.has('calm')).toBe(true);
    });

    it('has a clock that ticks once a second, not with every drawn frame', () => {
        vi.useFakeTimers();
        const scope = effectScope();
        const now = scope.run(() => useNowUTC())!;
        const before = now.value.getTime();
        vi.advanceTimersByTime(900);
        expect(now.value.getTime()).toBe(before);
        vi.advanceTimersByTime(200);
        expect(now.value.getTime()).toBe(before + 1000);
        scope.stop();
    });
});
