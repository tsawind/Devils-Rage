import { wokeUpText, wokeUpThere } from '@/lib/wokeUp';
import { describe, expect, it } from 'vitest';

const woke = { from_solarsystem_id: 31000001, to_solarsystem_id: 30004759, died: true, at: '2026-12-31T05:00:00Z' };

describe('wokeUpThere', () => {
    it('is only about the system the pilot woke up in', () => {
        expect(wokeUpThere({ woke_up: woke }, 30004759)).toBe(true);
        expect(wokeUpThere({ woke_up: woke }, 31000001)).toBe(false);
        expect(wokeUpThere({ woke_up: null }, 30004759)).toBe(false);
        expect(wokeUpThere(null, 30004759)).toBe(false);
    });
});

describe('wokeUpText', () => {
    it('tells a death from a clone jump', () => {
        expect(wokeUpText('Ada Vex', woke, 'P-ZMZV').title).toBe('Ada Vex died');
        expect(wokeUpText('Ada Vex', { died: false }, 'P-ZMZV').title).toBe('Ada Vex clone jumped');
        expect(wokeUpText('Ada Vex', woke, 'P-ZMZV').description).toContain('docked in P-ZMZV');
    });
});
