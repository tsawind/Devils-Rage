import { isWormholeClass } from '@/const/solarsystemClasses';
import { displayAlias, orderStatics, planSignatureAliases, staticIndexOf, staticSlotAlias, staticSlotAliasAt, suggestAlias, type TAliasScheme } from '@/lib/alias';
import { connectionFlag } from '@/lib/chainNumbering';
import { fixedDestination } from '@/lib/specialSystems';
import { chainAliases } from '@/lib/combat';
import { countsUp } from '@/lib/numberingHubs';
import { specialClassWord } from '@/lib/specialSystems';
import { signatureTypeById } from '@/const/signatures';
import { isK162Frigate, k162RangeLabel } from '@/lib/k162';
import { classCode, wayBackCouldBe } from '@/lib/staticCertainty';
import type { TStringedSolarsystemClass } from '@/types/models';
import { shallowRef } from 'vue';

/**
 * Placeholder systems (patch 12): every wormhole signature nobody has jumped
 * yet is drawn as a dashed system where the real one will appear.
 */

/** 30 Dec: what the map calls holes that are likely a static ("A0?"), by signature: the list says the same. */
export const staticGuesses = shallowRef<ReadonlyMap<number, string>>(new Map());

/** Placeholder node ids are negative (the signature id), so they never clash with map systems. */
export function placeholderNodeId(signatureId: number): number {
    return -signatureId;
}

type TPlaceholderHole = {
    id: number;
    signature_id: string | null;
    alias: string | null;
    is_static: boolean;
    is_wandering?: boolean;
    /** 7 Dec: scanning difficulty level (1-5). */
    scan_level?: number | null;
    target_class: TStringedSolarsystemClass | null;
    wormhole: string | null;
    /** Patch 20: the exact type (grouped K162s, K162 frigate). */
    signature_type_id?: number | null;
    mass_status?: string | null;
    lifetime?: string | null;
    armed_by_user_id?: number | null;
    armed_by_name?: string | null;
    ship_size?: string | null;
};

type TPlaceholderSystem = {
    id: number;
    alias?: string | null;
    combat_color?: string | null;
    combat_home?: boolean | null;
    solarsystem?: { class?: TStringedSolarsystemClass | null; statics?: { name: string; leads_to: string }[] | null } | null;
    pending_holes?: TPlaceholderHole[] | null;
    /** Patch 18b fix: signatures not yet scanned down here (0 = fully scanned). */
    uncategorized_signatures_count?: number | null;
    /** Patch 39: the highest hole number the system ever handed out. */
    hole_slot_high?: string | null;
};

/** A connection as the expected-statics check needs it (patch 13). */
type TPlaceholderConnection = {
    from_map_solarsystem_id: number;
    to_map_solarsystem_id: number;
    type?: string | null;
    signatures?:
        | { id: number; map_solarsystem_id: number; signature_id?: string | null; is_static?: boolean | null; wormhole?: { name: string } | null }[]
        | null;
};

type TStaticContext = {
    connections: readonly TPlaceholderConnection[];
    parentOf: ReadonlyMap<number, number>;
    homeId: number | null;
    /**
     * Patch 18b: filled in with the signatures (by id) that might be their system's static when
     * two or more holes have the static's type (a static and a wanderer: no telling which until
     * one collapses). Their pipes get a "static?" tag and the expected box goes away.
     */
    staticDoubts?: Set<number>;
};

/** Ids for expected statics (no signature yet): far below any signature's placeholder id. */
const EXPECTED_BASE = 2_000_000_000;

export type TPlaceholder = {
    /** Negative node id (see placeholderNodeId). */
    nodeId: number;
    signatureId: number;
    parentId: number;
    /** The chain it would join (its parent's), for the lane it sits in. */
    color: string | null;
    /** The number the hole has, or will get (main chain); null while in combat limbo. */
    alias: string | null;
    /** Shown on top: "A11", "Bravo", "—" (main chain, no number yet), "" (combat limbo). */
    label: string;
    /** Shown below: "JOW · C4", "MVD · HS", "QXP · ?". */
    detail: string;
    /** Patch 17: the signature's 3 letters ("JOW"), shown on a green pill; null with no ID yet. */
    sigCode?: string | null;
    /** Patch 17: the detail after the ID ("C4", "C5s", "?"). */
    destination?: string;
    /** Patch 17: the class the hole leads to (for a default pipe size while the type is unknown). */
    targetClass?: string | null;
    /** Patch 17: a frigate-only hole never gets the guessed big pipe. */
    shipSize?: string | null;
    isStatic: boolean;
    /** The hole's type ("D845"), null while unknown or a K162. */
    wormhole: string | null;
    /** Patch 20: the exact signature type (a grouped K162 "C4/5", a K162 frigate). */
    signatureTypeId?: number | null;
    massStatus: string | null;
    lifetime: string | null;
    /** Patch 13: a static the system must have that nobody has scanned yet (no signature: signatureId 0). */
    expected?: boolean;
    /** Patch 18: an untyped hole sitting in a missing static's slot ("Alpha?", "static? V753"). */
    maybeStatic?: boolean;
    /** Patch 13: "maybe *return?" when the way back could be this static. */
    note?: string | null;
    /** Patch 13: armed as someone's next jump (red dashed outline). */
    armedBy?: number | null;
    armedByName?: string | null;
};

const KSPACE: Record<string, string> = { h: 'HS', l: 'LS', n: 'NS', p: 'Pochven' };

/** Where a hole leads: "C3", "HS", or "?" when the type isn't known. */
export function holeDestination(targetClass: TStringedSolarsystemClass | null | undefined): string {
    if (!targetClass || targetClass === 'unknown') return '?';
    // Patch 39: special systems in words (Thera, C13 frig, Vidette, Pochven).
    const word = specialClassWord(targetClass);
    if (word) return word;
    if (isWormholeClass(targetClass)) return `C${targetClass}`;
    return KSPACE[targetClass] ?? targetClass.toUpperCase();
}

/**
 * `linkedSignatureIds`: signatures already linked to a connection (as the
 * connections know them). A hole jumped a moment ago can still be in its
 * system's list until that system's signatures are re-sent; it is skipped.
 */
export function buildPlaceholders(
    systems: readonly TPlaceholderSystem[],
    formats: { bookmark_alias_scheme?: TAliasScheme; bookmark_ignored_alias?: string },
    linkedSignatureIds: ReadonlySet<number> = new Set(),
    /** Patch 13: connections and the way each system was found, for its unscanned statics. */
    context?: TStaticContext,
): TPlaceholder[] {
    const result: TPlaceholder[] = [];
    for (const system of systems) {
        const holes = (system.pending_holes ?? []).filter((hole) => !linkedSignatureIds.has(hole.id));
        if (holes.length === 0) continue;

        const limbo = Boolean(system.combat_color);
        const planned = planPendingHoles(systems, system, formats, holes);
        for (const hole of holes.toSorted((a, b) => a.id - b.id)) {
            const alias = hole.alias ?? planned.get(hole.id) ?? null;
            // Patch 20: a grouped K162 shows its range where the "?" was ("C4/5").
            const type = hole.signature_type_id ? (signatureTypeById.get(hole.signature_type_id) ?? null) : null;
            const destination = k162RangeLabel(type) ?? holeDestination(hole.target_class);
            // 29 Dec: a type that always leads to the same place says so ("LSw Turnur").
            const place = fixedDestination(type) ? ` ${fixedDestination(type)}` : '';
            // Patch 37: s / w / k on the dotted box too (as on its bookmark).
            const typeName = hole.wormhole ?? type?.name ?? null;
            // 7 Dec (Tsa: "C6s, C6k, C6w for everything we know"): a type that isn't one of the
            // system's statics is wandering too.
            const marker = (typeName ?? '').toUpperCase().startsWith('K162')
                ? 'k'
                : connectionFlag({ is_static: hole.is_static, is_wandering: hole.is_wandering, wormholeName: typeName, staticNames: system.solarsystem?.statics?.map((s) => s.name) ?? null });
            result.push({
                nodeId: placeholderNodeId(hole.id),
                signatureId: hole.id,
                parentId: system.id,
                color: system.combat_color ?? null,
                alias,
                label: alias ? displayAlias(alias, formats.bookmark_alias_scheme) : limbo ? '' : '—',
                detail: `${(hole.signature_id ?? '???').slice(0, 3)} · ${destination}${marker}${place}`,
                sigCode: hole.signature_id ? hole.signature_id.slice(0, 3) : null,
                destination: `${destination}${marker}${place}`,
                targetClass: hole.target_class ?? null,
                // Patch 20: a K162 frigate is always frigate-thin.
                shipSize: isK162Frigate(type) ? 'frigate' : (hole.ship_size ?? null),
                isStatic: hole.is_static,
                wormhole: hole.wormhole,
                signatureTypeId: hole.signature_type_id ?? null,
                massStatus: hole.mass_status ?? null,
                lifetime: hole.lifetime ?? null,
                armedBy: hole.armed_by_user_id ?? null,
                armedByName: hole.armed_by_name ?? null,
            });
        }
    }
    if (context) result.push(...expectedStatics(systems, formats, context, result));
    return result;
}

/**
 * The number each unjumped hole in a system has or would get (its locked one,
 * or the planned one; none in combat limbo). `holes` defaults to all of them.
 */
export function planPendingHoles(
    systems: readonly TPlaceholderSystem[],
    system: TPlaceholderSystem,
    formats: { bookmark_alias_scheme?: TAliasScheme; bookmark_ignored_alias?: string },
    holes: readonly TPlaceholderHole[] = system.pending_holes ?? [],
): Map<number, string> {
    return planSignatureAliases({
        parentAlias: system.alias,
        originIsWormhole: isWormholeClass(system.solarsystem?.class ?? null),
        aliases: chainAliases(systems, system),
        scheme: formats.bookmark_alias_scheme,
        ignoredAlias: formats.bookmark_ignored_alias,
        combatHome: Boolean(system.combat_home),
        limbo: Boolean(system.combat_color),
        // Patch 20: one reserved slot per static (A0, A1…); other holes start after them.
        staticCount: system.solarsystem?.statics?.length ?? 1,
        // Patch 39: numbers only count up, except in hubs.
        countUp: countsUp(system),
        slotHigh: system.hole_slot_high ?? null,
        signatures: holes.map((hole) => ({
            id: hole.id,
            isWormhole: true,
            isConnected: false,
            lockedAlias: hole.alias,
            isStatic: hole.is_static,
            staticIndex: hole.is_static ? staticIndexOf(system.solarsystem?.statics, hole.wormhole) : null,
            targetIsWormhole: !hole.target_class || hole.target_class === 'unknown' || isWormholeClass(hole.target_class),
            // Same as the signature list's planner: an unknown class counts as not known.
            targetClass: hole.target_class && hole.target_class !== 'unknown' ? hole.target_class : null,
        })),
    });
}

/**
 * Patch 13: every wormhole system in a chain shows the statics it must have
 * that nobody has scanned yet, as dashed systems: the first takes the static's
 * number (A0, Alpha off Daisy), the others the next free numbers; combat
 * chains leave them unnumbered. When the way back could be one of them it
 * gets the note "maybe *return?".
 */
function expectedStatics(
    systems: readonly TPlaceholderSystem[],
    formats: { bookmark_alias_scheme?: TAliasScheme; bookmark_ignored_alias?: string },
    context: TStaticContext,
    holes: TPlaceholder[],
): TPlaceholder[] {
    const byId = new Map(systems.map((system) => [system.id, system]));
    const result: TPlaceholder[] = [];

    for (const system of systems) {
        const statics = system.solarsystem?.statics ?? [];
        if (statics.length === 0 || !isWormholeClass(system.solarsystem?.class ?? null)) continue;

        const touching = context.connections.filter(
            (connection) => connection.from_map_solarsystem_id === system.id || connection.to_map_solarsystem_id === system.id,
        );
        // Only systems that are part of a chain (linked to something, or home).
        if (touching.length === 0 && system.id !== context.homeId) continue;

        // Patch 14: nothing is assumed. A static is only accounted for by a hole MARKED static
        // (by hand, or by the certain-static check); a hole of the static's type is just a candidate.
        // A hole already named for the static's slot (A0, Alpha off Daisy) is the static by our naming.
        const slot = staticSlotAlias(system.alias, formats.bookmark_ignored_alias, Boolean(system.combat_home)).toUpperCase();
        const marked: (string | null)[] = [];
        const candidates: { name: string; sig: string; id: number | null }[] = [];
        const consider = (hole: { id?: number | null; is_static?: boolean | null; wormhole?: string | null; signature_id?: string | null; alias?: string | null }): void => {
            const name = (hole.wormhole ?? '').toUpperCase() || null;
            if (hole.is_static || (hole.alias ?? '').toUpperCase() === slot) marked.push(name);
            else if (name && !(hole.id && candidates.some((entry) => entry.id === hole.id))) {
                candidates.push({ name, sig: (hole.signature_id ?? '???').slice(0, 3), id: hole.id ?? null });
            }
        };
        for (const hole of system.pending_holes ?? []) consider(hole);
        let wayBack: { thisSideType: string | null; farSideType: string | null; leadsTo: string | null; signatureId: number | null } | null = null;
        const parentId = context.parentOf.get(system.id) ?? null;
        for (const connection of touching) {
            // 30 Dec: two holes linked to one pipe: the static counts, not whichever comes first.
            const here = (connection.signatures ?? []).filter((signature) => signature.map_solarsystem_id === system.id);
            const thisSide = here.find((signature) => signature.is_static) ?? here[0] ?? null;
            const farSide = (connection.signatures ?? []).find((signature) => signature.map_solarsystem_id !== system.id) ?? null;
            const otherId = connection.from_map_solarsystem_id === system.id ? connection.to_map_solarsystem_id : connection.from_map_solarsystem_id;
            // The hole leads on to a system named for the static's slot: that's the static.
            const leadsToSlot = otherId !== parentId && (byId.get(otherId)?.alias ?? '').toUpperCase() === slot;
            if (thisSide || leadsToSlot) {
                consider({
                    id: thisSide?.id ?? null,
                    is_static: thisSide?.is_static || leadsToSlot,
                    wormhole: thisSide?.wormhole?.name ?? null,
                    signature_id: thisSide?.signature_id ?? null,
                });
            }
            if (otherId === parentId && connection.type !== 'stargate') {
                wayBack = {
                    signatureId: thisSide?.id ?? null,
                    thisSideType: thisSide?.wormhole?.name ?? null,
                    farSideType: farSide?.wormhole?.name ?? null,
                    leadsTo: classCode(byId.get(otherId)?.solarsystem?.class ?? null),
                };
            }
        }

        const staticList = statics.map((candidate) => ({ name: candidate.name, leadsTo: candidate.leads_to }));
        const maybeBack = wayBackCouldBe(staticList, wayBack);

        // Marked holes account for their own type first; a marked hole with no type accounts for any one static.
        const untypedMarked = marked.filter((name) => name === null).length;
        const typedMarked = marked.filter((name): name is string => name !== null);
        const missing = statics.filter((candidate) => {
            const index = typedMarked.indexOf(candidate.name.toUpperCase());
            if (index === -1) return true;
            typedMarked.splice(index, 1);
            return false;
        });
        // Patch 18b: two or more holes of the static's type (VGU and XDH, both W237): one is the static,
        // the other a wanderer, and nothing tells which until one collapses. No expected box then;
        // each of them is tagged "static?".
        const doubted = new Set<string>();
        for (const candidate of missing) {
            const name = candidate.name.toUpperCase();
            const sameType = candidates.filter((entry) => entry.name === name);
            if (sameType.length < 2) continue;
            doubted.add(name);
            for (const entry of sameType) {
                if (entry.id === null) continue;
                context.staticDoubts?.add(entry.id);
                const hole = holes.find((placeholder) => placeholder.signatureId === entry.id && !placeholder.expected);
                if (hole) hole.note = 'static?';
            }
        }
        const unscanned = missing.slice(Math.min(untypedMarked, missing.length)).filter((candidate) => !doubted.has(candidate.name.toUpperCase()));
        if (unscanned.length === 0) continue;

        /** "maybe SUE / *return?": the holes that could be this static (none is assumed). */
        const noteFor = (name: string): string | null => {
            const upper = name.toUpperCase();
            const parts = candidates.filter((candidate) => candidate.name === upper).map((candidate) => candidate.sig);
            if (maybeBack.some((back) => back.toUpperCase() === upper)) parts.push('*return');
            return parts.length ? `maybe ${parts.join(' / ')}?` : null;
        };

        const limbo = Boolean(system.combat_color);
        const taken = [
            ...chainAliases(systems, system),
            ...holes.filter((hole) => hole.parentId === system.id && hole.alias).map((hole) => hole.alias as string),
        ];
        // Patch 20: each static has its own reserved slot, in orderStatics order (A0, A1…).
        const ordered = orderStatics(statics);
        const slotOf = (name: string): string =>
            staticSlotAliasAt(
                system.alias,
                Math.max(
                    ordered.findIndex((entry) => entry.name.toUpperCase() === name.toUpperCase()),
                    0,
                ),
                formats.bookmark_ignored_alias,
                Boolean(system.combat_home),
            );
        const reservedSlots = ordered.map((entry) => slotOf(entry.name));
        // Patch 18: a static's slot is only "used" by a hole of this system or a system linked to it
        // (it went to Golf before because the name existed somewhere else in the chain).
        const usedHere = new Set(
            [
                ...holes.filter((hole) => hole.parentId === system.id && !hole.expected && hole.alias).map((hole) => hole.alias as string),
                ...touching.map((connection) =>
                    byId.get(connection.from_map_solarsystem_id === system.id ? connection.to_map_solarsystem_id : connection.from_map_solarsystem_id)?.alias ?? '',
                ),
            ].map((value) => value.toUpperCase()),
        );
        const slotFreeFor = (name: string): boolean => !usedHere.has(slotOf(name).toUpperCase());

        // Patch 18: an untyped hole here could be the missing static: it takes the static's slot
        // ("Alpha?") with a "static? V753" tag instead of a separate "not identified" box.
        const fitsStatic = (hole: TPlaceholder, leadsTo: string): boolean => {
            const target = (hole.targetClass ?? '').toLowerCase().replace(/^c/, '');
            return !target || target === 'unknown' || target === leadsTo.toLowerCase().replace(/^c/, '');
        };
        const untyped = holes.filter((hole) => hole.parentId === system.id && !hole.expected && !hole.wormhole && !hole.isStatic && !hole.maybeStatic);
        // Patch 18b fix: only when it can't be anything else — the system is fully scanned, one static
        // is missing, the way back can't be it, and exactly one untyped hole fits. Otherwise the holes
        // keep their own numbers (A1, A2…) and the static gets its "not identified" box.
        const locked = new Set((system.pending_holes ?? []).filter((hole) => hole.alias).map((hole) => hole.id));
        const fullyScanned = (system.uncategorized_signatures_count ?? 0) === 0;
        const stillMissing = unscanned.filter((candidate, index) => {
            const fitting = untyped.filter((entry) => !entry.maybeStatic && fitsStatic(entry, candidate.leads_to));
            const backCouldBe = maybeBack.some((back) => back.toUpperCase() === candidate.name.toUpperCase());
            // A hole already typed as this static (FUN typed Z060) is the likely static, not an untyped one.
            const typedAsStatic = candidates.some((entry) => entry.name === candidate.name.toUpperCase());
            if (!fullyScanned || unscanned.length !== 1 || backCouldBe || typedAsStatic || fitting.length !== 1) return true;
            const hole = fitting[0];
            hole.maybeStatic = true;
            hole.note = `static? ${candidate.name}`;
            void index;
            // 30 Dec: a number already copied or jumped stays on the box: it's the name in your bookmarks.
            if (!limbo && !locked.has(hole.signatureId) && slotFreeFor(candidate.name)) {
                hole.label = `${displayAlias(slotOf(candidate.name), formats.bookmark_alias_scheme)}?`;
                usedHere.add(slotOf(candidate.name).toUpperCase());
            }
            return false;
        });
        stillMissing.forEach((candidate, index) => {
            let alias: string | null = null;
            if (!limbo) {
                alias = slotFreeFor(candidate.name)
                    ? slotOf(candidate.name)
                    : suggestAlias({
                              parentAlias: system.alias,
                              targetIsWormhole: true,
                              originIsWormhole: true,
                              aliases: [...taken, ...reservedSlots],
                              scheme: formats.bookmark_alias_scheme,
                              ignoredAlias: formats.bookmark_ignored_alias,
                              combatHome: Boolean(system.combat_home),
                          });
                if (alias) {
                    taken.push(alias);
                    usedHere.add(alias.toUpperCase());
                }
            }
            const leadsTo = candidate.leads_to.toUpperCase();
            result.push({
                // Room for 32 statics per system: a 6-static system (index 4, 5) shared ids with the next system's first two boxes.
                nodeId: -(EXPECTED_BASE + system.id * 32 + index),
                signatureId: 0,
                parentId: system.id,
                color: system.combat_color ?? null,
                alias,
                label: alias ? displayAlias(alias, formats.bookmark_alias_scheme) : limbo ? `static ${leadsTo}` : '—',
                // Patch 18: always "not identified" (the hole may well be in the list already).
                detail: `${candidate.name} → ${leadsTo} static · not identified`,
                isStatic: true,
                wormhole: candidate.name,
                massStatus: null,
                lifetime: null,
                expected: true,
                note: noteFor(candidate.name),
            });
        });
    }
    return result;
}

/** Patch 23: a system with this many connections (jumped plus unjumped) folds its unidentified statics. */
export const BUSY_SYSTEM_CONNECTIONS = 8;

/**
 * Patch 15: in rage lanes a system's unjumped holes fold into one chip
 * ("+3 holes"), so the lane stays narrow. Patch 23: a busy system (a drifter
 * hole, Thera) folds its unidentified statics the same way, in any chain.
 * Armed holes, the system you're in and systems you opened keep theirs.
 */
export function foldLaneHoles(
    placeholders: readonly TPlaceholder[],
    inLane: (parentId: number) => boolean,
    opened: ReadonlySet<number>,
    currentSystemId: number | null,
    isBusy: (parentId: number) => boolean = () => false,
): { visible: TPlaceholder[]; folded: Map<number, number> } {
    const visible: TPlaceholder[] = [];
    const folded = new Map<number, number>();
    for (const placeholder of placeholders) {
        const foldable = inLane(placeholder.parentId) || (Boolean(placeholder.expected) && isBusy(placeholder.parentId));
        const keep = !foldable || Boolean(placeholder.armedBy) || opened.has(placeholder.parentId) || placeholder.parentId === currentSystemId;
        if (keep) visible.push(placeholder);
        else folded.set(placeholder.parentId, (folded.get(placeholder.parentId) ?? 0) + 1);
    }
    return { visible, folded };
}
