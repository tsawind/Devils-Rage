import { certainAsk, certaintyInputFor, followStatic, requestStaticCheck, useStaticCertainty } from '@/composables/signatures/useStaticCertainty';
import type { MapStore } from '@/map/store/mapStore';
import type { TMapConnection, TMapSolarsystem } from '@/pages/maps';
import { minutesWithoutStatic, staticIsBack } from '@/lib/newStatic';
import { followsOldStatic } from '@/lib/staticCertainty';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { effectScope, nextTick, shallowReactive } from 'vue';

const updateSignature = vi.hoisted(() => vi.fn());
vi.mock('@/map/actions/updateSignature', () => ({ updateSignature }));
vi.mock('@/composables/combat/useCombat', () => ({ useCombat: () => ({ is_combat: { value: false }, popup_seconds: { value: 0 } }) }));
vi.mock('@/composables/useClipboardSetting', () => ({ useClipboardSetting: () => ({ clipboardAllowed: () => false }) }));
vi.mock('@/lib/signatureToast', () => ({ signatureToast: { success: vi.fn(), info: vi.fn() } }));
vi.mock('@/map/holeBookmark', () => ({ asStaticHole: vi.fn(), mappedBelow: () => [], pendingHoleBookmark: () => '', renameChanges: () => [] }));


const system = (id: number, cls: string, extra: Partial<TMapSolarsystem> = {}) =>
    ({ id, solarsystem: { class: cls, statics: [{ name: 'K346', leads_to: 'ns' }] }, pending_holes: [], signatures_count: 5, ...extra }) as unknown as TMapSolarsystem;

describe('patch 37: the certain-static check', () => {
    it('a hole with a real type on the far side (Z1 K329) is a K162 here: it is not a static candidate', () => {
        const z11 = system(11, '4');
        const z1 = system(1, 'n');
        const z113 = system(113, '6');
        const toZ1 = { id: 1, from_map_solarsystem_id: 1, to_map_solarsystem_id: 11, type: 'wormhole', signatures: [{ id: 50, map_solarsystem_id: 1, wormhole: { name: 'K329' } }] };
        const toZ113 = { id: 2, from_map_solarsystem_id: 11, to_map_solarsystem_id: 113, type: 'wormhole', signatures: [] };
        const store = {
            systems: new Map([
                [11, z11],
                [1, z1],
                [113, z113],
            ]),
            connections: new Map([
                [1, toZ1 as unknown as TMapConnection],
                [2, toZ113 as unknown as TMapConnection],
            ]),
            // The layout hangs Z11 off Z113 here, so Z1's hole isn't "the way back".
            bandLayout: { value: { parentOf: new Map([[11, 113]]) } },
        } as unknown as MapStore;

        expect(certaintyInputFor(store, z11).unpastedLeadsTo).toEqual([]);
    });
});

/** 30 Dec: Alpha (static V911), seen from Daisy by its K162; Tsa's BHA was named A5 and not marked. */
describe('the static check runs by itself', () => {
    const now = Date.parse('2026-12-30T15:05:00Z');
    const ago = (minutes: number) => new Date(now - minutes * 60_000).toISOString();
    const hole = (id: number, minutes: number, extra: object = {}) => ({ id, signature_id: `H${id}-1`, alias: null, is_static: false, is_wandering: false, wormhole: null, target_class: null, created_at: ago(minutes), ...extra });
    const alpha = (holes: object[]) =>
        ({ id: 2, alias: 'A', solarsystem: { class: '6', name: 'J1', statics: [{ name: 'V911', leads_to: 'c5' }] }, pending_holes: holes, signatures_count: 5, uncategorized_signatures_count: 0, scanned_at: ago(0) }) as unknown as TMapSolarsystem;
    const daisy = { id: 1, alias: 'Daisy', solarsystem: { class: '5', name: 'J2', statics: [] }, pending_holes: [] } as unknown as TMapSolarsystem;
    const toDaisy = { id: 1, from_map_solarsystem_id: 1, to_map_solarsystem_id: 2, type: 'wormhole', signatures: [{ id: 10, map_solarsystem_id: 2, signature_id: 'APH-270', wormhole: { name: 'K162' } }, { id: 11, map_solarsystem_id: 1, wormhole: { name: 'V753' } }] };

    let scope: ReturnType<typeof effectScope>;
    let systems: Map<number, TMapSolarsystem>;
    beforeEach(() => {
        vi.useFakeTimers({ now });
        updateSignature.mockReset();
        certainAsk.value = null;
        systems = shallowReactive(new Map([[1, daisy]]));
        scope = effectScope();
    });
    afterEach(() => {
        scope.stop();
        vi.useRealTimers();
    });
    const start = (holes: object[]) => {
        systems.set(2, alpha(holes));
        const store = { systems, connections: shallowReactive(new Map([[1, toDaisy]])), bandLayout: { value: { parentOf: new Map([[2, 1]]) } }, meta: { value: { bookmark_ignored_alias: 'Daisy', bookmark_alias_scheme: 'numeric' } } } as unknown as MapStore;
        scope.run(() => useStaticCertainty(store));
    };
    const settle = async () => {
        await nextTick();
        await vi.advanceTimersByTimeAsync(5000);
    };

    it('a hole scanned just now that can only be the static is named A0 at once', async () => {
        start([]);
        requestStaticCheck(2, systems.get(2));
        systems.set(2, alpha([hole(50, 0)]));
        await settle();
        expect(updateSignature).toHaveBeenCalledTimes(1);
        expect(updateSignature.mock.calls[0]).toMatchObject([{ id: 50 }, { is_static: true, alias: 'A0' }]);
        expect(certainAsk.value).toBeNull();
    });

    it('the old static leaves the list after the new one was pasted', async () => {
        const old = hole(40, 45, { is_static: true, alias: 'A0', wormhole: 'V911' });
        start([old]);
        requestStaticCheck(2, systems.get(2));
        systems.set(2, alpha([old, hole(50, 0)]));
        await settle();
        expect(updateSignature).not.toHaveBeenCalled();

        systems.set(2, alpha([hole(50, 0)]));
        await settle();
        expect(updateSignature.mock.calls[0]).toMatchObject([{ id: 50 }, { is_static: true, alias: 'A0' }]);
    });

    it('a hole that was already there is not the new static, and one unmarked by hand is left alone', async () => {
        const old = hole(40, 5, { is_static: true, alias: 'A0', wormhole: 'V911' });
        start([old, hole(41, 5)]);
        followStatic(2);
        await settle();
        systems.set(2, alpha([hole(41, 5)]));
        await settle();
        expect(updateSignature).not.toHaveBeenCalled();

        scope.stop();
        scope = effectScope();
        start([hole(60, 0, { is_static: true })]);
        followStatic(2);
        await settle();
        systems.set(2, alpha([hole(60, 0)]));
        await settle();
        expect(updateSignature).not.toHaveBeenCalled();
    });

    it('asks before renaming a hole whose number you may have bookmarked', async () => {
        start([]);
        requestStaticCheck(2, systems.get(2));
        systems.set(2, alpha([hole(50, 6, { alias: 'A5' })]));
        await settle();
        expect(updateSignature).not.toHaveBeenCalled();
        expect(certainAsk.value).toMatchObject({ from: 'A5', to: 'A0' });
    });

    it('notices home losing its static when its pipe is disconnected', async () => {
        staticIsBack(1);
        const home = { ...daisy, solarsystem_id: 31, solarsystem: { class: '5', name: 'J2', statics: [{ name: 'V753', leads_to: 'c6' }] } } as unknown as TMapSolarsystem;
        systems.set(1, home);
        systems.set(2, alpha([]));
        const connections = shallowReactive(new Map([[1, toDaisy]]));
        const store = { systems, connections, bandLayout: { value: { parentOf: new Map() } }, meta: { value: { home_solarsystem_id: 31, bookmark_ignored_alias: 'Daisy' } } } as unknown as MapStore;
        scope.run(() => useStaticCertainty(store));
        await nextTick();
        expect(minutesWithoutStatic(1)).toBeNull();
        connections.delete(1);
        await nextTick();
        expect(minutesWithoutStatic(1)).toBe(0);
    });

    it('knows a successor by when it came', () => {
        expect(followsOldStatic(ago(1), ago(40), now)).toBe(true);
        expect(followsOldStatic(ago(40), ago(40), now)).toBe(false);
        expect(followsOldStatic(ago(3), ago(3), now)).toBe(false);
        expect(followsOldStatic(ago(3), null, now)).toBe(true);
        expect(followsOldStatic(null, ago(3), now)).toBe(false);
    });
});
