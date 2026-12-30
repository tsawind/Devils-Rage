import { hicRoll, homeOrder, type TRollNow, type TRollPilot } from '@/lib/hicRoll';
import { holeWindow, type TObservation } from '@/lib/holeWindow';
import { describe, expect, it } from 'vitest';

const M = 1_000_000;
const B = 1000 * M;
type TShip = Pick<TRollPilot, 'hot' | 'cold' | 'thread'>;
const devoter: TShip = { hot: 132.4 * M, cold: 32.4 * M, thread: 1.07 * M };
const maller: TShip = { hot: 126.3 * M, cold: 26.3 * M, thread: null };
const panther: TShip = { hot: 323.2 * M, cold: 223.2 * M, thread: null };
const crew = (ships: readonly TShip[]): TRollPilot[] =>
    ships.map((ship, index) => ({ id: index, name: `P${index}`, side: 'home', lastOut: null, lastHome: null, ...ship }));
const fresh: TRollNow = { low: 2.97 * B, high: 3.63 * B, logged: 0, status: 'fresh', maxJump: 2 * B, lastDirection: null };

/** A whole roll on a hole of this size, doing just what the helper says. */
function roll(ships: readonly TShip[], size: number): { stranded: number; before: number; steps: string[] } {
    const pilots = crew(ships);
    const looks: TObservation[] = [];
    const steps: string[] = [];
    let [logged, clock, lastLook] = [0, 1000, 0];
    let lastDirection: TRollNow['lastDirection'] = null;
    const at = new Map<number, { out?: number; home?: number }>();
    const status = (): TObservation['status'] => (size - logged <= size * 0.1 ? 'critical' : size - logged <= size * 0.5 ? 'reduced' : 'fresh');
    for (let turn = 0; turn < 60; turn++) {
        const window = holeWindow({ nominal: 3.3 * B, observations: looks, loggedNow: logged });
        expect(window.consistent).toBe(true);
        const seen = pilots.map((pilot) => {
            const last = at.get(pilot.id);
            return {
                ...pilot,
                lastOut: last?.out === undefined ? null : clock - last.out,
                lastHome: last?.home === undefined ? null : clock - last.home,
            };
        });
        const advice = hicRoll(seen, { low: window.left[0], high: window.left[1], logged, status: status(), maxJump: 2 * B, lastDirection });
        steps.push(advice.title);
        if (advice.step === 'none') return { stranded: 0, before: size - logged, steps };
        if (advice.step === 'wait') clock += 60;
        for (const step of advice.pilots) {
            const pilot = pilots.find((row) => row.id === step.id)!;
            const direction = pilot.side === 'home' ? 'out' : 'home';
            const last = at.get(pilot.id) ?? {};
            expect(clock - (last[direction] ?? -Infinity)).toBeGreaterThanOrEqual(300);
            const before = size - logged;
            logged += step.mass;
            clock += 15;
            at.set(pilot.id, { ...last, [direction]: clock });
            pilot.side = direction === 'out' ? 'out' : 'home';
            lastDirection = direction;
            if (logged >= size) return { stranded: pilots.filter((row) => row.side === 'out').length, before, steps };
        }
        // What changed the hole is at most what went through since the last look.
        looks.push({ status: status(), logged, flip: status() !== (looks.at(-1)?.status ?? 'fresh') ? logged - lastLook : null });
        lastLook = logged;
    }
    throw new Error(`not closed: ${steps.join(' | ')}`);
}

describe('the HIC roll helper', () => {
    it('sends everyone out hot first', () => {
        const advice = hicRoll(crew(Array(14).fill(devoter)), fresh);
        expect(advice).toMatchObject({ step: 'out', title: 'Everyone out HOT (14)', mode: 'hot' });
        expect(advice.pilots).toHaveLength(14);
    });

    it('says how many can come home in any groups, then two at a time', () => {
        const out = crew(Array(14).fill(devoter)).map((pilot) => ({ ...pilot, side: 'out' as const, lastOut: 400 }));
        const logged = 14 * devoter.hot;
        const first = hicRoll(out, { ...fresh, status: 'reduced', logged, low: 2.97 * B - logged, high: 3.63 * B - logged, lastDirection: 'out' });
        expect(first.title).toBe('6 home HOT, in any groups');
        const then = hicRoll(
            out.map((pilot, index) => (index < 6 ? { ...pilot, side: 'home' as const, lastHome: 60 } : pilot)),
            {
                ...fresh,
                status: 'reduced',
                logged: logged + 6 * devoter.hot,
                low: 2.97 * B - 20 * devoter.hot,
                high: 3.63 * B - 20 * devoter.hot,
                lastDirection: 'home',
            },
        );
        expect(then.title).toBe('2 home HOT, then look at the hole');
    });

    it('brings ships without entanglers home first and the heaviest last', () => {
        const out = crew([panther, devoter, maller]).map((pilot) => ({ ...pilot, side: 'out' as const }));
        expect(homeOrder(out).map((pilot) => pilot.name)).toEqual(['P2', 'P1', 'P0']);
    });

    it('at crit: threads everyone home but one, that one hot, then a closer', () => {
        const out = crew(Array(4).fill(devoter)).map((pilot) => ({ ...pilot, side: 'out' as const, lastOut: 500 }));
        const crit: TRollNow = { ...fresh, status: 'critical', logged: 2.78 * B, low: 190 * M, high: 309 * M, lastDirection: 'home' };
        const thread = hicRoll(out, crit);
        expect(thread).toMatchObject({ step: 'thread', mode: 'thread' });
        expect(thread.pilots).toHaveLength(3);
        const last = hicRoll([{ ...out[0] }], crit);
        expect(last).toMatchObject({ step: 'last', closes: 0 });
        const home = out.map((pilot) => ({ ...pilot, side: 'home' as const, lastHome: 400 }));
        // 57–177m left: hot out could close it behind them, cold can't.
        const closer = hicRoll(home, { ...crit, low: 57 * M, high: 177 * M });
        expect(closer).toMatchObject({ step: 'closer', mode: 'cold' });
        expect(closer.closes).toBeCloseTo((164.8 - 57) / 120, 2);
        // Hardly anything left: entanglers out.
        expect(hicRoll(home, { ...crit, low: 0, high: 56 * M })).toMatchObject({ step: 'closer', mode: 'thread', closes: 1 });
    });

    it('waits for a closer whose timer has run out', () => {
        const home = crew([devoter]).map((pilot) => ({ ...pilot, lastOut: 200, lastHome: 60 }));
        expect(hicRoll(home, { ...fresh, status: 'critical', logged: 3 * B, low: 50 * M, high: 200 * M })).toMatchObject({
            step: 'wait',
            title: 'Wait 4:00 for P0',
        });
    });

    it.each([
        ['14 Devoters', Array(14).fill(devoter)],
        ['15 Devoters', Array(15).fill(devoter)],
        ['Tsa, 29 Dec: 8 Devoters, 4 Mallers, a Panther', [...Array(8).fill(devoter), ...Array(4).fill(maller), panther]],
        ['two people: 7 HICs each and a Panther', [...Array(14).fill(devoter), panther]],
        ['7 Devoters alone', Array(7).fill(devoter)],
    ])('closes every 3.3b hole with nobody left outside: %s', (_name, ships) => {
        let [tried, unlucky] = [0, 0];
        for (let size = 2.97 * B; size <= 3.63 * B; size += 0.37 * M) {
            tried++;
            const result = roll(ships as TShip[], size);
            // The one way it can still go wrong: under 1.1m left, and a closer threads out.
            expect(result.stranded > 0 && result.before > 1.1 * M, `${(size / B).toFixed(4)}b: ${result.steps.join(' | ')}`).toBe(false);
            if (result.stranded) unlucky++;
        }
        expect(unlucky / tried).toBeLessThan(0.02);
    });
});
