import { loadedParts, pageToKeep } from '@/lib/mapCopy';
import { awayText } from '@/lib/serverReconnect';
import { describe, expect, it, vi } from 'vitest';

vi.mock('@inertiajs/vue3', () => ({ router: { on: vi.fn() } }));
vi.mock('vue-sonner', () => ({ toast: { loading: vi.fn(), success: vi.fn() } }));

const page = (user: object | null) => ({
    component: 'maps/ShowMap',
    url: '/maps/daisy',
    version: 'v1',
    props: { auth: { user }, notification: { title: 'Saved' }, tracking_target: { id: 3 }, map: { slug: 'daisy', name: 'Daisy', map_solarsystems: [{ id: 1 }], map_connections: [] } },
});

describe('the map kept on this PC', () => {
    it('has the map as it looks now, without one-time things', () => {
        const kept = pageToKeep(page({ id: 1 }), { systems: [{ id: 1, alias: 'A', solarsystem: { name: 'J1' } }, { id: 2 }], connections: [{ id: 7 }] })!;
        const map = JSON.parse(JSON.stringify(kept.props.map)) as { name: string; map_solarsystems: object[]; map_connections: object[] };
        expect(map.name).toBe('Daisy');
        expect(map.map_solarsystems).toEqual([{ id: 1, alias: 'A' }, { id: 2 }]);
        expect(map.map_connections).toEqual([{ id: 7 }]);
        expect(kept.props.notification).toBeNull();
        expect(kept.props.tracking_target).toBeNull();
    });
    it('is never kept for someone who is not signed in', () => {
        expect(pageToKeep(page(null), { systems: [], connections: [] })).toBeNull();
    });
    it('knows which of its files it needs', () => {
        const names = ['https://m.x/build/assets/a.js', 'https://m.x/build/assets/a.js?x=1', 'https://m.x/build/assets/f.woff2', 'https://other/build/assets/b.js', 'https://m.x/up'].map((name) => ({ name }));
        expect(loadedParts(names, 'https://m.x')).toEqual(['https://m.x/build/assets/a.js']);
    });
    it('says so when it is an older map', () => {
        expect(awayText(true, '2026-12-31T06:09:20Z').description).toContain('kept on this PC');
        expect(awayText(true, null).description).not.toContain('This is the map');
        expect(awayText(false, null).title).toBe('Mapper restarting');
    });
});
