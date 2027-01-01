import { cynosIn, exitName, killsText, landsOn, pillWay, watchState, wayText, whoCanLight, type TLighter, type TPilotWay, type TWayInPlan } from '@/lib/wayIn';
import { describe, expect, it } from 'vitest';

const system = (id: number, name: string, security = 0.6) => ({ id, name, security });
const isid = { ...system(30004243, 'Isid', 0.3), map_solarsystem_id: 1, alias: 'A000-421-3' };
type TPlan = Extract<TWayInPlan, { ok: true }>;

const pilot = (over: Partial<TPilotWay> = {}): TPilotWay => ({
    character_id: 1,
    name: 'Tsawind',
    online: true,
    system: system(1, 'Kobam'),
    ship: 'Panther',
    hull: 'Black Ops',
    gates: { safest: { exit: isid, gates: 30, low: 9 }, fastest: { exit: isid, gates: 19, low: 14 } },
    jump: { to: system(2, 'Kulu'), gates: 21, low: 0, exit: isid, ly: 6.82 },
    ...over,
});
const safest = { to: system(2, 'Kulu'), gates: 21, low: 0, waypoints: [2], kills: [], ly: 6.82, fuel: 2864 };
const plan = (jump: Partial<NonNullable<TPlan['jump']>> | null = {}, over: Partial<TPlan> = {}): TPlan => ({
    ok: true,
    pilot: { id: 1, name: 'Tsawind', online: true, ship: 'Panther', system: system(1, 'Kobam') },
    exit: isid,
    here: false,
    linked: true,
    fits: 'yes',
    gates: { safest: { to: isid, gates: 30, low: 9, waypoints: [], kills: [] }, fastest: null },
    jump: jump && { hull: 'Black Ops', cyno: 'any cyno', jdc: 4, assumed: false, range_ly: 7.2, fatigue_ends: null, landing: { ...isid, gates: 0 }, lighters: [], now: null, safest, fastest: null, meet: null, hops: null, ...jump },
    ...over,
});

describe('30 Dec: bring a pilot here', () => {
    it('names an exit by its map name and its system', () => {
        expect(exitName(isid)).toBe('A000-421-3 Isid');
        expect(exitName({ alias: null, name: 'Isid' })).toBe('Isid');
    });

    it('lists the deadliest systems first, five at most', () => {
        const kills = [1, 3, 2, 1, 1, 1, 8].map((count, index) => ({ ...system(index, `S${index}`), kills: count }));
        expect(killsText(kills)).toBe('S6 8, S1 3, S2 2, S0 1, S3 1 and 2 more systems');
        expect(killsText(kills.slice(0, 2))).toBe('S1 3, S0 1');
    });

    it('shows gates to the chain and to jump range under a pill', () => {
        const way = pillWay(pilot());
        expect(way?.text).toBe('19j to chain · ⚡ 21j');
        expect(way?.title).toContain('Jump drive: 21 gates to Kulu (all highsec), then 6.82 ly to A000-421-3 Isid.');
        expect(way?.title).toContain('Safest: 30 gates to A000-421-3 Isid (9 lowsec).');
        expect(pillWay(pilot({ jump: null }))?.text).toBe('19j to chain');
        expect(pillWay(pilot({ gates: null }))?.text).toBe('⚡ 21j');
    });

    it('turns to "in range", and says nothing on the chain or without a way', () => {
        expect(pillWay(pilot({ jump: { to: system(2, 'Kulu'), gates: 0, low: 0, exit: isid, ly: 6.82 } }))).toMatchObject({ text: '19j to chain · ⚡ in range', inRange: true });
        expect(pillWay(pilot({ gates: { safest: { exit: isid, gates: 0, low: 0 }, fastest: { exit: isid, gates: 0, low: 0 } } }))).toBeNull();
        expect(pillWay(pilot({ gates: null, jump: null }))).toBeNull();
        expect(pillWay(undefined)).toBeNull();
    });

    it('counts down while waiting, and says when to light', () => {
        expect(watchState(plan())).toEqual({ text: 'Tsawind: 21 gates to Kulu, then 6.82 ly', ready: false });
        expect(watchState(plan({ now: { ly: 6.82, fuel: 2864 }, safest: null }))).toEqual({ text: 'Tsawind is in jump range of Isid: 6.82 ly', ready: true });
        expect(watchState(plan(null))).toEqual({ text: 'Tsawind: 30 gates to A000-421-3 Isid', ready: false });
        expect(watchState(plan({}, { here: true })).ready).toBe(true);
        expect(watchState(plan({ safest: null }, { gates: null }))).toEqual({ text: 'Tsawind: no way to A000-421-3 Isid from here', ready: false });
    });

    it('writes a way for fleet chat', () => {
        expect(wayText(plan(), 'jump', safest)).toBe('Tsawind to A000-421-3 Isid: 21 gates to Kulu (all highsec), jump 6.82 ly to Isid');
        const meet = { to: system(3, 'Anyed'), gates: 3, low: 0, waypoints: [], kills: [], cyno: system(4, 'Yehaba', 0.2), cyno_gates: 5, first_ly: 7.03, second_ly: 3.15, fuel: 4275 };
        expect(wayText(plan({ meet }), 'meet', meet)).toBe('Tsawind to A000-421-3 Isid: 3 gates to Anyed (all highsec), jump to Yehaba (7.03 ly), then to Isid (3.15 ly)');
        const hops = { stops: [{ ...system(5, 'Van', 0.3), ly: 7.12 }, { ...isid, ly: 5.3 }], fuel: null };
        expect(wayText(plan({ hops }), 'hops', null)).toBe('Tsawind to A000-421-3 Isid, cynos in: Van (7.12 ly) → Isid (5.30 ly)');
    });
});

describe('31 Dec: who can light the cyno', () => {
    const covert = { name: 'Covert Cynosural Field Generator I' };
    const normal = { name: 'Cynosural Field Generator I' };
    const industrial = { name: 'Industrial Cynosural Field Generator' };

    it('knows the cynos in a fit and which ships land on them', () => {
        expect(cynosIn([{ name: 'Damage Control II' }, covert, normal, normal, industrial])).toEqual(['covert', 'normal', 'industrial']);
        expect(landsOn('Black Ops', ['covert'])).toBe(true);
        expect(landsOn('Dreadnought', ['covert'])).toBe(false);
        expect(landsOn('Dreadnought', ['covert', 'normal'])).toBe(true);
        expect(landsOn('Carrier', ['industrial'])).toBe(false);
        expect(landsOn('Jump Freighter', ['industrial'])).toBe(true);
        expect(landsOn('Black Ops', [])).toBe(false);
    });

    it('puts a fitted cyno first, an unknown fit next, and a pilot you keep safe last', () => {
        const lighter = (character_id: number, name: string, gates: number, keep_safe = false): TLighter => ({ character_id, name, ship: 'Pacifier', ship_type_id: 1, system: system(3, 'Isid', 0.3), gates, low: 0, keep_safe });
        const fits: Record<number, { name: string }[] | null> = { 1: [covert], 2: [], 3: null, 4: [covert], 5: [normal] };
        const list = whoCanLight('Dreadnought', [lighter(1, 'Covert', 0), lighter(2, 'None', 0), lighter(3, 'Unknown', 0), lighter(4, 'Mario', 0, true), lighter(5, 'Normal', 4)], (one) => fits[one.character_id]);
        expect(list.map((one) => `${one.name} ${one.can}`)).toEqual(['Normal yes', 'Unknown unknown', 'Covert wrong', 'None none', 'Mario wrong']);
    });
});
