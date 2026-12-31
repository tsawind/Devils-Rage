import { localHeadline, localNames, looksLikeLocal, rolesText, sortPilots, type TLocalPilot } from '@/lib/localList';
import { describe, expect, it } from 'vitest';

const pilot = (name: string, over: Partial<TLocalPilot> = {}): TLocalPilot => ({ id: 1, name, corporation_id: 1, corporation: null, alliance_id: null, ships: [], roles: [], last_at: null, here: null, ...over });
const group = (name: string, count: number) => ({ type: 'corporation' as const, id: count, name, count, farm: null, structures: [], roles: {} });

describe('localNames', () => {
    it('takes one name a line', () => {
        expect(localNames("Ada Vex\r\nO'Neil Mc-Fly 2\r\n\r\n")).toEqual(['Ada Vex', "O'Neil Mc-Fly 2"]);
    });
    it('leaves fits, scans, links and chat alone', () => {
        for (const text of ['[Vargur, HD]\nGyrostabilizer II', 'ABC-123\tCosmic Signature\t\t\t0.0%\t1 AU', '[ 2026.12.31 05:00:00 ] Ada Vex > hi', 'https://zkillboard.com/', ''])
            expect(localNames(text)).toBeNull();
    });
    it('wants two names before a paste counts as Local', () => {
        expect(looksLikeLocal('Ada Vex')).toBe(false);
        expect(looksLikeLocal('Ada Vex\nBron Tarrow')).toBe(true);
    });
});

describe('what it says', () => {
    it('puts the biggest groups in the headline', () => {
        const pilots = Array.from({ length: 7 }, (_, index) => pilot(`P${index}`));
        expect(localHeadline({ pilots, ours: 1, groups: [group('Night Shift', 4), group('Orlo Freight', 1), group('C', 1), group('D', 1)] })).toBe('7 strangers: 4 Night Shift, 1 Orlo Freight, 1 C, 1 more');
        expect(localHeadline({ pilots: [], ours: 2, groups: [] })).toBe('Only us in Local');
    });
    it('sorts capitals and tackle first', () => {
        const sorted = sortPilots([pilot('Zed', { last_at: '2026-12-30' }), pilot('Ada', { roles: ['tackle'] }), pilot('Bo', { roles: ['capital'] }), pilot('Cy')]);
        expect(sorted.map((one) => one.name)).toEqual(['Bo', 'Ada', 'Zed', 'Cy']);
        expect(rolesText({ cloaky: 1, tackle: 2 })).toBe('2 tackle, 1 cloaky');
    });
});
