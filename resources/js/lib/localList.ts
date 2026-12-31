/**
 * 31 Dec: a Local member list copied in EVE (click a name in Local, Ctrl+A, Ctrl+C), and what the
 * mapper found out about it.
 */
export type TLocalShip = { type_id: number; name: string; group: string; count: number; last_at: string };
export type TLocalPilot = {
    id: number;
    name: string;
    corporation_id: number;
    corporation: string | null;
    alliance_id: number | null;
    ships: TLocalShip[];
    roles: string[];
    last_at: string | null;
    /** The system of this map it was last on a kill in. */
    here: string | null;
};
export type TLocalGroup = {
    type: 'alliance' | 'corporation';
    id: number;
    name: string;
    count: number;
    /** Whose farm it is, as linked on this map. */
    farm: string | null;
    /** "Fortizar in A3": structures its name is on, in systems on this map. */
    structures: string[];
    roles: Record<string, number>;
};
export type TLocalScan = {
    entry_id: number | null;
    solarsystem_id: number | null;
    pilot: string | null;
    by: string | null;
    at: string;
    total: number;
    ours: number;
    unknown: string[];
    pilots: TLocalPilot[];
    groups: TLocalGroup[];
    change: { since: string; came: string[]; went: string[] } | null;
};

const NAME = /^[\p{L}\p{N}][\p{L}\p{N}' .-]{2,36}$/u;

/** The names, when every line is one; otherwise null. */
export function localNames(text: string): string[] | null {
    const lines = text
        .split(/\r?\n/)
        .map((line) => line.trim())
        .filter(Boolean);
    if (!lines.length || lines.length > 500 || !lines.every((line) => NAME.test(line))) return null;
    return [...new Set(lines)];
}

/** A pasted text is taken for a Local list from two names up (one name may be anything). */
export function looksLikeLocal(text: string): boolean {
    return (localNames(text)?.length ?? 0) >= 2;
}

export const ROLE_LABELS: Record<string, string> = { capital: 'capital', 'black ops': 'black ops', tackle: 'tackle', cloaky: 'cloaky', logi: 'logi' };
const ROLE_ORDER = ['capital', 'black ops', 'tackle', 'cloaky', 'logi'];

/** "2 tackle, 1 cloaky" */
export function rolesText(roles: Record<string, number>): string {
    return ROLE_ORDER.filter((role) => roles[role])
        .map((role) => `${roles[role]} ${ROLE_LABELS[role]}`)
        .join(', ');
}

/** One line for the message that pops up: "14 strangers: 9 Night Shift, 3 Orlo Freight, 2 more". */
export function localHeadline(scan: Pick<TLocalScan, 'pilots' | 'groups' | 'ours'>): string {
    const strangers = scan.pilots.length;
    if (!strangers) return scan.ours ? 'Only us in Local' : 'Nobody in Local';
    const shown = scan.groups.slice(0, 3);
    const rest = strangers - shown.reduce((sum, group) => sum + group.count, 0);
    const groups = [...shown.map((group) => `${group.count} ${group.name}`), ...(rest > 0 ? [`${rest} more`] : [])].join(', ');
    return `${strangers} stranger${strangers === 1 ? '' : 's'}: ${groups}`;
}

/** Those who matter most first: capitals and tackle, then who was seen lately, then by name. */
export function sortPilots(pilots: readonly TLocalPilot[]): TLocalPilot[] {
    const weight = (pilot: TLocalPilot) => ROLE_ORDER.reduce((sum, role, index) => sum + (pilot.roles.includes(role) ? 2 ** (ROLE_ORDER.length - index) : 0), 0);
    return [...pilots].sort((a, b) => weight(b) - weight(a) || (b.last_at ?? '').localeCompare(a.last_at ?? '') || a.name.localeCompare(b.name));
}
