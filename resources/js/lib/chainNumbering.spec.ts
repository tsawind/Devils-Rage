import { autoFlagsForType, connectionFlag, returnFlag, spawnFlag, staticNames, validateManualAlias, holeTypeCode } from '@/lib/chainNumbering';
import { describe, expect, it } from 'vitest';

describe('connectionFlag', () => {
    it('marks K162 as k, static as s, wandering as w', () => {
        expect(connectionFlag({ wormholeName: 'K162' })).toBe('k');
        expect(connectionFlag({ wormholeName: 'K162', is_static: true })).toBe('k');
        expect(connectionFlag({ wormholeName: 'V753', is_static: true })).toBe('s');
        expect(connectionFlag({ wormholeName: 'V753', is_wandering: true })).toBe('w');
        expect(connectionFlag({ wormholeName: 'C248' })).toBe('');
        // 7 Dec: with the system's statics, another type is wandering.
        expect(connectionFlag({ wormholeName: 'X877', staticNames: ['V753'] })).toBe('w');
        expect(connectionFlag({ wormholeName: 'V753', staticNames: ['V753'] })).toBe('');
        expect(connectionFlag({ wormholeName: 'K162', staticNames: ['V753'] })).toBe('k');
    });
});

describe('autoFlagsForType', () => {
    const daisyStatics = ['V753'];

    it('ticks Static for the first V753 in Daisy', () => {
        expect(autoFlagsForType({ wormholeName: 'V753', staticNames: daisyStatics, otherStaticExists: false })).toEqual({ is_static: true, is_wandering: false });
    });

    it('ticks Wandering for a second V753 in Daisy', () => {
        expect(autoFlagsForType({ wormholeName: 'V753', staticNames: daisyStatics, otherStaticExists: true })).toEqual({ is_static: false, is_wandering: true });
    });

    it('clears both for other types and K162s', () => {
        expect(autoFlagsForType({ wormholeName: 'C248', staticNames: daisyStatics, otherStaticExists: false })).toEqual({ is_static: false, is_wandering: false });
        expect(autoFlagsForType({ wormholeName: 'K162', staticNames: ['K162'], otherStaticExists: false })).toEqual({ is_static: false, is_wandering: false });
    });
});

describe('validateManualAlias', () => {
    it('accepts a free number and refuses one already used', () => {
        const used = new Map([['12', 'UAZ-576']]);
        expect(validateManualAlias('14', used)).toEqual({ ok: true, alias: '14' });
        expect(validateManualAlias('12', used)).toEqual({ ok: false, error: 'Number 12 is already used by UAZ-576.' });
        expect(validateManualAlias(null, used).ok).toBe(false);
    });
});

describe('patch 37: s / w / k on way backs', () => {
    it('a way back through a marked wandering is w, a static s', () => {
        expect(returnFlag({ wormholeName: null }, { wormholeName: 'N770', is_wandering: true })).toBe('w');
        expect(returnFlag({ wormholeName: 'K162' }, { wormholeName: 'U210', is_static: true })).toBe('s');
    });

    it('a real type that is not one of its system statics is a wandering', () => {
        expect(returnFlag({}, { wormholeName: 'N770', staticNames: ['H296'] })).toBe('w');
        expect(spawnFlag({ wormholeName: 'H296', staticNames: ['H296'] })).toBe('');
    });

    it('k when all we know is the K162 side (or the far side type without its statics)', () => {
        expect(returnFlag({ wormholeName: 'K162' }, {})).toBe('k');
        expect(returnFlag({}, { wormholeName: 'N770' })).toBe('k');
        expect(returnFlag({}, {})).toBe('');
    });

    it('this side holds the real type: it spawned here', () => {
        expect(returnFlag({ wormholeName: 'V753', is_static: true }, { wormholeName: 'K162' })).toBe('s');
    });

    it('reads a system statics', () => {
        expect(staticNames({ solarsystem: { statics: [{ name: 'H296' }] } })).toEqual(['H296']);
        expect(staticNames({ solarsystem: { statics: [] } })).toBeNull();
    });
});

describe('29 Dec: holeTypeCode', () => {
    it('falls back to the type code when there is no wormhole data', () => {
        expect(holeTypeCode({ wormhole: null, type_code: 'J377' })).toBe('J377');
        expect(holeTypeCode({ wormhole: { name: 'S047' }, type_code: 'S047' })).toBe('S047');
        expect(holeTypeCode({ wormhole: null, signature_type: { signature: 'C729' } })).toBe('C729');
        expect(holeTypeCode(null)).toBeNull();
    });
});
