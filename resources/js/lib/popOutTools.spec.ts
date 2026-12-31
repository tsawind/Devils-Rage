import { DEFAULT_TOOLS, hitboxOf, readTools, writeTools } from '@/lib/popOutTools';
import { beforeEach, describe, expect, it, vi } from 'vitest';

describe('the pop-out as a character left it', () => {
    beforeEach(() => {
        const kept = new Map<string, string>();
        vi.stubGlobal('window', { localStorage: { getItem: (key: string) => kept.get(key) ?? null, setItem: (key: string, value: string) => kept.set(key, value) } });
    });

    it('is kept per character', () => {
        writeTools(1, { folded: true, locked: true, through: false, stuck: true });
        expect(readTools(1)).toEqual({ folded: true, locked: true, through: false, stuck: true });
        expect(readTools(2)).toEqual(DEFAULT_TOOLS);
    });
    it('opens as usual when what was kept is unreadable', () => {
        window.localStorage.setItem('popout-tools:1', 'nope');
        expect(readTools(1)).toEqual(DEFAULT_TOOLS);
        window.localStorage.setItem('popout-tools:1', 'null');
        expect(readTools(1)).toEqual(DEFAULT_TOOLS);
    });
    it('measures the clickable box from the top right', () => {
        expect(hitboxOf({ left: 300, top: 4, right: 392.5, bottom: 26 }, 400)).toEqual({ right: 7, top: 4, w: 93, h: 22 });
        expect(hitboxOf({ left: 0, top: 0, right: 0, bottom: 0 }, 400)).toBeNull();
        expect(hitboxOf(null, 400)).toBeNull();
    });
});
