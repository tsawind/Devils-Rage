import { countsText, dueWarnings, unwatchedDoors, type TBoardTimer } from '@/lib/watchBoard';
import { describe, expect, it } from 'vitest';

const end = Date.parse('2026-12-30T17:30:00Z');
const timer: TBoardTimer = { id: 7, kind: 'fortizar', name: 'J142631 - black hole', owner: null, state: 'hull_timer', timer_at: '2026-12-30T17:30:00Z', map_solarsystem_id: 1, system: 'A7' };
const minutes = (before: number, given = new Set<string>()) => dueWarnings([timer], end - before * 60_000, given).map((warning) => warning.minutes);

describe('timer warnings', () => {
    it.each([
        [90, []],
        [60, [60]],
        [58, [60]],
        [40, []],
        [15, [15]],
        [4.5, [5]],
        [0, [0]],
        [-2, [0]],
        [-10, []],
    ])('%s minutes before the end', (before, expected) => expect(minutes(before)).toEqual(expected));

    it('says each one once, and again when the timer changes', () => {
        const [first] = dueWarnings([timer], end - 60 * 60_000, new Set());
        expect(minutes(59.5, new Set([first.key]))).toEqual([]);
        const moved = { ...timer, timer_at: '2026-12-30T17:31:00Z' };
        expect(dueWarnings([moved], end - 58.5 * 60_000, new Set([first.key]))).toHaveLength(1);
    });
});

it('lists ships by number', () => {
    expect(countsText({ Loki: 1, Sabre: 3 })).toBe('3× Sabre, 1× Loki');
    expect(countsText({ a: 3, b: 2, c: 1 }, 2)).toBe('3× a, 2× b, 1 more');
});

it('finds the holes nobody watches', () => {
    const doors = [
        { pin: 'c:1', map_solarsystem_id: 1, name: 'Alpha → A7' },
        { pin: 'h:9', map_solarsystem_id: 1, name: 'A7 → TDJ' },
    ];
    expect(unwatchedDoors(doors, [{ map_connection_id: 1, signature_id: null }]).map((door) => door.pin)).toEqual(['h:9']);
});
