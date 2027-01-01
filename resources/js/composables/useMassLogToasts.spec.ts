import { stillWatching } from '@/composables/useMassLogToasts';
import { describe, expect, it, vi } from 'vitest';

vi.mock('@/composables/useCameras', () => ({ useCameras: vi.fn() }));
vi.mock('@/lib/signatureToast', () => ({ signatureToast: {} }));
vi.mock('@/map/actions/updateMapConnection', () => ({ updateMapConnection: vi.fn() }));
vi.mock('@/map/actions/deleteMapConnection', () => ({ deleteMapConnection: vi.fn() }));

const camera = (id: number, character: string | null, more = {}) => ({ id, name: `cam ${id}`, character, detect: true, blind_since: null, map_connection_id: 5, signature_id: null, ...more });
const hole = { cameraId: 1, connectionId: 5, signatureId: null };

describe('who still watches a hole', () => {
    it('leaves out the other cameras of the one who left', () => {
        const cameras = [camera(1, 'Luigi'), camera(2, 'Luigi'), camera(3, 'Marsella'), camera(4, 'Marsella'), camera(5, null)];
        expect(stillWatching(cameras, hole, 'Luigi')).toEqual(['Marsella', 'cam 5']);
    });
    it('counts only those that see it', () => {
        const cameras = [camera(1, 'Luigi'), camera(2, 'Mario', { blind_since: 'now' }), camera(3, 'Peach', { map_connection_id: 6 }), camera(4, 'Toad', { detect: false })];
        expect(stillWatching(cameras, hole, 'Luigi')).toEqual([]);
    });
});
