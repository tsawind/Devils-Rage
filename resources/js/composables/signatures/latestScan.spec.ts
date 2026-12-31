import { scanSinceJump } from '@/composables/signatures/latestScan';
import { describe, expect, it } from 'vitest';

const scan = { mapSolarsystemId: 7, signatures: [], at: 100_000, handled: false };

describe('a scan that came in before the panel followed the jump', () => {
    it('is still used for the way back', () => {
        expect(scanSinceJump(scan, 7, { at: 98_000 })).toBe(true);
        expect(scanSinceJump(scan, 7, { at: 102_000 })).toBe(true);
    });
    it('is not used twice, for another system, or from an earlier visit', () => {
        expect(scanSinceJump({ ...scan, handled: true }, 7, { at: 98_000 })).toBe(false);
        expect(scanSinceJump(scan, 8, { at: 98_000 })).toBe(false);
        expect(scanSinceJump(scan, 7, { at: 140_000 })).toBe(false);
        expect(scanSinceJump(scan, 7, null)).toBe(false);
        expect(scanSinceJump(null, 7, { at: 98_000 })).toBe(false);
    });
});
