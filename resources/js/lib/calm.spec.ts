import { followFocus } from '@/lib/calm';
import { describe, expect, it } from 'vitest';

describe('a mapper nobody is working in', () => {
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
});
