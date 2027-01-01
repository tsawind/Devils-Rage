import { describe, expect, it } from 'vitest';
import { isYourOwnWindow } from './ownClicks';

const clicking = { character: 'LuigiSquirrel', idleMs: 500 };
const hit = (kind: 'activation' | 'appeared' | 'shrunk', heardBy: 'picture' | 'both' = 'picture', playing = true) => ({ kind, heardBy, playing });

describe('isYourOwnWindow', () => {
    it('drops what your own windows do on the client you are clicking in', () => {
        expect(isYourOwnWindow(hit('appeared'), true, clicking, 'LuigiSquirrel')).toBe(true);
        expect(isYourOwnWindow(hit('activation'), false, clicking, 'LuigiSquirrel')).toBe(true);
    });

    it('never drops a flare the app saw, or a hole that got smaller', () => {
        expect(isYourOwnWindow(hit('activation'), true, clicking, 'LuigiSquirrel')).toBe(false);
        expect(isYourOwnWindow(hit('shrunk'), true, clicking, 'LuigiSquirrel')).toBe(false);
    });

    it('keeps everything from a client you are not touching', () => {
        expect(isYourOwnWindow(hit('appeared'), true, clicking, 'Marsella Scepter')).toBe(false);
        expect(isYourOwnWindow(hit('appeared'), true, { ...clicking, idleMs: 9000 }, 'LuigiSquirrel')).toBe(false);
        expect(isYourOwnWindow(hit('appeared', 'picture', false), true, clicking, 'LuigiSquirrel')).toBe(false);
        expect(isYourOwnWindow(hit('appeared', 'both'), true, clicking, 'LuigiSquirrel')).toBe(false);
    });
});
