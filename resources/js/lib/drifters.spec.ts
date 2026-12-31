import { driftersText } from '@/lib/drifters';
import { describe, expect, it } from 'vitest';

const at = '2026-12-31T15:42:05Z';
const later = (minutes: number) => Date.parse(at) + minutes * 60_000;

describe('drifters on a system', () => {
    it('says how many and how long ago', () => {
        expect(driftersText({ count: 3, at, missed_at: null }, later(12)).label).toBe('☠ 3 drifters · 12m');
        expect(driftersText({ count: 1, at, missed_at: null }, later(0)).label).toBe('☠ 1 drifter · now');
        expect(driftersText({ count: 2, at, missed_at: null }, later(130)).label).toBe('☠ 2 drifters · 2h');
    });
    it('only doubts them after a scan without them', () => {
        const text = driftersText({ count: 3, at, missed_at: '2026-12-31T15:50:00Z' }, later(20));
        expect(text).toMatchObject({ missed: true, label: '☠ 3 drifters · 20m ?' });
        expect(text.title).toContain('15:50');
    });
});
