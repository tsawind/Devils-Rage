import { isWormholeClass } from '@/const/solarsystemClasses';
import { aliasTargetKind, customLetter, formatAliasPath, homeCallsign, isCustomName, isIgnoredAlias, splitStamp, STAMP, suggestAlias, TAliasScheme } from '@/lib/alias';
import { connectionFlag } from '@/lib/chainNumbering';
import { combatColorLabel } from '@/lib/combat';
import { TResolvedSolarsystem } from '@/pages/maps';
import { TSignature, TStringedSolarsystemClass } from '@/types/models';
import { k162RangeLabel } from '@/lib/k162';
import { wormholeMass } from '@/lib/wormholeMass';
import { forwardSuffix } from '@/lib/floatingNames';
import { fixedDestination, isTheraClass, specialClassWord, THERA_NAME } from '@/lib/specialSystems';

type BookmarkSolarsystem = Pick<TResolvedSolarsystem, 'class' | 'name'> & {
    region?: { name?: string | null } | null;
    /** Patch 39: a shattered C1–C6 reads "C4shattered". */
    is_shattered?: boolean | null;
};

const KSPACE_BOOKMARK_LABELS: Record<string, string> = { h: 'HS', l: 'LS', n: 'NS' };

/** Compact ship-size labels. Large is the common case and intentionally omitted so the token only surfaces restrictive holes. */
const SHIP_SIZE_LABELS: Record<string, string> = { frigate: 'SM', medium: 'MD', xlarge: 'XM' };

/** Mass labels. Fresh/unknown intentionally resolve to nothing so the token drops out. */
const MASS_STATUS_LABELS: Record<string, string> = { reduced: 'reduced', critical: 'crit' };

/** Lifetime labels. Healthy intentionally resolves to nothing so the token drops out. Kept in the "EOL" vocabulary so it never collides with mass "crit". */
const LIFETIME_LABELS: Record<string, string> = { eol: 'EOL', critical: 'EOL!', imminent: 'CLOSING' };

export type BookmarkSystem = {
    alias?: string | null;
    occupier_alias?: string | null;
    solarsystem: BookmarkSolarsystem;
    /** A combat home: its chain restarts at 1, so its holes back into it are returns. */
    combat_home?: boolean | null;
    /** The combat chain the system belongs to, if any. */
    combat_color?: string | null;
    /** Patch 39: names it was known by before a rename ("old=A1~1917" on bookmarks into it). */
    old_aliases?: readonly string[] | null;
};

/**
 * The normalized connection data a bookmark can reference. Every field is
 * optional: unidentified holes, unknown mass, gate connections and so on simply
 * leave the matching token empty so it drops out of the rendered name. Each call
 * site builds this from whatever signature/connection shape it has on hand.
 */
export type TBookmarkContext = {
    signatureId?: string | null;
    shipSize?: string | null;
    massStatus?: string | null;
    lifetime?: string | null;
    wormholeCode?: string | null;
    /** Appended to `{class}`: "s" static, "w" wandering, "k" K162 (see `connectionFlag`). */
    classSuffix?: string | null;
    /** Patch 20: only frigates fit: " frig" after the class (`·C2·frig`). */
    frigate?: boolean | null;
    /** Patch 20: a grouped K162's classes ("C4/5") stand in for an unknown `{class}`. */
    classRange?: string | null;
};

/** Patch 20: the word added after the class of a frigate-only hole. */
const FRIGATE_MARK = 'frig';

/** Patch 20: whether a hole only lets frigates through (its type, a K162 frigate, or its ship size). */
export function isFrigateOnly(params: { wormholeName?: string | null; shipSize?: string | null; typeExtra?: string | null }): boolean {
    if ((params.typeExtra ?? '').toLowerCase() === 'frigate') return true;
    if (params.shipSize === 'frigate') return true;
    const mass = wormholeMass(params.wormholeName ?? null);
    return Boolean(mass && mass.maxJump <= 5_000_000);
}

/**
 * The placeholder tokens that may appear in a bookmark format template. Kept in
 * sync with the `BookmarkToken` enum on the backend.
 */
export const BOOKMARK_TOKENS = ['alias', 'here', 'hereclass', 'sig', 'class', 'name', 'region', 'occupier', 'size', 'wh', 'mass', 'life', '_'] as const;

/**
 * Stand-in for the `{_}` token while a template renders. Ordinary whitespace is
 * collapsed and trimmed so empty tokens don't leave gaps, but `{_}` is a space
 * the user asked for on purpose (e.g. a leading " 1" so the bookmark sorts to
 * the top in-game), so it is kept out of that cleanup and restored at the end.
 */
export const BOOKMARK_SPACE = '\uE000';

export type TBookmarkToken = (typeof BOOKMARK_TOKENS)[number];

/** Default template for wormhole systems, e.g. "Home ABC C3". */
export const DEFAULT_BOOKMARK_FORMAT_WORMHOLE = '{alias} {sig} {class}';

/** Default template for k-space systems, e.g. "Home HS ABC Jita The Forge". */
export const DEFAULT_BOOKMARK_FORMAT_KSPACE = '{alias} {class} {sig} {name} {region}';

/**
 * Default template for a return (up-chain / home) connection. Patch 39: "  *@A2 KQX C4":
 * the leading spaces and "*" sort the bookmark to the top of the in-game folder, "@" then
 * the name of the system you stand in, as seen from where the hole leads.
 */
export const DEFAULT_BOOKMARK_FORMAT_RETURN = '{_}{_}*@{here} {sig} {hereclass}';

export type TBookmarkFormats = {
    bookmark_format_wormhole?: string | null;
    bookmark_format_kspace?: string | null;
    bookmark_format_return?: string | null;
    bookmark_ignored_alias?: string;
    bookmark_alias_scheme?: TAliasScheme;
};

/**
 * Whether a bookmark naming `destinationAlias` is a return (up-chain / home) bookmark
 * when the connection's other endpoint is aliased `oppositeAlias`. True when the
 * destination is the map's ignored alias (e.g. "HOME"), or when the destination's
 * alias is a prefix of the opposite endpoint's alias — chain aliases extend their
 * parent's alias (see `guessNextAlias`), so an ancestor is always a prefix. A
 * sibling branch (e.g. "B" seen from "AB") is not a prefix and stays forward.
 *
 * `oppositeAlias` is required for either branch: callers that omit it (an
 * unconnected guess, or return detection intentionally turned off) never get the
 * return format, regardless of what the destination is aliased.
 */
export function isReturnBookmark(
    destinationAlias: string | null | undefined,
    oppositeAlias: string | null | undefined,
    ignoredAlias: string | null | undefined,
    scheme?: TAliasScheme,
): boolean {
    const opposite = (oppositeAlias ?? '').trim();
    if (!opposite) return false;

    if (isIgnoredAlias(destinationAlias, ignoredAlias)) return true;

    const destination = (destinationAlias ?? '').trim();
    if (!destination) return false;

    if (opposite.toLowerCase().startsWith(destination.toLowerCase())) return true;

    // 29 Dec: beyond a typed name the chain numbers on from its first letter ("Delta" → D7, "Gas" → G1).
    if (scheme === 'alphabetical' || !isCustomName(destination) || isCustomName(opposite)) return false;
    const [from, to] = [splitStamp(opposite), splitStamp(destination)];
    return from.stamp === to.stamp && from.base.length > 1 && from.base.toUpperCase().startsWith(customLetter(destination));
}

/**
 * Whether a bookmark into a combat home is a return. A combat home's chain
 * restarts at 1 ("1", "12" under home "A1"), so the prefix rule can't see it.
 * When the other system's chain color is known, the hole is a return exactly
 * when that system is in the combat home's chain. Otherwise any aliased
 * neighbour that is not up-chain of the combat home (a prefix of its alias,
 * or the map's home) counts as one of its chain.
 */
export function isCombatHomeReturn(
    destination: { alias?: string | null; combat_home?: boolean | null; combat_color?: string | null },
    oppositeAlias: string | null | undefined,
    ignoredAlias: string | null | undefined,
    oppositeCombatColor?: string | null,
): boolean {
    if (!destination.combat_home) return false;

    const opposite = (oppositeAlias ?? '').trim();
    if (!opposite || isIgnoredAlias(opposite, ignoredAlias)) return false;

    if (oppositeCombatColor !== undefined && destination.combat_color) {
        return oppositeCombatColor === destination.combat_color;
    }

    const destinationAlias = (destination.alias ?? '').trim().toLowerCase();
    return !destinationAlias.startsWith(opposite.toLowerCase());
}

/**
 * Short class label used in connection bookmarks: "C3" for wormhole systems,
 * otherwise "HS" / "LS" / "NS" derived from security.
 */
export function getBookmarkClassString(solarsystem: BookmarkSolarsystem): string {
    // Patch 39: Thera's name already says it (its bookmarks drop the class); other special systems in words.
    if (isTheraClass(solarsystem.class)) return '';
    // C13 is frigate-only: "C13" and the marker after it ("C13k frig").
    if (String(solarsystem.class) === '13') return 'C13';
    const word = specialClassWord(solarsystem.class, { isShattered: solarsystem.is_shattered });
    if (word) return word;
    if (isWormholeClass(solarsystem.class)) return `C${solarsystem.class}`;
    return KSPACE_BOOKMARK_LABELS[solarsystem.class] ?? solarsystem.class.toUpperCase();
}

/**
 * The first three characters of a signature id (e.g. "ABC-123" -> "ABC"), or an
 * empty string when no signature is known.
 */
export function getSignatureIdShort(signatureId: string | null | undefined): string {
    return signatureId ? signatureId.substring(0, 3) : '';
}

/**
 * `{alias}` for a hole: home's holes use their callsign with an extra leading
 * space ("A" → "  Alpha" once the template's own `{_}` is added), chain
 * aliases in groups of three ("A111-102"). Combat chain holes use their full
 * path too ("1112" → "111-2"): the mapper always gives the full name, short
 * numbers are only what scanners type by hand in game.
 */
function aliasTokenValue(alias: string | null | undefined, useCallsigns: boolean): string {
    if (!useCallsigns) return alias ?? '';
    // Patch 35: a stamped old chain keeps its stamp ("Alpha~1958", "A111-102~1958").
    const { base, stamp } = splitStamp(alias);
    if (stamp) return `${homeCallsign(base) ?? formatAliasPath(base)}${STAMP}${stamp}`;
    const callsign = homeCallsign(alias);
    // Patch 39: Thera is named like a callsign ("  Thera AUX").
    if (!callsign && (alias ?? '').trim() === THERA_NAME) return `${BOOKMARK_SPACE}${THERA_NAME}`;
    return callsign ? `${BOOKMARK_SPACE}${callsign}` : formatAliasPath(alias);
}

/** `{here}`: a system directly off home is named by its callsign ("A" → "Alpha"), others by their full path ("111-2"). */
function hereTokenValue(alias: string | null | undefined, useCallsigns: boolean): string {
    if (!useCallsigns) return alias ?? '';
    const { base, stamp } = splitStamp(alias);
    if (stamp) return `${homeCallsign(base) ?? formatAliasPath(base)}${STAMP}${stamp}`;
    return homeCallsign(alias) ?? formatAliasPath(alias);
}

/** The combat chain a system is a member of (its color), or null for the main chain and for a combat home itself. */
export function memberChainColor(system: { combat_color?: string | null; combat_home?: boolean | null }): string | null {
    return system.combat_color && !system.combat_home ? system.combat_color : null;
}

/** Remove the first leading space: combat forward bookmarks start right at the name ("111-0 MVD HSs"). */
function dropFirstLeadingSpace(name: string): string {
    return name.startsWith(' ') ? name.slice(1) : name;
}

/**
 * Resolve the value for every bookmark token for a given system and the
 * connection signature. Tokens with no value resolve to an empty string and are
 * dropped when the template renders. Mass and lifetime deliberately stay empty
 * while the hole is fresh/healthy, so they only surface once it degrades.
 */
export function getBookmarkTokenValues(
    system: BookmarkSystem,
    context: TBookmarkContext,
    hereAlias?: string | null,
    hereClass?: TStringedSolarsystemClass | null,
    useCallsigns = true,
): Record<TBookmarkToken, string> {
    return {
        alias: aliasTokenValue(system.alias, useCallsigns),
        here: hereTokenValue(hereAlias, useCallsigns),
        hereclass: hereClass ? getBookmarkClassString({ class: hereClass, name: '' }) : '',
        sig: getSignatureIdShort(context.signatureId),
        class: isTheraClass(system.solarsystem.class) ? '' : `${getBookmarkClassString(system.solarsystem)}${context.classSuffix ?? ''}${context.frigate || String(system.solarsystem.class) === '13' ? ` ${FRIGATE_MARK}` : ''}`,
        name: system.solarsystem.name,
        region: system.solarsystem.region?.name ?? '',
        occupier: system.occupier_alias ?? '',
        size: context.shipSize ? (SHIP_SIZE_LABELS[context.shipSize] ?? '') : '',
        wh: context.wormholeCode ?? '',
        mass: context.massStatus ? (MASS_STATUS_LABELS[context.massStatus] ?? '') : '',
        life: context.lifetime ? (LIFETIME_LABELS[context.lifetime] ?? '') : '',
        _: BOOKMARK_SPACE,
    };
}

/**
 * Substitute `{token}` placeholders in a template, dropping tokens that resolve
 * to an empty value and collapsing the whitespace they leave behind. Unknown
 * placeholders are left untouched.
 */
export function renderBookmarkTemplate(template: string, values: Record<TBookmarkToken, string>): string {
    const rendered = template
        .replace(/\{(\w+)\}/g, (match, token: string) => (token in values ? values[token as TBookmarkToken] : match))
        .replace(/\s+/g, ' ')
        .trim();

    // Nothing but explicit spaces left means every real token was empty.
    if (rendered.split(BOOKMARK_SPACE).join('').trim() === '') return '';

    return rendered.split(BOOKMARK_SPACE).join(' ');
}

/**
 * A bookmark name for display: leading spaces become "·" so they are visible
 * (web pages don't show leading whitespace). Never use this for the clipboard.
 */
export function visibleBookmarkName(name: string): string {
    return name.replace(/^ +/, (spaces) => '·'.repeat(spaces.length));
}

/**
 * Build the connection bookmark name for a system using the map's configured
 * templates (falling back to the defaults). `context` carries the connection
 * data the template can reference (signature id, size, mass, lifetime, code).
 *
 * `oppositeAlias` is the alias of the connection's other endpoint. When given, and
 * `system` names the up-chain / return side of the connection (see
 * `isReturnBookmark`), the return template replaces the wormhole/k-space choice.
 * Omitting it (the default for existing callers) never selects the return format.
 *
 * `hereAlias` fills the `{here}` token: the alias of the system the bookmark is
 * saved in (the system you are standing in). It defaults to `oppositeAlias`,
 * which is the other endpoint of the connection, i.e. where you stand.
 * `hereClass` fills `{hereclass}`: the class of that same system (e.g. "C6").
 * `oppositeCombatColor` is the combat chain of the system you stand in (null
 * for none; leave it out when unknown), used to spot returns into a combat home.
 * `oppositeCombatHome` says the system you stand in is itself a combat home
 * (it sits in the main chain too, so its way back up is a main-chain return).
 *
 * Combat chains (patch 12):
 * - a way back inside a combat chain carries the chain color right after the
 *   name, no space: "  * 111Red QXP C2";
 * - a forward bookmark into a combat chain system drops its first leading
 *   space: "111-0 MVD HSs";
 * - a bookmark into another chain's system (a loop) adds that chain's color:
 *   "111-2Red", and is never a return by the prefix rule (chains number on
 *   their own, so "1" is not up-chain of another chain's "12").
 */
export function formatBookmarkName(
    system: BookmarkSystem,
    context: TBookmarkContext,
    formats?: TBookmarkFormats | null,
    oppositeAlias?: string | null,
    hereAlias: string | null | undefined = oppositeAlias,
    hereClass?: TStringedSolarsystemClass | null,
    oppositeCombatColor?: string | null,
    oppositeCombatHome?: boolean | null,
    /** Patch 39: added to a forward bookmark into a system with another name ("loop=A2", "old=A1~1917"). */
    /** Patch 53: `parallel`: one of two or more holes between the same two systems: " -LOOP" at the end. */
    extras: { forwardSuffix?: string | null; parallel?: boolean } = {},
): string {
    const name = formatBookmarkNameInner(system, context, formats, oppositeAlias, hereAlias, hereClass, oppositeCombatColor, oppositeCombatHome, extras);
    return name && extras.parallel ? `${name} ${LOOP_TAG}` : name;
}

/** Patch 53: the end of a bookmark through one of two holes between the same two systems. */
export const LOOP_TAG = '-LOOP';

function formatBookmarkNameInner(
    system: BookmarkSystem,
    context: TBookmarkContext,
    formats: TBookmarkFormats | null | undefined,
    oppositeAlias: string | null | undefined,
    hereAlias: string | null | undefined,
    hereClass: TStringedSolarsystemClass | null | undefined,
    oppositeCombatColor: string | null | undefined,
    oppositeCombatHome: boolean | null | undefined,
    extras: { forwardSuffix?: string | null },
): string {
    const ignoredAlias = formats?.bookmark_ignored_alias;
    const hereKnown = oppositeCombatColor !== undefined;
    // The chain each side numbers in: a combat member's color, or null for the main chain (combat homes included).
    const hereChain = hereKnown && oppositeCombatColor && !oppositeCombatHome ? oppositeCombatColor : null;
    const destinationChain = memberChainColor(system);
    const sameChain = !hereKnown || hereChain === destinationChain;

    const prefixReturn = sameChain
        ? isReturnBookmark(system.alias, oppositeAlias, ignoredAlias, formats?.bookmark_alias_scheme)
        : isIgnoredAlias(system.alias, ignoredAlias) && Boolean((oppositeAlias ?? '').trim());
    const isReturn = prefixReturn || isCombatHomeReturn(system, oppositeAlias, ignoredAlias, oppositeCombatColor);

    const template = isReturn
        ? formats?.bookmark_format_return || DEFAULT_BOOKMARK_FORMAT_RETURN
        : isWormholeClass(system.solarsystem.class)
          ? formats?.bookmark_format_wormhole || DEFAULT_BOOKMARK_FORMAT_WORMHOLE
          : formats?.bookmark_format_kspace || DEFAULT_BOOKMARK_FORMAT_KSPACE;

    const useCallsigns = formats?.bookmark_alias_scheme !== 'alphabetical';
    const values = getBookmarkTokenValues(system, context, hereAlias, hereClass, useCallsigns);

    if (isReturn) {
        // Patch 20: the way back carries its hole's marker too ("C4k", "C5s"), plus "frig".
        if (values.hereclass) values.hereclass = `${values.hereclass}${context.classSuffix ?? ''}${context.frigate || String(hereClass) === '13' ? ` ${FRIGATE_MARK}` : ''}`;
        // A way back inside a combat chain: both ends in the same chain (the combat home counts for its own chain).
        const color = hereChain && system.combat_color === hereChain ? combatColorLabel(hereChain) : null;
        if (color && useCallsigns) {
            if (values.here) values.here = `${values.here}${color}`;
            if (values.alias) values.alias = `${values.alias}${color}`;
        }
        return renderBookmarkTemplate(template, values);
    }

    const withSuffix = (name: string): string => (name && extras.forwardSuffix ? `${name} ${extras.forwardSuffix}` : name);
    if (!destinationChain) return withSuffix(renderBookmarkTemplate(template, values));

    // Into another chain's system (a loop): name it with that chain's color.
    const hereColor = hereKnown ? (oppositeCombatColor ?? null) : destinationChain;
    if (useCallsigns && values.alias && hereColor !== destinationChain) {
        values.alias = `${values.alias}${combatColorLabel(destinationChain) ?? ''}`;
    }
    return withSuffix(dropFirstLeadingSpace(renderBookmarkTemplate(template, values)));
}

/**
 * `target_class` is "known" when the signature has been identified to a real
 * destination class; `null`/`unknown` (K162, unset type) leaves it unknown.
 */
/** "c6" → "6", "hs" → "h", "ls" → "l", "ns" → "n". */
export function classFromLeadsTo(leadsTo: string | null | undefined): TStringedSolarsystemClass | null {
    const code = (leadsTo ?? '').trim().toLowerCase();
    const wormhole = /^c(\d+)$/.exec(code);
    if (wormhole) return wormhole[1] as TStringedSolarsystemClass;
    const kspace: Record<string, string> = { hs: 'h', ls: 'l', ns: 'n' };
    return (kspace[code] as TStringedSolarsystemClass | undefined) ?? null;
}

/**
 * Patch 37: a hole marked static (or typed as one of the system's statics) without its own
 * class yet leads where that static leads (a single static, or all statics to one class).
 */
function staticTargetClass(
    signature: { is_static?: boolean | null; wormhole?: { name?: string | null } | null },
    statics: readonly { name: string; leads_to?: string | null }[] | null | undefined,
): TStringedSolarsystemClass | null {
    if (!statics?.length) return null;
    const name = (signature.wormhole?.name ?? '').trim().toUpperCase();
    const typed = statics.find((hole) => hole.name.trim().toUpperCase() === name);
    if (typed) return classFromLeadsTo(typed.leads_to);
    if (!signature.is_static) return null;
    const classes = [...new Set(statics.map((hole) => classFromLeadsTo(hole.leads_to)))];
    return classes.length === 1 ? classes[0] : null;
}

function knownTargetClass(targetClass: string | null | undefined): TStringedSolarsystemClass | null {
    if (!targetClass || targetClass === 'unknown') return null;
    return targetClass as TStringedSolarsystemClass;
}

/**
 * Build the destination bookmark for a WH signature row.
 *
 * When the signature already has a connection (`connectionTarget`), the real
 * destination system is used, exactly like the connection context menu's
 * target bookmark — falling back to the guessed alias only when the target
 * itself doesn't carry one yet.
 *
 * The guess follows the same eligibility rule as the tracking suggestion
 * (`suggestAlias`): the destination is only aliased when it is a wormhole, or
 * when the current system is part of the chain (a wormhole or already
 * aliased). A k-space destination reached from an unaliased k-space system
 * leaves the alias token blank instead of inventing a top-level alias.
 *
 * With no connection, the destination is unknown, so only the guessed alias
 * and the signature-level tokens (sig/size/mass/life/wh) are known; the
 * name/region/occupier tokens and an unidentified class stay blank rather than
 * rendering "UNKNOWN".
 *
 * Two unscanned signatures in the same system will suggest the same next
 * alias, since the guess only sees committed aliases on the map — an
 * uncommitted suggestion on another row is invisible here. This mirrors the
 * existing tracking-suggestion behaviour and is not solved here.
 *
 * `detectReturn` is an explicit opt-in (default `false`): when `true`, a
 * connected target that is up-chain / the ignored (home) alias renders with the
 * return template instead of the forward wormhole/k-space one. It only applies to
 * the connected branch — a guessed alias always extends the current system's
 * prefix, so it can never itself be a return.
 */
export function buildSignatureBookmark(params: {
    signature: Pick<TSignature, 'signature_id' | 'ship_size' | 'mass_status' | 'lifetime'> & {
        /** Patch 39: the hole's own number (a loop's floating name when it differs from where it leads). */
        alias?: string | null;
        wormhole?: { name?: string | null } | null;
        signature_type?: { target_class?: string | null; extra?: string | null; signature?: string | null } | null;
        is_static?: boolean | null;
        is_wandering?: boolean | null;
    };
    currentSystem: {
        alias?: string | null;
        class?: TStringedSolarsystemClass | null;
        combatHome?: boolean;
        combatColor?: string | null;
        /** Patch 37: the system's statics, for the class of a static whose type isn't set yet. */
        statics?: readonly { name: string; leads_to?: string | null }[] | null;
    };
    connectionTarget?: BookmarkSystem | null;
    aliases: string[];
    formats: TBookmarkFormats & { bookmark_alias_scheme?: TAliasScheme };
    detectReturn?: boolean;
    /** The alias reserved for this signature by `planSignatureAliases`; wins over a fresh guess when unconnected. */
    plannedAlias?: string | null;
    /** Patch 39: `{here}` of a way back: this system's name as seen from where the hole leads (`nameSeenThrough`). */
    hereName?: string | null;
    /** Patch 53: one of two or more holes between the same two systems (" -LOOP"). */
    parallel?: boolean;
}): string {
    const { signature, currentSystem, connectionTarget, aliases, formats, detectReturn = false, plannedAlias } = params;
    const hereName = params.hereName !== undefined ? params.hereName : currentSystem.alias;

    // 29 Dec: a few special types (J377 to Turnur, the Pochven ones) have no wormhole data, only their type.
    const typeName = signature.wormhole?.name ?? signature.signature_type?.signature ?? null;
    const context: TBookmarkContext = {
        signatureId: signature.signature_id,
        shipSize: signature.ship_size,
        massStatus: signature.mass_status,
        lifetime: signature.lifetime,
        wormholeCode: typeName,
        classSuffix: connectionFlag({
            is_static: signature.is_static,
            is_wandering: signature.is_wandering,
            wormholeName: typeName,
            staticNames: currentSystem.statics?.map((s) => s.name) ?? null,
        }),
        frigate: isFrigateOnly({ wormholeName: typeName, shipSize: signature.ship_size, typeExtra: signature.signature_type?.extra }),
        classRange: k162RangeLabel(
            signature.signature_type ? { id: 0, signature: signature.signature_type.signature ?? signature.wormhole?.name ?? null, extra: signature.signature_type.extra, target_class: signature.signature_type.target_class } : null,
        ),
    };

    if (connectionTarget) {
        const targetIsWormhole = isWormholeClass(connectionTarget.solarsystem.class);
        // Patch 39: a loop / an old chain: the main name, plus "loop=" / "old=" the other one.
        const named = connectionTarget.alias
            ? forwardSuffix({ mainName: connectionTarget.alias, holeName: signature.alias, oldAliases: connectionTarget.old_aliases, scheme: formats.bookmark_alias_scheme })
            : { name: null, suffix: null };
        const system: BookmarkSystem = connectionTarget.alias
            ? { ...connectionTarget, alias: named.name ?? connectionTarget.alias }
            : {
                  ...connectionTarget,
                  alias: suggestAlias({
                      parentAlias: currentSystem.alias,
                      targetIsWormhole,
                      originIsWormhole: isWormholeClass(currentSystem.class),
                      aliases,
                      scheme: formats.bookmark_alias_scheme,
                      targetKind: aliasTargetKind(targetIsWormhole, connectionTarget.solarsystem.class),
                      ignoredAlias: formats.bookmark_ignored_alias,
                      combatHome: currentSystem.combatHome,
                      targetClass: connectionTarget.solarsystem.class,
                  }),
              };

        return formatBookmarkName(
            system,
            context,
            formats,
            detectReturn ? currentSystem.alias : undefined,
            hereName,
            currentSystem.class,
            currentSystem.combatColor ?? null,
            currentSystem.combatHome ?? false,
            { forwardSuffix: named.suffix, parallel: params.parallel },
        );
    }

    const knownClass = knownTargetClass(signature.signature_type?.target_class) ?? staticTargetClass(signature, currentSystem.statics);
    const isTargetWormhole = !knownClass || isWormholeClass(knownClass);

    const useCallsigns = formats.bookmark_alias_scheme !== 'alphabetical';
    const values: Record<TBookmarkToken, string> = {
        alias: aliasTokenValue(
            plannedAlias ??
                suggestAlias({
                    parentAlias: currentSystem.alias,
                    targetIsWormhole: isTargetWormhole,
                    originIsWormhole: isWormholeClass(currentSystem.class),
                    aliases,
                    scheme: formats.bookmark_alias_scheme,
                    targetKind: aliasTargetKind(isTargetWormhole, knownClass),
                    ignoredAlias: formats.bookmark_ignored_alias,
                    combatHome: currentSystem.combatHome,
                    targetClass: knownClass,
                }),
            useCallsigns,
        ),
        here: hereTokenValue(hereName, useCallsigns),
        hereclass: currentSystem.class ? getBookmarkClassString({ class: currentSystem.class, name: '' }) : '',
        sig: getSignatureIdShort(context.signatureId),
        class: isTheraClass(knownClass) ? '' : `${knownClass ? getBookmarkClassString({ class: knownClass, name: '' }) : (context.classRange ?? '')}${context.classSuffix ?? ''}${context.frigate || String(knownClass) === '13' ? ` ${FRIGATE_MARK}` : ''}`,
        name: fixedDestination(signature.signature_type) ?? '',
        region: '',
        occupier: '',
        size: context.shipSize ? (SHIP_SIZE_LABELS[context.shipSize] ?? '') : '',
        wh: context.wormholeCode ?? '',
        mass: context.massStatus ? (MASS_STATUS_LABELS[context.massStatus] ?? '') : '',
        life: context.lifetime ? (LIFETIME_LABELS[context.lifetime] ?? '') : '',
        _: BOOKMARK_SPACE,
    };

    const template = isTargetWormhole
        ? formats.bookmark_format_wormhole || DEFAULT_BOOKMARK_FORMAT_WORMHOLE
        : formats.bookmark_format_kspace || DEFAULT_BOOKMARK_FORMAT_KSPACE;

    const name = renderBookmarkTemplate(template, values);
    // Holes found from a combat chain system (or its home) are chain members: no leading space.
    return currentSystem.combatColor ? dropFirstLeadingSpace(name) : name;
}
