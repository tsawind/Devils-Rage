import { minutesWithoutStatic, newStaticAlias, noteStaticLeft, staticIsBack } from '@/lib/newStatic';
import { beforeEach, describe, expect, it } from 'vitest';

const now = Date.parse('2026-12-30T18:29:00Z');
const daisy = { id: 1, alias: 'Daisy', solarsystem: { statics: [{ name: 'V753', leads_to: 'c6' }] } };
const jump = (extra: object = {}) => newStaticAlias({ system: daisy, targetClass: '6', aliases: ['Daisy', 'A~1505', 'A0~1505'], ignoredAlias: 'Daisy', now, ...extra });

describe('the new static right after a roll', () => {
    beforeEach(() => staticIsBack(1));

    it('is Alpha when the old one just went and it leads to the same class', () => {
        expect(jump()).toBeNull();
        noteStaticLeft(1, now - 5 * 60_000);
        expect(minutesWithoutStatic(1, now)).toBe(5);
        expect(jump()).toBe('A');
    });

    it('is not when it leads elsewhere, the name is taken, the static is back or it was long ago', () => {
        noteStaticLeft(1, now);
        expect(jump({ targetClass: '5' })).toBeNull();
        expect(jump({ aliases: ['Daisy', 'A'] })).toBeNull();
        expect(jump({ system: { ...daisy, combat_color: 'red' } })).toBeNull();
        noteStaticLeft(1, now - 61 * 60_000);
        expect(jump()).toBeNull();
        noteStaticLeft(1, now);
        staticIsBack(1);
        expect(jump()).toBeNull();
    });

    it('works further down the chain too', () => {
        noteStaticLeft(1, now);
        expect(jump({ system: { id: 1, alias: 'A', solarsystem: { statics: [{ name: 'V911', leads_to: 'c5' }] } }, targetClass: '5' })).toBe('A0');
    });
});
