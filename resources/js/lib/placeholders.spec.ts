import { buildPlaceholders, foldLaneHoles, holeDestination, placeholderNodeId } from '@/lib/placeholders';
import { describe, expect, it } from 'vitest';

const FORMATS = { bookmark_alias_scheme: 'numeric' as const, bookmark_ignored_alias: 'Daisy' };

describe('patch 12: placeholder systems', () => {
    it('names main-chain holes by the number they have or will get', () => {
        const systems: Parameters<typeof buildPlaceholders>[0] = [
            { id: 1, alias: 'Daisy', solarsystem: { class: '5' }, pending_holes: [{ id: 50, signature_id: 'KXR-123', alias: null, is_static: false, target_class: '3', wormhole: 'X877' }] },
            { id: 2, alias: 'A', solarsystem: { class: '6' }, pending_holes: [
                { id: 60, signature_id: 'JOW-111', alias: 'A1', is_static: false, target_class: '4', wormhole: null },
                { id: 61, signature_id: 'QPL-222', alias: null, is_static: false, target_class: null, wormhole: null },
            ] },
        ];
        const placeholders = buildPlaceholders(systems, FORMATS);
        expect(placeholders.map((placeholder) => placeholder.label)).toEqual(['Bravo', 'A1', 'A2']);
        expect(placeholders[0].detail).toBe('KXR · C3');
        expect(placeholders[2].detail).toBe('QPL · ?');
        expect(placeholders[0].nodeId).toBe(placeholderNodeId(50));
        expect(placeholders[0].parentId).toBe(1);
    });

    it('leaves combat chain holes blank until they are numbered', () => {
        const systems: Parameters<typeof buildPlaceholders>[0] = [
            { id: 3, alias: '11', combat_color: 'red', solarsystem: { class: '4' }, pending_holes: [
                { id: 70, signature_id: 'MVD-333', alias: null, is_static: true, target_class: 'h', wormhole: null },
                { id: 71, signature_id: 'KLR-444', alias: '112', is_static: false, target_class: '3', wormhole: null },
            ] },
        ];
        const placeholders = buildPlaceholders(systems, FORMATS);
        expect(placeholders.map((placeholder) => placeholder.label)).toEqual(['', '112']);
        expect(placeholders[0].detail).toBe('MVD · HSs');
        expect(placeholders[0].color).toBe('red');
    });

    it('describes where a hole leads', () => {
        expect(holeDestination('3')).toBe('C3');
        expect(holeDestination('h')).toBe('HS');
        expect(holeDestination('unknown')).toBe('?');
        expect(holeDestination(null)).toBe('?');
    });

    it('patch 13: shows the statics a system must have that nobody has scanned', () => {
        const systems: Parameters<typeof buildPlaceholders>[0] = [
            { id: 1, alias: 'Daisy', solarsystem: { class: '5', statics: [{ name: 'H296', leads_to: 'c5' }] }, pending_holes: [] },
            // Alpha: a C6 with a V911 (C5) static, found from Daisy through Daisy's own static (H296 on Daisy's side).
            { id: 2, alias: 'A', solarsystem: { class: '6', statics: [{ name: 'V911', leads_to: 'c5' }] }, pending_holes: [] },
        ];
        const connections = [{ from_map_solarsystem_id: 1, to_map_solarsystem_id: 2, signatures: [{ id: 9, map_solarsystem_id: 1, wormhole: { name: 'H296' } }] }];
        const placeholders = buildPlaceholders(systems, FORMATS, new Set(), { connections, parentOf: new Map([[2, 1]]), homeId: 1 });
        const expected = placeholders.filter((placeholder) => placeholder.expected);
        // Daisy's static is linked (H296 on Daisy's side) so only Alpha's is missing: A0, no note.
        expect(expected.map((placeholder) => placeholder.label)).toEqual(['A0']);
        expect(expected[0].detail).toBe('V911 → C5 static · not identified');
        expect(expected[0].note).toBe(null);
    });

    it('patch 13: notes when the way back could be the static', () => {
        const systems: Parameters<typeof buildPlaceholders>[0] = [
            { id: 2, alias: 'A', solarsystem: { class: '6', statics: [] }, pending_holes: [] },
            // A1: a C5 with a V753 (C6) static, found through a K162 on Alpha's side.
            { id: 3, alias: 'A1', solarsystem: { class: '5', statics: [{ name: 'V753', leads_to: 'c6' }] }, pending_holes: [] },
        ];
        const connections = [{ from_map_solarsystem_id: 2, to_map_solarsystem_id: 3, signatures: [{ id: 9, map_solarsystem_id: 2, wormhole: { name: 'K162' } }] }];
        const expected = buildPlaceholders(systems, FORMATS, new Set(), { connections, parentOf: new Map([[3, 2]]), homeId: null }).filter((placeholder) => placeholder.expected);
        expect(expected).toHaveLength(1);
        expect(expected[0].label).toBe('A10');
        expect(expected[0].note).toBe('maybe *return?');
    });

    it('patch 14: a hole of the static type is only a candidate until it is marked; unlinked systems get none', () => {
        const systems: Parameters<typeof buildPlaceholders>[0] = [
            { id: 3, alias: 'A1', solarsystem: { class: '5', statics: [{ name: 'V753', leads_to: 'c6' }] }, pending_holes: [{ id: 50, signature_id: 'QRT-111', alias: null, is_static: false, target_class: '6', wormhole: 'V753' }] },
            { id: 4, alias: null, solarsystem: { class: '3', statics: [{ name: 'D845', leads_to: 'hs' }] }, pending_holes: [] },
        ];
        const connections = [{ from_map_solarsystem_id: 2, to_map_solarsystem_id: 3, signatures: [] }];
        const expected = buildPlaceholders(systems, FORMATS, new Set(), { connections, parentOf: new Map(), homeId: null }).filter((placeholder) => placeholder.expected);
        expect(expected).toHaveLength(1);
        expect(expected[0].parentId).toBe(3);
        expect(expected[0].note).toBe('maybe QRT?');
        expect(expected[0].detail).toBe('V753 → C6 static · not identified');

        // Marked static: accounted for.
        const markedSystems = systems.map((system) =>
            system.id === 3 ? { ...system, pending_holes: system.pending_holes!.map((hole) => ({ ...hole, is_static: true })) } : system,
        );
        expect(buildPlaceholders(markedSystems, FORMATS, new Set(), { connections, parentOf: new Map(), homeId: null }).filter((placeholder) => placeholder.expected)).toHaveLength(0);
    });
});

describe('patch 18: an untyped hole may be the missing static', () => {
    it('takes the static slot as "Alpha?" with a tag instead of a separate box', () => {
        const systems: Parameters<typeof buildPlaceholders>[0] = [
            { id: 1, alias: 'Daisy', solarsystem: { class: '5', statics: [{ name: 'V753', leads_to: 'c6' }] }, pending_holes: [
                { id: 50, signature_id: 'CPU-120', alias: 'B', is_static: false, target_class: 'l', wormhole: 'C140' },
                { id: 51, signature_id: 'ICK-804', alias: null, is_static: false, target_class: null, wormhole: null },
            ] },
        ];
        const placeholders = buildPlaceholders(systems, FORMATS, new Set(), { connections: [], parentOf: new Map(), homeId: 1 });
        expect(placeholders.filter((placeholder) => placeholder.expected)).toHaveLength(0);
        const ick = placeholders.find((placeholder) => placeholder.signatureId === 51)!;
        expect(ick.label).toBe('Alpha?');
        expect(ick.note).toBe('static? V753');
        expect(ick.maybeStatic).toBe(true);
    });

    it('an untyped hole leading elsewhere is not the static; the box takes the static slot', () => {
        const systems: Parameters<typeof buildPlaceholders>[0] = [
            { id: 1, alias: 'Daisy', solarsystem: { class: '5', statics: [{ name: 'V753', leads_to: 'c6' }] }, pending_holes: [
                { id: 51, signature_id: 'ICK-804', alias: null, is_static: false, target_class: 'h', wormhole: null },
            ] },
            // A system elsewhere in the chain called Alpha no longer pushes the static box to another name.
            { id: 9, alias: 'A', solarsystem: { class: '3', statics: [] }, pending_holes: [] },
        ];
        const expected = buildPlaceholders(systems, FORMATS, new Set(), { connections: [], parentOf: new Map(), homeId: 1 }).filter((placeholder) => placeholder.expected);
        expect(expected.map((placeholder) => placeholder.label)).toEqual(['Alpha']);
    });

    it('patch 18b fix: several untyped holes keep their own numbers; the static gets its box', () => {
        const systems: Parameters<typeof buildPlaceholders>[0] = [
            { id: 1, alias: 'Daisy', solarsystem: { class: '5', statics: [{ name: 'V753', leads_to: 'c6' }] }, pending_holes: [
                { id: 51, signature_id: 'NQI-100', alias: null, is_static: false, target_class: null, wormhole: null },
                { id: 52, signature_id: 'RYT-200', alias: null, is_static: false, target_class: null, wormhole: null },
                { id: 53, signature_id: 'VZF-300', alias: null, is_static: false, target_class: null, wormhole: null },
            ] },
        ];
        const placeholders = buildPlaceholders(systems, FORMATS, new Set(), { connections: [], parentOf: new Map(), homeId: 1 });
        const holes = placeholders.filter((placeholder) => !placeholder.expected);
        expect(holes.some((placeholder) => placeholder.maybeStatic)).toBe(false);
        expect(holes.some((placeholder) => placeholder.label.endsWith('?'))).toBe(false);
        expect(placeholders.filter((placeholder) => placeholder.expected)).toHaveLength(1);
    });

    it('fix: no guess on the untyped hole while another hole has the static\'s type', () => {
        const systems: Parameters<typeof buildPlaceholders>[0] = [
            { id: 1, alias: 'Daisy', solarsystem: { class: '5', statics: [{ name: 'V753', leads_to: 'c6' }] }, pending_holes: [
                { id: 50, signature_id: 'FUN-228', alias: 'A2', is_static: false, target_class: '6', wormhole: 'V753' },
                { id: 51, signature_id: 'XAQ-755', alias: 'A3', is_static: false, target_class: null, wormhole: null },
            ] },
        ];
        const placeholders = buildPlaceholders(systems, FORMATS, new Set(), { connections: [], parentOf: new Map(), homeId: 1 });
        const xaq = placeholders.find((placeholder) => placeholder.signatureId === 51)!;
        expect(xaq.maybeStatic).toBeFalsy();
        expect(xaq.label.endsWith('?')).toBe(false);
    });

    it('patch 18b fix: a lone untyped hole is not guessed while signatures are unscanned', () => {
        const systems: Parameters<typeof buildPlaceholders>[0] = [
            { id: 1, alias: 'Daisy', uncategorized_signatures_count: 2, solarsystem: { class: '5', statics: [{ name: 'V753', leads_to: 'c6' }] }, pending_holes: [
                { id: 51, signature_id: 'ICK-804', alias: null, is_static: false, target_class: null, wormhole: null },
            ] },
        ];
        const placeholders = buildPlaceholders(systems, FORMATS, new Set(), { connections: [], parentOf: new Map(), homeId: 1 });
        expect(placeholders.find((placeholder) => placeholder.signatureId === 51)!.maybeStatic).toBeFalsy();
        expect(placeholders.filter((placeholder) => placeholder.expected)).toHaveLength(1);
    });
});

describe('patch 22d fix: unidentified statics never share an id', () => {
    it('a six-static system and the next system get eight different boxes', () => {
        const statics = ['C1', 'C2', 'C3', 'C4', 'C5', 'C6'].map((leads_to, index) => ({ name: `X${index}0${index}`, leads_to }));
        const systems: Parameters<typeof buildPlaceholders>[0] = [
            { id: 1, alias: 'Daisy', solarsystem: { class: '5', statics: [] }, pending_holes: [] },
            { id: 7, alias: 'A3', solarsystem: { class: '5', statics }, pending_holes: [] },
            { id: 8, alias: 'A4', solarsystem: { class: '4', statics: [{ name: 'C247', leads_to: 'c3' }, { name: 'U574', leads_to: 'c6' }] }, pending_holes: [] },
        ];
        const ids = buildPlaceholders(systems, FORMATS, new Set(), { connections: [7, 8].map((to) => ({ from_map_solarsystem_id: 1, to_map_solarsystem_id: to, type: null, signatures: [] })), parentOf: new Map([[7, 1], [8, 1]]), homeId: 1 })
            .filter((placeholder) => placeholder.expected)
            .map((placeholder) => placeholder.nodeId);
        expect(ids).toHaveLength(8);
        expect(new Set(ids).size).toBe(8);
    });
});

describe('patch 18b: a static and a wanderer of the same type', () => {
    it('two W237 holes: no expected box, both tagged "static?"', () => {
        const systems: Parameters<typeof buildPlaceholders>[0] = [
            { id: 1, alias: 'Daisy', solarsystem: { class: '5', statics: [] }, pending_holes: [] },
            { id: 2, alias: 'A1', solarsystem: { class: '6', statics: [{ name: 'W237', leads_to: 'c6' }] }, pending_holes: [
                { id: 60, signature_id: 'XDH-100', alias: null, is_static: false, target_class: '6', wormhole: 'W237' },
            ] },
        ];
        const connections = [
            { from_map_solarsystem_id: 1, to_map_solarsystem_id: 2, type: null, signatures: [{ id: 70, map_solarsystem_id: 2, signature_id: 'VGU-200', is_static: false, wormhole: { name: 'W237' } }] },
        ];
        const staticDoubts = new Set<number>();
        const placeholders = buildPlaceholders(systems, FORMATS, new Set(), { connections, parentOf: new Map([[2, 1]]), homeId: 1, staticDoubts });
        expect(placeholders.filter((placeholder) => placeholder.expected)).toHaveLength(0);
        expect(placeholders.find((placeholder) => placeholder.signatureId === 60)!.note).toBe('static?');
        expect([...staticDoubts].sort()).toEqual([60, 70]);
    });
});

describe('patch 15: folding unjumped holes in rage lanes', () => {
    const hole = (nodeId: number, parentId: number, armedBy: number | null = null) =>
        ({ nodeId, signatureId: -nodeId, parentId, color: 'red', alias: null, label: '', detail: '', isStatic: false, wormhole: null, massStatus: null, lifetime: null, armedBy }) as const;

    it('folds lane holes into a count, keeps armed ones, opened systems and where you are', () => {
        const all = [hole(-1, 10), hole(-2, 10), hole(-3, 10, 7), hole(-4, 20), hole(-5, 30), hole(-6, 99)];
        const { visible, folded } = foldLaneHoles(all, (id) => id !== 99, new Set([20]), 30);
        expect(visible.map((placeholder) => placeholder.nodeId)).toEqual([-3, -4, -5, -6]);
        expect([...folded]).toEqual([[10, 2]]);
    });

    it('patch 23: a busy system outside the lanes folds only its unidentified statics', () => {
        const expected = (nodeId: number, parentId: number) => ({ ...hole(nodeId, parentId), expected: true });
        const all = [expected(-1, 40), expected(-2, 40), hole(-3, 40), expected(-4, 50)];
        const busy = (id: number) => id === 40;
        const { visible, folded } = foldLaneHoles(all, () => false, new Set(), null, busy);
        expect(visible.map((placeholder) => placeholder.nodeId)).toEqual([-3, -4]);
        expect([...folded]).toEqual([[40, 2]]);
        expect(foldLaneHoles(all, () => false, new Set([40]), null, busy).folded.size).toBe(0);
        expect(foldLaneHoles(all, () => false, new Set(), 40, busy).folded.size).toBe(0);
    });
});

describe('7 Dec: s / k / w on every hole we know', () => {
    it('marks a type that is not one of the system statics as wandering', () => {
        const systems: Parameters<typeof buildPlaceholders>[0] = [
            { id: 1, alias: 'Daisy', solarsystem: { class: '5', statics: [{ name: 'V753', leads_to: 'c6' }] }, pending_holes: [
                { id: 50, signature_id: 'KXR-123', alias: null, is_static: false, target_class: '3', wormhole: 'X877' },
                { id: 51, signature_id: 'DTG-980', alias: null, is_static: false, is_wandering: true, target_class: '6', wormhole: 'V753' },
                { id: 52, signature_id: 'VPQ-053', alias: null, is_static: false, target_class: '6', wormhole: 'V753' },
            ] },
        ];
        const details = buildPlaceholders(systems, FORMATS).map((placeholder) => placeholder.detail);
        expect(details).toContain('KXR · C3w');
        expect(details).toContain('DTG · C6w');
        expect(details).toContain('VPQ · C6');
    });
});
