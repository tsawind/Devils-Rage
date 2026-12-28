import { boxesOf, readBoxes } from '@/lib/cameras/clientBoxes';
import { describe, expect, it } from 'vitest';

const box = { key: 'a1', role: 'watch', name: 'Hole', detect: 'flash', strictness: 7, auto: true, quiet: false, x: 0.4, y: 0.4, w: 0.1, h: 0.1 };

describe('client boxes', () => {
    it('lists one client’s boxes only', () => {
        const kept = [
            { key: 'a1', role: 'watch' as const, name: 'Hole', detect: 'flash' as const, strictness: 7, client: 'Luigi', x: 0.4, y: 0.4, w: 0.1, h: 0.1 },
            { key: 'b1', name: 'Other', detect: 'off' as const, client: 'Mario', x: 0, y: 0, w: 1, h: 1 },
        ];
        expect(boxesOf(kept, 'Luigi')).toEqual([box]);
        expect(boxesOf(kept, 'Mario')[0]).toMatchObject({ role: 'camera', auto: true, quiet: false });
    });

    it('comes back the same', () => {
        expect(readBoxes(JSON.parse(JSON.stringify([box])))).toEqual([box]);
    });

    it('keeps a box inside the picture', () => {
        expect(readBoxes([{ ...box, x: 0.98, y: -1, w: 0.2 }])[0]).toMatchObject({ x: 0.8, y: 0, w: 0.2 });
    });

    it('leaves out what isn’t a box', () => {
        expect(readBoxes(null)).toEqual([]);
        expect(readBoxes([null, { ...box, key: '' }, { ...box, role: 'spy' }, { ...box, w: 'wide' }, { ...box, detect: 'x' }, box, box])).toEqual([box]);
    });

    it('gives a trigger something to watch for', () => {
        expect(readBoxes([{ ...box, detect: 'off' }])[0].detect).toBe('flash');
    });
});
