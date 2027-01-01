import { describe, expect, it } from 'vitest';
import { serverPin } from './serverPin';

const camera = (map_connection_id: number | null, signature_id: number | null) => ({ id: 1, map_connection_id, signature_id });

describe('serverPin', () => {
    it('says nothing when the camera is still where its box is', () => {
        expect(serverPin('c:12', camera(12, 34))).toBeNull();
        expect(serverPin('h:34', camera(null, 34))).toBeNull();
    });

    it('follows a hole that got its pipe, and one whose pipe was deleted', () => {
        expect(serverPin('h:34', camera(13, 34))).toBe('c:13');
        expect(serverPin('c:12', camera(null, 34))).toBe('h:34');
    });

    it('is gone when the hole left the map with its signature', () => {
        expect(serverPin('c:12', camera(null, null))).toBe('gone');
        expect(serverPin('h:34', camera(null, null))).toBe('gone');
    });

    it('leaves boxes alone that were never on a hole', () => {
        expect(serverPin('', camera(null, null))).toBeNull();
        expect(serverPin('s:5', camera(null, null))).toBeNull();
    });
});
