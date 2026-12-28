import { eveTimerText, parseStructureTimer, timerLeft } from '@/lib/structureTimer';
import { describe, expect, it } from 'vitest';

const now = new Date('2026-12-28T17:59:00Z');
const read = (text: string) => parseStructureTimer(text, now)?.toISOString() ?? null;

describe('a structure timer as it is typed', () => {
    it.each([
        ['Reinforced: 1d 23h 30m 1s    [LOW POWER]', '2026-12-30T17:29:01.000Z'],
        ['1day 23hours', '2026-12-30T16:59:00.000Z'],
        ['1 day, 23 hours and 30 minutes', '2026-12-30T17:29:00.000Z'],
        ['1d23h', '2026-12-30T16:59:00.000Z'],
        ['47h', '2026-12-30T16:59:00.000Z'],
        ['45 min', '2026-12-28T18:44:00.000Z'],
    ])('reads the time left: %s', (text, at) => expect(read(text)).toBe(at));

    it.each([
        ['18:30', '2026-12-28T18:30:00.000Z'],
        ['17:30', '2026-12-29T17:30:00.000Z'],
        ['30 Dec 17:30', '2026-12-30T17:30:00.000Z'],
        ['Dec 30 17:30 EVE', '2026-12-30T17:30:00.000Z'],
        ['2 Jan 04:00', '2027-01-02T04:00:00.000Z'],
        ['2026.12.30 17:30', '2026-12-30T17:30:00.000Z'],
    ])('reads when it ends, in EVE time: %s', (text, at) => expect(read(text)).toBe(at));

    it.each(['', 'soon', '1d ish', '25:00', '31 Feb 10:00', '90d', '0h'])('refuses what is no timer: "%s"', (text) => expect(read(text)).toBeNull());

    it('shows a saved timer so that it reads back the same', () => {
        expect(eveTimerText('2026-12-30T17:29:00Z')).toBe('30 Dec 17:29');
        expect(read(eveTimerText('2026-12-30T17:29:00Z'))).toBe('2026-12-30T17:29:00.000Z');
    });

    it('says what is left', () => {
        expect(timerLeft('2026-12-30T17:29:00Z', now)).toBe('in 1d 23h');
        expect(timerLeft('2026-12-28T22:04:00Z', now)).toBe('in 4h 05m');
        expect(timerLeft('2026-12-28T18:10:00Z', now)).toBe('in 11m');
        expect(timerLeft('2026-12-28T17:00:00Z', now)).toBe('ended');
    });
});
