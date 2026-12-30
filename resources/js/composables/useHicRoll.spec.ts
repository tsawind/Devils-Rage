import type { TFleetShip } from '@/composables/useFleet';
import { addLook, rollNow, rollPilots, withKnownFits } from '@/composables/useHicRoll';
import type { TConnectionJump } from '@/pages/maps';
import { describe, expect, it } from 'vitest';

const M = 1_000_000;
const ends = { home: 1, far: 2 };
const at = Date.parse('2026-12-30T05:00:00Z');
const ship = (id: number, system: number, tiny = 1.07 * M) =>
    ({ character_id: id, name: `P${id}`, solarsystem_id: system, hot: 132.4 * M, cold: 32.4 * M, tiny }) as TFleetShip;
const jumped = (id: number, out: boolean, secondsAgo: number) =>
    ({
        character_id: id,
        from_solarsystem_id: out ? 1 : 2,
        to_solarsystem_id: out ? 2 : 1,
        mass: 132.4 * M,
        created_at: new Date(at - secondsAgo * 1000).toISOString(),
    }) as TConnectionJump;

describe('the HIC roll helper reads the hole', () => {
    it('knows each side from the jump log first, then from the fleet', () => {
        const { pilots, away, lastDirection } = rollPilots(
            [ship(1, 1), ship(2, 2), ship(3, 1, 32.4 * M), ship(4, 9), ship(5, 1)],
            [jumped(1, true, 20), jumped(2, true, 400), jumped(5, true, 600), jumped(5, false, 200)],
            ends,
            at,
        );
        expect(pilots.map((pilot) => [pilot.name, pilot.side])).toEqual([
            ['P1', 'out'],
            ['P2', 'out'],
            ['P3', 'home'],
            ['P5', 'home'],
        ]);
        expect(pilots[2].thread).toBeNull();
        expect(pilots[3]).toMatchObject({ lastOut: 600, lastHome: 200 });
        expect(away).toEqual(['P4']);
        expect(lastDirection).toBe('out');
    });

    it('leaves out ships whose fit nobody knows, and wants the ones outside home', () => {
        const { pilots } = rollPilots([ship(1, 1), ship(2, 2), ship(3, 1), ship(4, 2)], [], ends, at);
        const crew = withKnownFits(pilots, (id) => id < 3);
        expect(crew.pilots.map((pilot) => pilot.name)).toEqual(['P1', 'P2']);
        expect(crew.stayHome.map((pilot) => pilot.name)).toEqual(['P3']);
        expect(crew.bringHome.map((pilot) => pilot.name)).toEqual(['P4']);
    });

    it('narrows what is left with every look', () => {
        const hole = { total: 3300 * M, maxJump: 2000 * M, status: 'fresh' as const, statusLogged: 0 };
        const start = rollNow(hole, 0, []);
        expect([Math.round(start.low / M), Math.round(start.high / M), start.status, start.consistent]).toEqual([2970, 3630, 'fresh', true]);
        // Still full size after 12 hot, shrunk by the 13th: 3.18–3.44b.
        let looks = addLook([], 'fresh', 12 * 132.4 * M);
        looks = addLook(looks, 'reduced', 13 * 132.4 * M);
        const now = rollNow(hole, 13 * 132.4 * M, looks);
        expect(now.status).toBe('reduced');
        expect(Math.round((now.low + now.logged) / M)).toBe(3178);
        expect(Math.round((now.high + now.logged) / M)).toBe(3442);
    });

    it("counts a mark someone else made, and says when it doesn't fit", () => {
        const hole = { total: 3300 * M, maxJump: null, status: 'critical' as const, statusLogged: 2900 * M };
        expect(rollNow(hole, 2900 * M, [])).toMatchObject({ status: 'critical', consistent: true });
        // Crit after 1b went through: something was never logged.
        expect(rollNow({ ...hole, statusLogged: 1000 * M }, 1000 * M, []).consistent).toBe(false);
    });
});
