import { BACK_MS, ClientPresence, GONE_MS } from '@/lib/cameras/presence';
import { describe, expect, it } from 'vitest';

const nothing = { close: [], back: [], forget: [] };

describe('ClientPresence', () => {
    it('stops a client that logged out, not one that blinked', () => {
        const presence = new ClientPresence();
        expect(presence.look(['Luigi'], ['Luigi'], 0)).toEqual(nothing);
        expect(presence.look([], ['Luigi'], 3000)).toEqual(nothing);
        expect(presence.look(['Luigi'], ['Luigi'], 6000)).toEqual(nothing);
        expect(presence.look([], ['Luigi'], 9000)).toEqual(nothing);
        expect(presence.look([], ['Luigi'], 9000 + GONE_MS)).toEqual({ close: ['Luigi'], back: [], forget: [] });
        expect(presence.look([], [], 9000 + GONE_MS + 3000)).toEqual(nothing);
    });

    it('picks a client up again after a relog, once', () => {
        const presence = new ClientPresence();
        presence.look([], ['Luigi'], 0);
        presence.look([], ['Luigi'], GONE_MS);
        expect(presence.look(['Luigi'], [], 60_000)).toEqual({ close: [], back: ['Luigi'], forget: [] });
        expect(presence.look(['Luigi'], ['Luigi'], 63_000)).toEqual(nothing);
    });

    it('forgets a client that stays away', () => {
        const presence = new ClientPresence();
        presence.expect(['Luigi'], 0);
        expect(presence.look([], [], BACK_MS)).toEqual(nothing);
        expect(presence.look(['Luigi'], [], BACK_MS + 1)).toEqual({ close: [], back: [], forget: ['Luigi'] });
        expect(presence.look(['Luigi'], [], BACK_MS + 2)).toEqual(nothing);
    });

    it('brings back what was shared last time, even when its client shows up a bit later', () => {
        const presence = new ClientPresence();
        presence.expect(['Luigi', 'Mario'], 0);
        expect(presence.look(['Mario'], [], 0).back).toEqual(['Mario']);
        expect(presence.look(['Mario', 'Luigi'], ['Mario'], 20_000).back).toEqual(['Luigi']);
    });

    it('leaves a client you closed yourself alone', () => {
        const presence = new ClientPresence();
        presence.expect(['Luigi'], 0);
        presence.settle('Luigi');
        expect(presence.look(['Luigi'], [], 1000)).toEqual(nothing);
    });
});
