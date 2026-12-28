/**
 * 28 Dec: the map's watch board: structure timers, the latest D-scan of each system, and which
 * holes of a system with a timer nobody watches.
 */
export type TBoardTimer = {
    id: number;
    kind: string;
    name: string | null;
    owner: string | null;
    state: string;
    timer_at: string;
    map_solarsystem_id: number | null;
    system: string;
};
export type TScan = {
    ships: number | null;
    classes: { name: string; count: number }[];
    ship_types: Record<string, number>;
    combat_probes: number;
    core_probes: number;
    change: { since: string; came: Record<string, number>; went: Record<string, number> } | null;
};
export type TBoardScan = TScan & { id: number; map_solarsystem_id: number; system: string; by: string | null; at: string };
export type TBoardDoor = { pin: string; map_solarsystem_id: number; name: string };
export type TWatchBoard = { now: string; timers: TBoardTimer[]; scans: TBoardScan[]; doors: TBoardDoor[] };

/** Minutes before a timer ends that everyone on the map hears about it (0 = it ended). */
export const WARN_AT = [60, 15, 5, 0] as const;

/** A page opened, or woken up, later than this after a warning's moment stays quiet about it. */
const LATE_MINUTES = 3;

export type TTimerWarning = { key: string; timer: TBoardTimer; minutes: number };

/** The warnings due now that weren't given yet (a changed timer warns again). */
export function dueWarnings(timers: readonly TBoardTimer[], now: number, given: ReadonlySet<string>): TTimerWarning[] {
    const due: TTimerWarning[] = [];
    for (const timer of timers) {
        const left = (Date.parse(timer.timer_at) - now) / 60_000;
        const minutes = WARN_AT.find((mark) => left <= mark && left > mark - LATE_MINUTES);
        if (minutes === undefined) continue;
        const key = `${timer.id}@${timer.timer_at}#${minutes}`;
        if (!given.has(key)) due.push({ key, timer, minutes });
    }
    return due;
}

/** "3× Loki, 2× Sabre". */
export function countsText(counts: Record<string, number>, max = 8): string {
    const list = Object.entries(counts).sort((a, b) => b[1] - a[1]);
    const text = list.slice(0, max).map(([name, count]) => `${count}× ${name}`);
    return [...text, ...(list.length > max ? [`${list.length - max} more`] : [])].join(', ');
}

/** The doors no camera is pinned to. */
export function unwatchedDoors(doors: readonly TBoardDoor[], cameras: readonly { map_connection_id: number | null; signature_id: number | null }[]): TBoardDoor[] {
    const pins = new Set(cameras.flatMap((camera) => [camera.map_connection_id ? `c:${camera.map_connection_id}` : '', camera.signature_id ? `h:${camera.signature_id}` : '']));
    return doors.filter((door) => !pins.has(door.pin));
}
