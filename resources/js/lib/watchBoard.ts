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
/** 29 Dec: a ship that isn't ours, and what the scans and cameras say about where it is now. */
export type TVisitor = {
    id: number;
    ship: string;
    type: string;
    type_id: number;
    pilot: string | null;
    pilot_id: number | null;
    /** here: on the latest scan · crossed / back: jumps seen on a watched hole · missing: off the scans · elsewhere: its system left the map */
    state: 'here' | 'crossed' | 'back' | 'missing' | 'elsewhere';
    map_solarsystem_id: number | null;
    system: string | null;
    seen_at: string;
    missing_at: string | null;
    crossings: { at: string; door: string }[];
    /** Holes a camera was on the whole time since they were last seen. */
    watched: string[];
    open: { name: string; watched_since: string | null }[];
    sightings: { at: string; seen: boolean; system: string | null; by: string | null }[];
};
/** 31 Dec: a ship that was in the home system in the last month. */
export type TStranger = {
    id: number;
    ship: string;
    type: string;
    type_id: number;
    pilot: string | null;
    pilot_id: number | null;
    seen_at: string;
    first_at: string;
    /** On how many different days. */
    days: number;
    /** The first scan they weren't on any more; null: nobody scanned within 12 hours. */
    left_scan: string | null;
};
export type TWatchBoard = { now: string; timers: TBoardTimer[]; scans: TBoardScan[]; doors: TBoardDoor[]; visitors?: TVisitor[]; strangers?: TStranger[] };

/** Minutes before a timer ends that everyone on the map hears about it (0 = it ended). */
export const WARN_AT = [60, 15, 5, 0] as const;

/** A page opened, or woken up, later than this after a warning's moment stays quiet about it. */
const LATE_MINUTES = 3;

/** minutes: the mark it's for; left: the minutes really left (a page opened a bit later). */
export type TTimerWarning = { key: string; timer: TBoardTimer; minutes: number; left: number };

/** The warnings due now that weren't given yet (a changed timer warns again). */
export function dueWarnings(timers: readonly TBoardTimer[], now: number, given: ReadonlySet<string>): TTimerWarning[] {
    const due: TTimerWarning[] = [];
    for (const timer of timers) {
        const left = (Date.parse(timer.timer_at) - now) / 60_000;
        const minutes = WARN_AT.find((mark) => left <= mark && left > mark - LATE_MINUTES);
        if (minutes === undefined) continue;
        const key = `${timer.id}@${timer.timer_at}#${minutes}`;
        if (!given.has(key)) due.push({ key, timer, minutes, left: minutes === 0 ? 0 : Math.max(1, Math.round(left)) });
    }
    return due;
}

/** 31 Dec: said out loud: "60 minutes till armor timer. The Factory." */
export function spokenWarnings(warnings: readonly TTimerWarning[]): string {
    return warnings
        .map(({ timer, left }) => {
            const which = timer.state === 'hull_timer' ? 'hull timer' : timer.state === 'armor_timer' ? 'armor timer' : 'timer';
            // "J145523 - The Factory": the system's number is no use spoken.
            const name = (timer.name ?? timer.kind).replace(/^J\d{6}\s*-\s*/i, '').trim();
            return `${left > 0 ? `${left} minute${left === 1 ? '' : 's'} till ${which}` : `The ${which} is up now`}.${name ? ` ${name}.` : ''}`;
        })
        .join(' ');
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

/** "22:41", EVE time. */
export function eveClock(iso: string): string {
    return new Date(iso).toISOString().slice(11, 16);
}

/** "30 Dec 22:41", EVE time. */
export function eveDayClock(iso: string): string {
    const at = new Date(iso);
    return `${at.toLocaleDateString('en-GB', { day: 'numeric', month: 'short', timeZone: 'UTC' })} ${eveClock(iso)}`;
}

/**
 * 31 Dec: a stranger at home, in words. Off the scan isn't gone: cloaked, out of range and logged
 * off look the same.
 */
export function strangerText(stranger: TStranger): string {
    const often = stranger.days > 1 ? ` On ${stranger.days} days since ${eveDayClock(stranger.first_at).split(' ').slice(0, 2).join(' ')}.` : '';
    return `Last on scan ${eveDayClock(stranger.seen_at)}. ${stranger.left_scan ? `Off it by ${eveDayClock(stranger.left_scan)}.` : 'No D-scan in the 12 hours after.'}${often}`;
}

/**
 * 29 Dec: where a visitor is, in words. It only says what the scans and cameras can tell: a hole
 * nobody watched the whole time stays a way out.
 */
export function visitorVerdict(visitor: TVisitor, label: (name: string) => string): { tone: 'here' | 'out' | 'unsure'; headline: string; detail: string | null } {
    const system = visitor.system ? label(visitor.system) : 'a system no longer on the map';
    const seen = eveClock(visitor.seen_at);
    const names = (list: readonly string[]) => list.map(label).join(', ');
    const open = visitor.open.map((door) => `${label(door.name)}${door.watched_since ? ` (watched since ${eveClock(door.watched_since)})` : ''}`).join(', ');
    const last = visitor.crossings[visitor.crossings.length - 1];

    if (visitor.state === 'elsewhere') return { tone: 'unsure', headline: `Last seen ${seen}, in ${system}`, detail: null };
    if (visitor.state === 'here') {
        return { tone: 'here', headline: `In ${system}: on scan at ${seen}`, detail: open ? `Could leave unseen through ${open}.` : visitor.watched.length ? 'Every hole is watched.' : null };
    }
    if (visitor.state === 'crossed' && last) {
        return { tone: 'out', headline: `Probably out through ${label(last.door)} at ${eveClock(last.at)}`, detail: `Last on scan in ${system} at ${seen}, then a jump there that wasn't ours.` };
    }
    if (visitor.state === 'back' && last) {
        return { tone: 'unsure', headline: `Probably back in ${system} since ${eveClock(last.at)}`, detail: `Went out and in through ${label(last.door)}. A new D-scan settles it.` };
    }
    const gone = visitor.missing_at ? `Not on the ${eveClock(visitor.missing_at)} scan.` : '';
    if (!visitor.open.length && visitor.watched.length) {
        return { tone: 'here', headline: `Still in ${system}`, detail: `${gone} Every hole was watched since ${seen}: cloaked, logged off or out of D-scan range.`.trim() };
    }
    return {
        tone: 'unsure',
        headline: `Gone from D-scan in ${system}`,
        detail: [gone, visitor.watched.length ? `Not out through ${names(visitor.watched)} (watched).` : '', open ? `Out through ${open}, or cloaked, logged off or out of range.` : 'Cloaked, logged off or out of range.'].filter(Boolean).join(' '),
    };
}

/** A pilot typed as a name, or as a zKillboard link (then its number). */
export function pilotFrom(text: string): { name: string | null; id: number | null } {
    const id = /character\/(\d+)/.exec(text)?.[1];
    return id ? { name: null, id: Number(id) } : { name: text.trim() || null, id: null };
}

/** Probe results with a ship scanned well enough to know its type ("ABC-123, Ship, …, Prospect"). */
export function hasScannedShip(text: string): boolean {
    return text.split(/\r?\n/).some((line) => {
        const row = line.split('\t').map((cell) => cell.trim());
        return row[1]?.toLowerCase() === 'ship' && Boolean(row[3]);
    });
}
