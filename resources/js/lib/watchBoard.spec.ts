import { countsText, dueWarnings, hasScannedShip, pilotFrom, spokenWarnings, strangerText, unwatchedDoors, visitorVerdict, type TBoardTimer, type TStranger, type TVisitor } from '@/lib/watchBoard';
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

describe('a timer warning said out loud', () => {
    const say = (before: number, fields: Partial<TBoardTimer> = {}) => spokenWarnings(dueWarnings([{ ...timer, ...fields }], end - before * 60_000, new Set()));

    it('says how long, which timer and whose', () => {
        expect(say(60, { state: 'armor_timer', name: 'J145523 - The Factory' })).toBe('60 minutes till armor timer. The Factory.');
        expect(say(15)).toBe('15 minutes till hull timer. black hole.');
        expect(say(5, { state: 'anchoring', name: null })).toBe('5 minutes till timer. fortizar.');
        expect(say(0, { name: 'Gary' })).toBe('The hull timer is up now. Gary.');
    });
    it('says the minutes really left when the page opened late', () => expect(say(58, { name: 'Gary' })).toBe('58 minutes till hull timer. Gary.'));
    it('says two at once one after the other', () => {
        const both = dueWarnings([{ ...timer, name: 'Gary' }, { ...timer, id: 8, name: 'The Factory' }], end - 60 * 60_000, new Set());
        expect(spokenWarnings(both)).toBe('60 minutes till hull timer. Gary. 60 minutes till hull timer. The Factory.');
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

describe('where a visitor is', () => {
    const at = (time: string) => `2026-12-29T${time}:00+00:00`;
    const prospect: TVisitor = { id: 1, ship: 'P-2', type: 'Prospect', type_id: 33697, pilot: null, pilot_id: null, state: 'here', map_solarsystem_id: 1, system: 'Daisy', seen_at: at('22:42'), missing_at: null, crossings: [], watched: [], open: [], sightings: [] };
    const say = (fields: Partial<TVisitor>) => visitorVerdict({ ...prospect, ...fields }, (name) => (name === 'D' ? 'Delta' : name));

    it('on the latest scan', () => {
        expect(say({ watched: ['D'], open: [{ name: 'B', watched_since: null }] })).toEqual({ tone: 'here', headline: 'In Daisy: on scan at 22:42', detail: 'Could leave unseen through B.' });
    });

    it('a jump on a watched hole', () => {
        const crossings = [{ at: at('22:50'), door: 'D' }];
        expect(say({ state: 'crossed', crossings })).toMatchObject({ tone: 'out', headline: 'Probably out through Delta at 22:50' });
        expect(say({ state: 'back', crossings: [...crossings, { at: at('23:05'), door: 'D' }] }).headline).toBe('Probably back in Daisy since 23:05');
    });

    it('off the scan: still in only when every hole was watched', () => {
        expect(say({ state: 'missing', missing_at: at('22:55'), watched: ['D'] })).toMatchObject({ tone: 'here', headline: 'Still in Daisy' });
        const unsure = say({ state: 'missing', missing_at: at('22:55'), watched: ['D'], open: [{ name: 'B', watched_since: at('22:52') }] });
        expect(unsure.tone).toBe('unsure');
        expect(unsure.detail).toBe('Not on the 22:55 scan. Not out through Delta (watched). Out through B (watched since 22:52), or cloaked, logged off or out of range.');
        expect(say({ state: 'missing', missing_at: at('22:55') }).tone).toBe('unsure');
    });
});

it('reads a pilot from a name or a zKillboard link', () => {
    expect(pilotFrom('https://zkillboard.com/character/2122955410/')).toEqual({ name: null, id: 2122955410 });
    expect(pilotFrom(' Charine Saissore ')).toEqual({ name: 'Charine Saissore', id: null });
});

it('knows a ship on combat probes from a signature', () => {
    expect(hasScannedShip('CMX-188\tShip\tExpedition Frigate\tProspect\t100.0%\t1.00 AU')).toBe(true);
    expect(hasScannedShip('CMX-188\tShip\t\t\t8.6%\t1.00 AU\nLSD-025\tCosmic Signature\tRelic Site\tRuins\t65.7%\t1 AU')).toBe(false);
});

describe('strangers at home', () => {
    const stranger: TStranger = { id: 1, ship: 'P-2', type: 'Helios', type_id: 1, pilot: null, pilot_id: null, seen_at: '2026-12-31T22:41:00Z', first_at: '2026-12-31T20:00:00Z', days: 1, left_scan: null };
    it('says when they were last there, and whether a scan missed them', () => {
        expect(strangerText(stranger)).toBe('Last on scan 31 Dec 22:41. No D-scan in the 12 hours after.');
        expect(strangerText({ ...stranger, days: 3, first_at: '2026-12-12T09:00:00Z', left_scan: '2027-01-01T01:05:00Z' })).toBe('Last on scan 31 Dec 22:41. Off it by 1 Jan 01:05. On 3 days since 12 Dec.');
    });
});
