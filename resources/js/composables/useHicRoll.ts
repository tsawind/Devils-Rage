import type { TFleetShip } from '@/composables/useFleet';
import type { TRollNow, TRollPilot } from '@/lib/hicRoll';
import { holeWindow, type TObservation } from '@/lib/holeWindow';
import type { TConnectionJump } from '@/pages/maps';
import { ref } from 'vue';

/** 30 Dec: the hole being rolled with the helper, and what you said you saw of each (this browser). */
export const hicRollId = ref<number | null>(null);
export type TLook = Pick<TObservation, 'status' | 'logged' | 'flip'>;
const looks = ref<Record<number, TLook[]>>({});
const key = (connectionId: number): string => `hic-looks:${connectionId}`;

export function looksAt(connectionId: number): TLook[] {
    if (looks.value[connectionId]) return looks.value[connectionId];
    try {
        const saved: unknown = JSON.parse(window.localStorage.getItem(key(connectionId)) ?? '[]');
        return Array.isArray(saved) ? (saved as TLook[]) : [];
    } catch {
        return [];
    }
}

export function saveLooks(connectionId: number, list: TLook[]): void {
    looks.value = { ...looks.value, [connectionId]: list };
    try {
        window.localStorage.setItem(key(connectionId), JSON.stringify(list));
    } catch {
        // Private window: kept until the page closes.
    }
}

/** A look added: what changed the hole is at most what went through since the look before. */
export function addLook(list: readonly TLook[], status: TObservation['status'], logged: number): TLook[] {
    const before = list.at(-1) ?? { status: 'fresh' as const, logged: 0, flip: null };
    const since = Math.max(0, logged - before.logged);
    return [...list, { status, logged, flip: status !== before.status && since > 0 ? since : null }].slice(-60);
}

const FLEET_CATCHES_UP_MS = 90_000;
const RANK = { fresh: 0, reduced: 1, critical: 2 } as const;

/**
 * What's left, from the hole's type, every logged jump, your looks and the map's own mark.
 * `consistent`: false when they can't all be true (a jump missing from the log, a wrong mark).
 */
export function rollNow(
    hole: { total: number; maxJump: number | null; status: TRollNow['status']; statusLogged: number },
    logged: number,
    seen: readonly TLook[],
): TRollNow & { consistent: boolean } {
    const last = seen.at(-1)?.status ?? 'fresh';
    // Marked on the map further than your last look (someone else saw it): counts as a look too.
    const marked = RANK[hole.status] > RANK[last] ? [{ status: hole.status, logged: hole.statusLogged, flip: null }] : [];
    const window = holeWindow({ nominal: hole.total, observations: [...seen, ...marked], loggedNow: logged });
    const status = RANK[hole.status] > RANK[last] ? hole.status : last;
    const plain: [number, number] = [Math.max(0, hole.total * 0.9 - logged), Math.max(0, hole.total * 1.1 - logged)];
    const [low, high] = window.consistent ? window.left : plain;
    return { low, high, logged, status, maxJump: hole.maxJump, lastDirection: null, consistent: window.consistent };
}

/**
 * 30 Dec (Tsa: only a fit that's known): what a ship weighs is all this goes by, so a ship whose fit
 * nobody knows takes no part. Outside, everything waits until it's home.
 */
export function withKnownFits(pilots: readonly TRollPilot[], known: (id: number) => boolean): { pilots: TRollPilot[]; stayHome: TRollPilot[]; bringHome: TRollPilot[] } {
    const unknown = pilots.filter((pilot) => !known(pilot.id));
    return {
        pilots: pilots.filter((pilot) => known(pilot.id)),
        stayHome: unknown.filter((pilot) => pilot.side === 'home'),
        bringHome: unknown.filter((pilot) => pilot.side === 'out'),
    };
}

/** The ships that roll: which side each is on (its last jump here, else where EVE has it) and its masses. */
export function rollPilots(
    ships: readonly TFleetShip[],
    jumps: readonly TConnectionJump[],
    ends: { home: number | null; far: number | null },
    at: number,
): { pilots: TRollPilot[]; away: string[]; lastDirection: TRollNow['lastDirection'] } {
    const newest = [...jumps].sort((a, b) => Date.parse(b.created_at) - Date.parse(a.created_at));
    const away: string[] = [];
    const pilots = ships.flatMap((ship): TRollPilot[] => {
        const mine = newest.filter((jump) => jump.character_id === ship.character_id);
        // A jump just logged is newer than where EVE says the fleet is (read every 30 s).
        const justJumped = mine[0] && at - Date.parse(mine[0].created_at) < FLEET_CATCHES_UP_MS;
        const here = justJumped ? mine[0].to_solarsystem_id : ship.solarsystem_id;
        const side = here === ends.far ? 'out' : here === ends.home ? 'home' : null;
        if (side === null) {
            away.push(ship.name);
            return [];
        }
        const since = (out: boolean): number | null => {
            const jump = mine.find((row) => (row.from_solarsystem_id === ends.home) === out);
            return jump ? Math.max(0, (at - Date.parse(jump.created_at)) / 1000) : null;
        };
        return [
            {
                id: ship.character_id,
                name: ship.name,
                side,
                hot: ship.hot,
                cold: ship.cold,
                thread: ship.tiny < ship.cold * 0.5 ? ship.tiny : null,
                lastOut: since(true),
                lastHome: since(false),
            },
        ];
    });
    const rolling = new Set(pilots.map((pilot) => pilot.id));
    const last = newest.find((jump) => jump.character_id !== null && rolling.has(jump.character_id));
    return { pilots, away, lastDirection: last ? (last.from_solarsystem_id === ends.home ? 'out' : 'home') : null };
}
