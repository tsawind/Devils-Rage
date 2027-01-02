import { describe, expect, it } from 'vitest';
import { localChangesText, mapOnPc } from './localCopy';

describe('localCopy', () => {
    it('says what came of it', () => {
        expect(localChangesText({ added: 3, changed: 1, removed: 0, left: 0 })).toBe("On the corp's map: 3 added, 1 changed.");
        expect(localChangesText({ added: 1, changed: 0, removed: 2, left: 4 })).toBe("On the corp's map: 1 added, 2 taken off. 4 left as they were there.");
        expect(localChangesText({ added: 0, changed: 0, removed: 0, left: 5 })).toBe("Everything was on the corp's map already.");
    });
    it('finds a map', () => {
        const map = { id: 7, name: 'Daisy', systems: 3, copied_at: null, there: null, changed_here: false };
        expect(mapOnPc([map], 7)).toBe(map);
        expect(mapOnPc(undefined, 7)).toBeUndefined();
    });
});
