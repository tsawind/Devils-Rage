import { averagePrint, countRows, frameChange, JumpWatch, printLikeness, RowWatch, soundPrint, SpikeWatch, toGrey } from '@/lib/cameras/detector';
import { describe, expect, it } from 'vitest';

/** A grey picture with text-like rows (alternating bright / dark pixels) at the given heights. */
function overview(width: number, height: number, rows: number[]): Uint8Array {
    const grey = new Uint8Array(width * height).fill(20);
    for (const y of rows) for (let x = 0; x < width; x += 2) grey[y * width + x] = 220;
    return grey;
}

describe('hole watch: picture', () => {
    it('measures change between frames and turns colour into grey', () => {
        expect(frameChange([0, 10, 20], [10, 10, 0])).toBe(10);
        expect([...toGrey([255, 255, 255, 255, 0, 0, 0, 255])]).toEqual([255, 0]);
    });

    it('a flash far above the usual flicker counts once, then stays quiet a while', () => {
        const watch = new SpikeWatch();
        let t = 0;
        for (let frame = 0; frame < 80; frame++) expect(watch.push(1 + (frame % 3) * 0.5, (t += 125))).toBe(0);
        expect(watch.push(40, (t += 125))).toBeGreaterThan(50);
        expect(watch.push(40, (t += 125))).toBe(0);
        for (let frame = 0; frame < 40; frame++) watch.push(1, (t += 125));
        expect(watch.push(35, (t += 125))).toBeGreaterThan(0);
    });

    it('nothing counts while it is still learning, or for small changes on a dead-still picture', () => {
        const watch = new SpikeWatch();
        expect(watch.push(50, 0)).toBe(0);
        const still = new SpikeWatch();
        let t = 0;
        for (let frame = 0; frame < 60; frame++) still.push(0, (t += 125));
        expect(still.push(4, (t += 125))).toBe(0);
        expect(still.push(9, (t += 125))).toBeGreaterThan(0);
    });
});

/** A hole: a bright middle fading outwards, uneven like the real ones; `light` as it breathes. */
function hole(light: number): Uint8Array {
    return Uint8Array.from({ length: 64 * 36 }, (_, index) => {
        const far = Math.hypot((index % 64) - 32, (Math.floor(index / 64) - 18) * 1.7);
        return Math.min(255, (Math.max(200 - far * 5, 12) + ((index * 7919) % 11)) * light);
    });
}
/** EVE's window over it, `there` of the way faded in. */
const covered = (there: number) => hole(1).map((value) => value * (1 - there) + 14 * there);
const many = (picture: Uint8Array, count: number) => Array.from({ length: count }, () => picture);
/** Hits over a run of pictures, 8 a second, after a while of just the hole. */
function jumps(pictures: Uint8Array[]): number[] {
    const watch = new JumpWatch(new SpikeWatch({ spreads: 14 }), 64);
    const breathing = Array.from({ length: 80 }, (_, index) => hole(1 + Math.sin(index / 5) * 0.04));
    return [...breathing, ...pictures].flatMap((picture, index) => (watch.push(picture, index * 125) ? [index - 80] : []));
}

describe('hole watch: a jump or a window (29 Dec)', () => {
    it('a hole that flares up is a jump', () => {
        expect(jumps([1.9, 1.75, 1.6, 1.5, 1.4, 1.3, 1.2, 1.1, 1.05, 1].map(hole))).toEqual([0]);
    });

    it('a window over the hole is not, coming or going', () => {
        expect(jumps([...many(covered(1), 60), ...many(hole(1), 30)])).toEqual([]);
        expect(jumps([...[0.3, 0.6, 0.9].map(covered), ...many(covered(1), 60), ...[0.7, 0.4, 0.1].map(covered), ...many(hole(1), 30)])).toEqual([]);
        expect(jumps([...many(covered(1), 4), ...many(hole(1), 30)])).toEqual([]);
    });

    it('a jump after the window closed still counts', () => {
        expect(jumps([...many(covered(1), 40), ...many(hole(1), 30), ...[1.9, 1.6, 1.3, 1].map(hole)])).toEqual([70]);
    });
});

describe('hole watch: overview rows', () => {
    it('counts rows of text', () => {
        expect(countRows(overview(40, 30, [3, 4, 10, 11, 20, 21]), 40, 30)).toBe(3);
        // A one-pixel gap inside a row (two lines of the same text) is still one row; a single stray line is noise.
        expect(countRows(overview(40, 30, [3, 5, 6, 15]), 40, 30)).toBe(1);
        expect(countRows(overview(40, 30, []), 40, 30)).toBe(0);
    });

    it('reports a steady change only', () => {
        const watch = new RowWatch(3);
        for (let frame = 0; frame < 3; frame++) expect(watch.push(2)).toBe(0);
        expect(watch.push(3)).toBe(0);
        expect(watch.push(2)).toBe(0);
        expect([watch.push(4), watch.push(4), watch.push(4)]).toEqual([0, 0, 2]);
        expect([watch.push(1), watch.push(1), watch.push(1)]).toEqual([0, 0, -3]);
    });
});

describe('hole watch: sound', () => {
    it('matches a sound to the learned one', () => {
        const spectrum = (peak: number) => Float32Array.from({ length: 1024 }, (_, bin) => (Math.abs(bin - peak) < 6 ? -20 : -95));
        const learned = averagePrint([soundPrint(spectrum(8), 48000), soundPrint(spectrum(9), 48000)]);
        expect(printLikeness(learned, soundPrint(spectrum(8), 48000))).toBeGreaterThan(0.82);
        expect(printLikeness(learned, soundPrint(spectrum(300), 48000))).toBeLessThan(0.5);
        expect(printLikeness([], [])).toBe(0);
    });
});
