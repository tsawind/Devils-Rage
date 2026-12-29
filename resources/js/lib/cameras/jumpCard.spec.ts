import { agoText, directionFrom, jumpCard, openJumpCard, suspectsFor } from '@/lib/cameras/jumpCard';
import type { TVisitor } from '@/lib/watchBoard';
import { describe, expect, it } from 'vitest';

const at = '2026-12-29T23:20:18+00:00';
const prospect = { id: 1, ship: 'P-2', type: 'Prospect', state: 'crossed', map_solarsystem_id: 1, crossings: [{ at, door: 'D' }] } as unknown as TVisitor;

describe('the card of a jump', () => {
    it('names who was last seen at one end of the hole', () => {
        expect(suspectsFor(at, [1, 2], [prospect])).toEqual([prospect]);
        expect(suspectsFor('2026-12-29T23:20:25+00:00', [1, 2], [prospect])).toHaveLength(1);
        expect(suspectsFor('2026-12-29T23:25:00+00:00', [1, 2], [prospect])).toEqual([]);
        expect(suspectsFor(at, [3, 4], [prospect])).toEqual([]);
        expect(suspectsFor(at, [1, 2], [{ ...prospect, map_solarsystem_id: null }])).toEqual([]);
    });

    it('knows which way they went', () => {
        const pipe = { from_map_solarsystem_id: 1, to_map_solarsystem_id: 2 };
        expect([1, 2, 3, null].map((system) => directionFrom(system, pipe))).toEqual(['outbound', 'inbound', 'unknown', 'unknown']);
    });

    it('opens one at a time, and closes on a second click', () => {
        openJumpCard(5, 10, 10);
        openJumpCard(6, 20, 20);
        expect(jumpCard.value?.eventId).toBe(6);
        openJumpCard(6, 20, 20);
        expect(jumpCard.value).toBeNull();
    });

    it('says how long ago', () => {
        expect([4, 42, 250, 7300].map((seconds) => agoText(0, seconds * 1000))).toEqual(['just now', '42 s ago', '4 min ago', '2 h ago']);
    });
});
