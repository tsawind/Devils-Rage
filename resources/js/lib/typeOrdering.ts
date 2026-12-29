import { matchesQuickKey } from '@/lib/arming';
import { isK162Frigate, k162Classes, k162Order } from '@/lib/k162';

/**
 * Patch 20: the order of the Type lists.
 *
 * Default: the system's statics, the K162 options for where you stand, the
 * hole types often seen on this map from this class, every other hole (hs,
 * ls, ns, C1 … C6), and the rare ones last (frigate holes, Thera, Turnur,
 * drifters). A quick key (1–6, h, l, n, f) doesn't hide anything: it lifts the
 * matching types to the top — "5" puts K162 C5 first, then K162 ranges with a
 * C5 in them, the static that goes to a C5, then the other holes to a C5.
 * 29 Dec: a letter is the start of a code first ("N" = N770), then what leads there (nullsec).
 */

type TOrderType = { id: number; signature: string; target_class?: string | null; extra?: string | null };

const QUICK = new Set(['1', '2', '3', '4', '5', '6', 'h', 'l', 'n', 'f']);

export function isQuickKey(query: string): boolean {
    return QUICK.has(query.trim().toLowerCase());
}

/** Rare holes: the special ones (Thera, Turnur, drifters, Pochven…). Patch 37: frigate holes are common, they list with the rest. */
export function isRareType(type: TOrderType): boolean {
    if (type.signature.toUpperCase() === 'K162') return false;
    return Boolean(type.extra);
}

/** Where a type ranks for a quick key (lower = higher in the list), or null when it doesn't match. */
export function quickKeyRank(key: string, type: TOrderType, staticNames: readonly string[]): number | null {
    const normalized = key.trim().toLowerCase();
    const k162 = type.signature.toUpperCase() === 'K162';
    // 6 Dec (Tsa: from home, "H" should put H296 at the top): this system's own static whose name
    // starts with the key comes before everything that merely leads to that class.
    if (!k162 && staticNames.includes(type.signature.toUpperCase()) && type.signature.toUpperCase().startsWith(normalized.toUpperCase())) return -1;
    if (normalized === 'f') {
        if (k162) return isK162Frigate(type) ? 0 : null;
        return matchesQuickKey('f', type) ? 3 : null;
    }
    if (k162) {
        const classes = k162Classes(type);
        if (classes.length === 1 && classes[0] === normalized) return 0;
        if (classes.length > 1 && classes.includes(normalized)) return 1;
        return null;
    }
    if (!matchesQuickKey(normalized, type)) return null;
    return staticNames.includes(type.signature.toUpperCase()) ? 2 : 3;
}

const LEADS: Record<string, string> = { h: 'Leads to highsec', l: 'Leads to lowsec', n: 'Leads to nullsec', f: 'Frigate holes' };

/**
 * 29 Dec (Tsa: "N770" typed in a C3 came after everything to nullsec): what a quick key puts on
 * top. The codes that start with it and spawn here, what leads to that class, then the codes
 * that start with it but aren't listed for where you stand.
 */
export function quickKeySections<T extends TOrderType>(
    key: string,
    all: readonly T[],
    spawnsHere: (type: T) => boolean,
    staticNames: readonly string[],
): { key: string; label: string; items: T[] }[] {
    const needle = key.trim().toLowerCase();
    const letter = needle.toUpperCase();
    const starts = startsWithFirst(needle, all);
    const here = starts.filter(spawnsHere);
    const taken = new Set(starts.map((type) => type.id));
    const leads = all
        .map((type, index) => ({ type, index, rank: taken.has(type.id) ? null : quickKeyRank(needle, type, staticNames) }))
        .filter((entry) => entry.rank !== null)
        .toSorted((a, b) => (a.rank as number) - (b.rank as number) || a.index - b.index)
        .map((entry) => entry.type);
    return [
        { key: 'starts', label: `Starts with ${letter}`, items: here },
        { key: 'match', label: LEADS[needle] ?? `Matches ${letter}`, items: leads },
        { key: 'starts-other', label: `Starts with ${letter} (not listed for this class)`, items: starts.filter((type) => !spawnsHere(type)) },
    ];
}

/**
 * The hole types seen most on the map from systems of the class you stand in
 * (statics and K162s left out): name → times seen. Learns by itself.
 */
export function oftenSeenCounts(
    systems: Iterable<{ id: number; solarsystem?: { class?: string | null } | null; pending_holes?: { wormhole?: string | null }[] | null }>,
    connections: Iterable<{ signatures?: { map_solarsystem_id: number; wormhole?: { name?: string | null } | null }[] | null }>,
    standingClass: string | null | undefined,
): Map<string, number> {
    const counts = new Map<string, number>();
    if (!standingClass) return counts;
    const classOf = new Map<number, string | null | undefined>();
    const add = (name: string | null | undefined) => {
        const value = (name ?? '').trim().toUpperCase();
        if (!value || value === 'K162') return;
        counts.set(value, (counts.get(value) ?? 0) + 1);
    };
    for (const system of systems) {
        classOf.set(system.id, system.solarsystem?.class);
        if (system.solarsystem?.class !== standingClass) continue;
        for (const hole of system.pending_holes ?? []) add(hole.wormhole);
    }
    for (const connection of connections) {
        for (const signature of connection.signatures ?? []) {
            if (classOf.get(signature.map_solarsystem_id) === standingClass) add(signature.wormhole?.name);
        }
    }
    return counts;
}

/** The "often seen" group: types seen at least twice, most first, at most `limit`. */
export function oftenSeen<T extends TOrderType>(types: readonly T[], counts: ReadonlyMap<string, number>, staticNames: readonly string[], limit = 4): T[] {
    return types
        .filter((type) => type.signature.toUpperCase() !== 'K162' && !staticNames.includes(type.signature.toUpperCase()) && (counts.get(type.signature.toUpperCase()) ?? 0) >= 2)
        .toSorted((a, b) => (counts.get(b.signature.toUpperCase()) ?? 0) - (counts.get(a.signature.toUpperCase()) ?? 0))
        .slice(0, limit);
}

export { k162Order };

/**
 * Patch 20: the Type list as labelled groups, the same order everywhere
 * (signature list, a dotted system's Type menu). `here` = types that spawn
 * where you stand; `elsewhere` = every other type. A quick key lifts its
 * matches into a first group; any other text filters by name.
 */
export function typeSections<T extends TOrderType & { name?: string | null; spawn_areas?: readonly string[] | null }>(params: {
    here: readonly T[];
    elsewhere: readonly T[];
    staticNames: readonly string[];
    standingClass: string | null | undefined;
    query: string;
    counts: ReadonlyMap<string, number>;
    offers: (type: T) => boolean;
    matches: (query: string, type: T) => boolean;
}): { key: string; label: string; items: T[] }[] {
    const upperStatics = params.staticNames.map((name) => name.toUpperCase());
    const isStatic = (type: T) => upperStatics.includes(type.signature.toUpperCase());
    const k162 = params.here.filter((type) => type.signature.toUpperCase() === 'K162' && params.offers(type)).toSorted((a, b) => k162Order(a) - k162Order(b));
    const statics = params.here.filter((type) => type.signature.toUpperCase() !== 'K162' && isStatic(type));
    const plain = params.here.filter((type) => type.signature.toUpperCase() !== 'K162' && !isStatic(type));
    const often = oftenSeen(plain, params.counts, upperStatics);
    const common = plain.filter((type) => !isRareType(type) && !often.includes(type));
    const otherCommon = params.elsewhere.filter((type) => type.signature.toUpperCase() !== 'K162' && !isRareType(type));
    const rare = [...plain, ...params.elsewhere.filter((type) => type.signature.toUpperCase() !== 'K162')].filter((type) => isRareType(type));
    const groups = [
        { key: 'statics', label: 'Statics', items: statics },
        { key: 'k162', label: 'K162', items: k162 },
        { key: 'often', label: 'Often seen on this map', items: often },
        { key: 'wormholes', label: 'Wormholes', items: common },
        { key: 'other', label: 'Other wormholes (not listed for this class)', items: otherCommon },
        { key: 'rare', label: 'Rare: Thera, Turnur, drifter', items: rare },
    ];
    const needle = params.query.trim().toLowerCase();
    if (isQuickKey(needle)) {
        const spawning = new Set(params.here);
        const top = quickKeySections(needle, groups.flatMap((group) => group.items), (type) => spawning.has(type), upperStatics);
        const lifted = new Set(top.flatMap((group) => group.items));
        return [...top, ...groups.map((group) => ({ ...group, items: group.items.filter((type) => !lifted.has(type)) }))].filter((group) => group.items.length);
    }
    // Patch 37: names that start with what you typed come first ("C2" → C248), the ones that
    // spawn here before the rest.
    const starts = startsWithFirst(needle, groups.flatMap((group) => group.items));
    const lifted = new Set(starts);
    return [
        { key: 'starts', label: `Starts with ${needle.toUpperCase()}`, items: starts },
        ...groups.map((group) => ({ ...group, items: group.items.filter((type) => !lifted.has(type) && params.matches(needle, type)) })),
    ].filter((group) => group.items.length);
}

/** Patch 37: the types whose code starts with the search, in list order, each once (none for an empty search). */
export function startsWithFirst<T extends TOrderType>(query: string, items: readonly T[]): T[] {
    const needle = query.trim().toUpperCase();
    if (needle === '') return [];
    const seen = new Set<number>();
    return items.filter((type) => {
        if (!type.signature.toUpperCase().startsWith(needle) || seen.has(type.id)) return false;
        seen.add(type.id);
        return true;
    });
}
