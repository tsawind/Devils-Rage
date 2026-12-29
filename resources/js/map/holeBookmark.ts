import { focusedClipboard } from '@/lib/popOut';
import { aliasesBelow, suggestAlias } from '@/lib/alias';
import { buildSignatureBookmark, formatBookmarkName, isFrigateOnly, visibleBookmarkName } from '@/lib/bookmark';
import { holeTypeCode, returnFlag, staticNames } from '@/lib/chainNumbering';
import { chainAliases } from '@/lib/combat';
import { nameSeenThrough } from '@/lib/floatingNames';
import { countsUp } from '@/lib/numberingHubs';
import { holeKey, noteHoleCopy } from '@/lib/recopy';
import { getTypeById } from '@/const/signatures';
import { shipSizeFromJumpMass } from '@/lib/shipSize';
import { wormholeMass } from '@/lib/wormholeMass';
import type { TPlaceholder } from '@/lib/placeholders';
import { signatureToast } from '@/lib/signatureToast';
import { updateSignature } from '@/map/actions/updateSignature';
import type { MapStore } from '@/map/store/mapStore';
import type { TMapConnection, TMapSolarsystem, TPendingHole } from '@/pages/maps';
import type { TSignature } from '@/types/models';

/**
 * An unjumped hole as the map knows it (patch 12/13): its system, and the
 * number it has or would take (its own, the planned one, or in a combat
 * chain the next free one).
 */
/** Patch 37: a map system's statics (name and where they lead). */
function staticsOf(system: TMapSolarsystem): { name: string; leads_to?: string | null }[] | null {
    return (system.solarsystem as { statics?: { name: string; leads_to?: string | null }[] | null }).statics ?? null;
}

export function pendingHole(store: MapStore, systemId: number, signatureId: number): { system: TMapSolarsystem; hole: TPendingHole } | null {
    const system = store.systems.get(systemId);
    const hole = system?.pending_holes?.find((candidate) => candidate.id === signatureId);
    return system && hole ? { system, hole } : null;
}

export function claimFor(store: MapStore, system: TMapSolarsystem, hole: TPendingHole, plannedAlias: string | null): string | null {
    if (hole.alias) return hole.alias;
    if (plannedAlias) return plannedAlias;
    const meta = store.meta.value;
    const locked = (system.pending_holes ?? []).map((candidate) => candidate.alias).filter((alias): alias is string => Boolean(alias));
    return suggestAlias({
        parentAlias: system.alias,
        targetIsWormhole: true,
        originIsWormhole: true,
        aliases: [...chainAliases([...store.systems.values()], system), ...locked],
        scheme: meta?.bookmark_alias_scheme,
        ignoredAlias: meta?.bookmark_ignored_alias,
        combatHome: Boolean(system.combat_home),
        targetClass: hole.target_class,
        countUp: countsUp(system),
        slotHigh: system.hole_slot_high ?? null,
    });
}

/** The bookmark name of an unjumped hole, as it would be numbered `alias` (and flagged static or not). */
export function pendingHoleBookmark(store: MapStore, system: TMapSolarsystem, hole: TPendingHole, alias: string | null, isStatic?: boolean): string {
    const meta = store.meta.value;
    if (!meta) return '';
    return buildSignatureBookmark({
        signature: { ...holeAsSignature(hole), ...(isStatic !== undefined ? { is_static: isStatic, is_wandering: false } : {}) },
        currentSystem: {
            alias: system.alias,
            class: system.solarsystem.class,
            statics: staticsOf(system),
            combatHome: Boolean(system.combat_home),
            combatColor: system.combat_color ?? null,
        },
        aliases: chainAliases([...store.systems.values()], system),
        formats: meta,
        plannedAlias: alias,
    });
}

/** The grouped K162 details (`extra` "C4/5", its signature) of a hole's type, for the bookmark's class. */
function groupedType(signatureTypeId: number | null | undefined): { extra?: string | null; signature?: string | null } {
    const type = signatureTypeId ? getTypeById(signatureTypeId) : undefined;
    return type ? { extra: type.extra ?? null, signature: type.signature ?? null } : {};
}

/** A pending hole in the shape the bookmark builder (and armHole) reads. */
export function holeAsSignature(hole: TPendingHole) {
    return {
        id: hole.id,
        signature_id: hole.signature_id,
        // The same details the signature list builds its bookmark from (size, mass, EOL markers).
        ship_size: hole.ship_size ?? null,
        mass_status: hole.mass_status ?? null,
        lifetime: hole.lifetime ?? 'healthy',
        wormhole: { name: hole.wormhole },
        // Patch 28: a grouped K162 ("K162 C4/5") keeps its range in the bookmark (" G4 ZWV C4/5k").
        signature_type: { target_class: hole.target_class, ...groupedType(hole.signature_type_id) },
        is_static: hole.is_static,
        is_wandering: hole.is_wandering,
    };
}

/**
 * Patch 14: the in-game bookmarks that change when the hole `signatureId` in
 * `system` is renamed from → to (an unjumped hole, or a jumped one: then also
 * the far side's way back). Shown in the rename popups.
 */
/**
 * Patch 18b: a hole as it will be once marked as the system's static: the
 * static's type, the class it leads to and its size (the hole itself may have
 * no type yet).
 */
export function asStaticHole(system: TMapSolarsystem, hole: TPendingHole, staticName: string): TPendingHole {
    const leadsTo = (system.solarsystem.statics ?? []).find((candidate) => candidate.name.toUpperCase() === staticName.toUpperCase())?.leads_to ?? null;
    const targetClass = leadsTo ? (({ hs: 'h', ls: 'l', ns: 'n' }) as Record<string, string>)[leadsTo] ?? leadsTo.replace(/^c/, '') : null;
    const mass = wormholeMass(staticName);
    return {
        ...hole,
        wormhole: staticName,
        target_class: (targetClass ?? hole.target_class) as TPendingHole['target_class'],
        ship_size: hole.ship_size ?? (mass ? shipSizeFromJumpMass(mass.maxJump) : null),
    };
}

export function renameChanges(
    store: MapStore,
    system: TMapSolarsystem,
    signatureId: number,
    fromAlias: string,
    toAlias: string,
    isStatic: boolean,
    staticName?: string,
): { label: string; from: string; to: string; keep?: string }[] {
    const meta = store.meta.value;
    if (!meta) return [];
    const hole = system.pending_holes?.find((candidate) => candidate.id === signatureId);
    if (hole) {
        // Patch 18b: the new name shows the hole as it will be: the static's type, class and size.
        const after = staticName ? asStaticHole(system, hole, staticName) : hole;
        return [
            {
                label: 'In this system',
                from: pendingHoleBookmark(store, system, hole, fromAlias),
                to: pendingHoleBookmark(store, system, after, toAlias, isStatic),
                // Keeping the name still marks it static: the bookmark gains the static's details.
                ...(isStatic ? { keep: pendingHoleBookmark(store, system, after, fromAlias, true) } : {}),
            },
        ];
    }

    for (const connection of store.connections.values()) {
        const signature = (connection.signatures ?? []).find((candidate) => candidate.id === signatureId && candidate.map_solarsystem_id === system.id);
        if (!signature) continue;
        const otherId = connection.from_map_solarsystem_id === system.id ? connection.to_map_solarsystem_id : connection.from_map_solarsystem_id;
        const target = store.systems.get(otherId);
        if (!target) return [];
        const farSignature = (connection.signatures ?? []).find((candidate) => candidate.map_solarsystem_id !== system.id) ?? null;
        const forward = (alias: string, flag: boolean): string =>
            buildSignatureBookmark({
                signature: {
                    signature_id: signature.signature_id,
                    ship_size: connection.ship_size,
                    mass_status: connection.mass_status,
                    lifetime: connection.lifetime_status,
                    wormhole: signature.wormhole,
                    signature_type: { target_class: signature.target_class ?? null, signature: holeTypeCode(signature) },
                    is_static: flag,
                    is_wandering: false,
                },
                currentSystem: {
                    alias: system.alias,
                    class: system.solarsystem.class,
                    statics: staticsOf(system),
                    combatHome: Boolean(system.combat_home),
                    combatColor: system.combat_color ?? null,
                },
                connectionTarget: { ...target, alias },
                aliases: chainAliases([...store.systems.values()], system),
                formats: meta,
                detectReturn: true,
            });
        const back = (alias: string): string =>
            formatBookmarkName(
                { alias: system.alias, occupier_alias: system.occupier_alias, solarsystem: system.solarsystem, combat_home: system.combat_home, combat_color: system.combat_color },
                { signatureId: farSignature?.signature_id ?? null },
                meta,
                alias,
                alias,
                target.solarsystem.class,
                target.combat_color ?? null,
                Boolean(target.combat_home),
            );
        return [
            {
                label: 'In this system',
                from: forward(fromAlias, Boolean(signature.is_static)),
                to: forward(toAlias, isStatic),
                ...(isStatic ? { keep: forward(fromAlias, true) } : {}),
            },
            { label: 'On the far side (way back)', from: back(fromAlias), to: back(toAlias), ...(isStatic ? { keep: back(fromAlias) } : {}) },
        ];
    }
    return [];
}

/** Systems already mapped further down a name in the chain ("A21" under "A2"): renaming it is blocked then. */
export function mappedBelow(store: MapStore, system: TMapSolarsystem, alias: string): string[] {
    return aliasesBelow(chainAliases([...store.systems.values()], system), alias, store.meta.value?.bookmark_ignored_alias);
}

/**
 * Patch 14: the forward bookmark of a jumped hole from `system`, if the system it leads to were named `alias`.
 * Patch 39: with `oldName`, the old chain's name is added ("old=A1~1917").
 */
export function linkedForwardBookmark(store: MapStore, system: TMapSolarsystem, targetId: number, alias: string, oldName: string | null = null): string {
    const meta = store.meta.value;
    const target = store.systems.get(targetId);
    if (!meta || !target) return '';
    const connection = [...store.connections.values()].find(
        (candidate) =>
            (candidate.from_map_solarsystem_id === system.id && candidate.to_map_solarsystem_id === targetId) ||
            (candidate.to_map_solarsystem_id === system.id && candidate.from_map_solarsystem_id === targetId),
    );
    const signature = (connection?.signatures ?? []).find((candidate) => candidate.map_solarsystem_id === system.id) ?? null;
    const renamed = alias !== (target.alias ?? '');
    return buildSignatureBookmark({
        signature: {
            // Renamed: the hole takes the new name too (no loop). Otherwise its own number (a loop shows "loop=").
            alias: renamed ? alias : (signature?.alias ?? null),
            signature_id: signature?.signature_id ?? null,
            ship_size: connection?.ship_size ?? null,
            mass_status: connection?.mass_status ?? null,
            lifetime: connection?.lifetime_status ?? 'healthy',
            wormhole: signature?.wormhole ?? null,
            signature_type: signature ? { target_class: signature.target_class ?? null, signature: holeTypeCode(signature) } : null,
            is_static: Boolean(signature?.is_static),
            is_wandering: Boolean(signature?.is_wandering),
        },
        currentSystem: { alias: system.alias, class: system.solarsystem.class, statics: staticsOf(system), combatHome: Boolean(system.combat_home), combatColor: system.combat_color ?? null },
        connectionTarget: { ...target, alias, combat_color: null, combat_home: false, old_aliases: oldName ? [...(target.old_aliases ?? []), oldName] : target.old_aliases },
        aliases: chainAliases([...store.systems.values()], system),
        formats: meta,
        detectReturn: true,
        // Patch 53: one of two holes to the same system.
        parallel: connection ? store.parallelIndex.value.has(connection.id) : false,
    });
}

/** Patch 14: the way back ("*") from `system` to `parent`, with this side's return signature if pasted. */
export function wayBackBookmark(store: MapStore, system: TMapSolarsystem, parent: TMapSolarsystem): string {
    const meta = store.meta.value;
    if (!meta) return '';
    const connection = [...store.connections.values()].find(
        (candidate) =>
            (candidate.from_map_solarsystem_id === system.id && candidate.to_map_solarsystem_id === parent.id) ||
            (candidate.to_map_solarsystem_id === system.id && candidate.from_map_solarsystem_id === parent.id),
    );
    const signature = (connection?.signatures ?? []).find((candidate) => candidate.map_solarsystem_id === system.id) ?? null;
    return formatBookmarkName(
        { alias: parent.alias, occupier_alias: parent.occupier_alias, solarsystem: parent.solarsystem, combat_home: parent.combat_home, combat_color: parent.combat_color },
        {
            signatureId: signature?.signature_id ?? null,
            shipSize: connection?.ship_size ?? null,
            massStatus: connection?.mass_status ?? null,
            lifetime: connection?.lifetime_status ?? 'healthy',
            // Patch 20: the way back's own marker (k / s / w) once its type is known, and "frig".
            classSuffix: wayBackSuffix(signature, connection, system.id, staticNames(parent), staticNames(system)),
            frigate: isFrigateOnly({ wormholeName: holeTypeCode(signature), shipSize: connection?.ship_size ?? null }),
        },
        meta,
        system.alias,
        // Patch 39: through a loop, this system as seen from where the hole leads ("*@A2").
        nameSeenThrough(system, connection),
        system.solarsystem.class,
        system.combat_color ?? null,
        Boolean(system.combat_home),
        // Patch 53: one of two holes to the same system: " -LOOP".
        { parallel: connection ? store.parallelIndex.value.has(connection.id) : false },
    );
}

/**
 * Patch 20 / 37: the marker of the way back: s / w for how the hole spawned (on the far side
 * when we came through it from there), "k" when all we know is that this side is a K162.
 */
function wayBackSuffix(
    signature: { is_static?: boolean | null; is_wandering?: boolean | null; wormhole?: { name?: string | null } | null; type_code?: string | null } | null,
    connection: { signatures?: { map_solarsystem_id: number; is_static?: boolean | null; is_wandering?: boolean | null; wormhole?: { name?: string | null } | null; type_code?: string | null }[] | null } | undefined,
    systemId: number,
    farStatics: readonly string[] | null,
    nearStatics: readonly string[] | null,
): string | null {
    const far = (connection?.signatures ?? []).find((candidate) => candidate.map_solarsystem_id !== systemId) ?? null;
    return (
        returnFlag(
            { is_static: signature?.is_static, is_wandering: signature?.is_wandering, wormholeName: holeTypeCode(signature), staticNames: nearStatics },
            { is_static: far?.is_static, is_wandering: far?.is_wandering, wormholeName: holeTypeCode(far), staticNames: farStatics },
        ) || null
    );
}

/**
 * Patch 21: copy an unjumped hole's bookmark (right-click → Copy bookmark, or a
 * click on its green signature ID). Copying locks the number, so it never shifts
 * under a bookmark saved in game.
 */
export function copyPlaceholderBookmark(store: MapStore, placeholder: TPlaceholder, canEdit: boolean): void {
    const parent = store.systems.get(placeholder.parentId);
    const hole = parent?.pending_holes?.find((candidate) => candidate.id === placeholder.signatureId);
    if (!parent || !hole) return;
    const claim = claimFor(store, parent, hole, placeholder.alias);
    const name = pendingHoleBookmark(store, parent, hole, claim);
    if (!name) return;
    focusedClipboard().writeText(name).catch(() => undefined);
    // Patch 39: changes to this hole in the next 20 s copy its updated name.
    const parentId = parent.id;
    noteHoleCopy(holeKey(placeholder.signatureId), name, () => {
        const now = pendingHole(store, parentId, placeholder.signatureId);
        return now ? pendingHoleBookmark(store, now.system, now.hole, now.hole.alias ?? claim) : '';
    });
    if (canEdit && !hole.alias && claim) {
        updateSignature({ id: placeholder.signatureId } as TSignature, { alias: claim });
    }
    signatureToast.success('Copied bookmark to clipboard', { description: visibleBookmarkName(name) });
}

/**
 * Patch 37: a jumped pipe's near side (the end closer to home, by how the chain was
 * found) and far side, and this pipe's signature on the near side, if pasted.
 */
export function forwardSides(store: MapStore, connection: TMapConnection): { near: TMapSolarsystem; far: TMapSolarsystem; pasted: boolean } | null {
    const a = connection.from_map_solarsystem_id;
    const b = connection.to_map_solarsystem_id;
    const parentOf = store.bandLayout.value?.parentOf;
    const [nearId, farId] = parentOf?.get(a) === b ? [b, a] : [a, b];
    const near = store.systems.get(nearId);
    const far = store.systems.get(farId);
    if (!near || !far) return null;
    const pasted = (connection.signatures ?? []).some((signature) => signature.map_solarsystem_id === nearId && Boolean(signature.signature_id));
    return { near, far, pasted };
}

/** Patch 37: the green type chip on a jumped pipe's pill copies that hole's forward bookmark (its sig on the near side). */
export function copyForwardBookmark(store: MapStore, connection: TMapConnection): void {
    const sides = forwardSides(store, connection);
    if (!sides?.pasted) return;
    const name = linkedForwardBookmark(store, sides.near, sides.far.id, sides.far.alias ?? '');
    if (!name) return;
    focusedClipboard().writeText(name).catch(() => undefined);
    signatureToast.success('Copied bookmark to clipboard', { description: visibleBookmarkName(name) });
}
