import { watchEntry } from '@/lib/cameras/appCapture';
import { expect, it } from 'vitest';

it('writes a client’s triggers and hide areas the way the app reads them', () => {
    const box = { key: 'ab1', detect: 'flash', strictness: 10, x: 0.123456, y: 0.45, w: 0.06, h: 0.1, name: 'Hole' };
    expect(watchEntry([box], [{ x: 0, y: 0.8, w: 0.3, h: 0.2 }])).toEqual({ t: [['ab1', 'flash', 0.1235, 0.45, 0.06, 0.1, 10]], m: [[0, 0.8, 0.3, 0.2]] });
});
