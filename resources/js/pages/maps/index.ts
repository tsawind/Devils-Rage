import type { TRageRoll } from '@/lib/rageRoll';
import { TLayout } from '@/composables/useLayout';
import { TAliasScheme } from '@/lib/alias';
import { TEveScoutConnection } from '@/types/eve-scout';
import { TMapConfig } from '@/types/map';
import {
    TAudit,
    TCharacter,
    TConnectionType,
    TKillmail,
    TLifetimeStatus,
    TMapRouteSolarsystem,
    TMapSolarsystemStatus,
    TMapUserSetting,
    TMassStatus,
    TShipHistory,
    TShipSize,
    TSignature,
    TSolarsystemType,
    TStringedSolarsystemClass,
    TThreatAnalysis,
    TThreatLevel,
    TWormholeEffectName,
} from '@/types/models';
import type { TStaticSolarsystem } from '@/types/static-data';

export type TShortestPath = {
    from_solarsystem_id: number;
    to_solarsystem_id: number;
    from_solarsystem: TSolarsystem;
    to_solarsystem: TSolarsystem;
    route: TSolarsystem[];
    jumps: number;
};

export type TClosestSystem = {
    solarsystem: TSolarsystem;
    jumps: number;
    cost: number;
};

export type TClosestSystems = {
    results: TClosestSystem[] | null;
    from_system: TSolarsystem;
    condition: string;
    limit: number;
};

export type TMapNavigation = {
    destinations: TMapRouteSolarsystem[];
};

export type TShowMapProps = {
    map: TServerMap;
    config: TMapConfig;
    selected_map_solarsystem: TSelectedMapSolarsystem | null;
    map_killmails?: TKillmail[];
    map_characters: TCharacter[] | null;
    map_navigation?: TMapNavigation;
    ship_history?: TShipHistory[] | null;
    permission: 'viewer' | 'member' | 'manager' | null;
    active_character_has_access: boolean;
    layout: TLayout;
    map_user_settings: TMapUserSetting;
    ignored_systems: number[];
    tracking_origin?: TSelectedMapSolarsystem | null;
    tracking_target?: TTrackingTarget | null;
    eve_scout_connections?: TEveScoutConnection[];
    threat_analysis?: TThreatAnalysis | null;
    map_skyhooks?: TRaidableSkyhook[];
};

export type TRaidableSkyhook = {
    planet_id: number;
    solarsystem_id: number;
    planet_name: string | null;
    planet_type: 'lava' | 'ice' | 'other' | null;
    theft_vulnerability_start: string;
    theft_vulnerability_end: string;
};

export type TTrackingTarget = {
    solarsystem_id: number;
};

export type TMapSolarsystemBase = {
    id: number;
    map_id: number;
    solarsystem_id: number;
    alias: string | null;
    status: TMapSolarsystemStatus;
    occupier_alias: string | null;
    /** Patch 43: whose home the system is (pings when it's connected). */
    home_of?: string | null;
    notes: string | null;
    position: {
        x: number;
        y: number;
    } | null;
    pinned: boolean;
    signatures_count: number;
    wormhole_signatures_count: number;
    map_connections_count: number;
    uncategorized_signatures_count: number;
    threat_level?: TThreatLevel | null;
    signatures?: TSignature[] | null;
    /** Combat mode: the chain this system belongs to ("red", "blue", …). */
    combat_color?: string | null;
    /** Combat mode: the system a combat chain was started from. */
    combat_home?: boolean;
    /** Combat mode: someone is working this combat home's chain right now (it pulses). */
    combat_active?: boolean;
    /** Combat mode: when this combat home's chain was started (lane order, patch 12). */
    combat_started_at?: string | null;
    /** Kept when its chain was cleared: the chain it came from ("was Red", patch 12). */
    combat_previous_color?: string | null;
    /** Patch 14: converted during cleanup, way back ("*") not re-bookmarked yet. */
    cleanup_return_pending?: boolean;
    /** Patch 39: names the system was known by before a rename ("was A1~1917"). */
    old_aliases?: string[] | null;
    /** Patch 39: someone kept an old chain's name ("Keep old"): no rename rows. */
    name_kept?: boolean;
    /** Patch 39: the highest hole number the system ever handed out (numbers only count up). */
    hole_slot_high?: string | null;
    /** Combat homes: who is working the chain (names). */
    combat_workers?: string[];
    /** Wormhole signatures nobody has jumped yet: placeholder systems on the map (patch 12). */
    pending_holes?: TPendingHole[];
    /** When a scan was last pasted here (ISO), for greying out dead ends. */
    scanned_at?: string | null;
    /** 31 Dec: drifters on a D-scan of it lately; missed_at: a later scan didn't show them. */
    drifters?: { count: number; at: string; missed_at: string | null } | null;
};

/** An unjumped wormhole signature, drawn as a placeholder system (patch 12). */
export type TPendingHole = {
    id: number;
    signature_id: string | null;
    alias: string | null;
    is_static: boolean;
    is_wandering: boolean;
    /** 7 Dec: scanning difficulty level (1-5), seen while scanning it. */
    scan_level?: number | null;
    target_class: TStringedSolarsystemClass | null;
    wormhole: string | null;
    /** Patch 20: the exact signature type (grouped K162s, K162 frigate). */
    signature_type_id?: number | null;
    /** Patch 13: shown on the striped pipe. */
    mass_status?: TMassStatus | null;
    lifetime?: TLifetimeStatus | null;
    /** Patch 14: for the bookmark name (same as the signature list's). */
    ship_size?: TShipSize | null;
    /** Patch 13: armed as someone's next jump. */
    armed_by_user_id?: number | null;
    armed_by_name?: string | null;
    armed_claimed?: boolean;
    /** Patch 37: the details box and the 4 h purple "?". */
    created_at?: string | null;
    created_by_name?: string | null;
    type_set_by_name?: string | null;
    type_set_at?: string | null;
    lifetime_updated_at?: string | null;
    eol_since?: string | null;
    critical_since?: string | null;
    imminent_since?: string | null;
    checked_at?: string | null;
    checked_by_name?: string | null;
    checked_note?: string | null;
    /** Patch 45: watched before anyone jumped it (its pipe is watched when it's jumped). */
    mass_watched_at?: string | null;
    mass_watched_by_name?: string | null;
};

export type TMapSolarsystem = TMapSolarsystemBase & {
    solarsystem: TResolvedSolarsystem;
};

export type TServerMapSolarsystem = TMapSolarsystemBase & {
    solarsystem?: TResolvedSolarsystem | null;
};

export type TMap = {
    id: number;
    name: string;
    slug: string;
    home_solarsystem_id: number | null;
    rally_solarsystem_id: number | null;
    /** Patch 35: the rage roll in progress, if any. */
    rage_roll?: TRageRoll | null;
    layout: 'manual' | 'tree';
    allow_layout_override: boolean;
    constant_width_enabled: boolean;
    bookmark_format_wormhole: string;
    bookmark_format_kspace: string;
    bookmark_format_return: string;
    bookmark_alias_scheme: TAliasScheme;
    bookmark_ignored_alias: string;
    map_solarsystems: TMapSolarsystem[];
    map_connections: TMapConnection[];
};

export type TServerMap = Omit<TMap, 'map_solarsystems'> & {
    map_solarsystems: TServerMapSolarsystem[];
};

export type TSolarsystem = {
    id: number;
    name: string;
    region_id: number;
    constellation_id: number;
    class: TStringedSolarsystemClass;
    security: number;
    type: TSolarsystemType;
    region: TRegion;
    constellation?: TTailoredConstellation;
    sovereignty: TSovereignty | null;
    statics: TStatic[] | null;
    effect: TEffect | null;
    /** Present and true for shattered wormhole systems. */
    is_shattered?: boolean;
    connection_type?: 'stargate' | 'wormhole' | 'evescout' | null;
};

export type TResolvedSolarsystem = TStaticSolarsystem | TSolarsystem;

export type TRegion = {
    id: number;
    name: string;
};

export type TSovereignty = {
    id: number;
    alliance: TAlliance | null;
    corporation: TCorporation | null;
    faction: TFaction | null;
};

export type TAlliance = {
    id: number;
    name: string;
    ticker: string;
};

export type TCorporation = {
    id: number;
    name: string;
    ticker: string;
};

export type TFaction = {
    id: number;
    name: string;
};

export type TStatic = {
    id: number;
    leads_to: string;
    name: string;
    maximum_lifetime: number;
    maximum_jump_mass: number;
    total_mass: number;
    signature_strength: number | null;
};

export type TEffect = {
    name: TWormholeEffectName;
    effects: TWormholeEffect[];
};

export type TWormholeEffect = {
    id: number;
    name: string;
    type: 'Buff' | 'Debuff';
    strength: string;
};

export type TMapConnection = {
    id: number;
    from_map_solarsystem_id: number;
    to_map_solarsystem_id: number;
    type: TConnectionType;
    preserve_mass: boolean;
    mass_status: TMassStatus;
    lifetime_status: TLifetimeStatus;
    lifetime_status_updated_at: string | null;
    /** Patch 37: first marked End of life / Critical (the latest collapse time counts from these). */
    eol_since?: string | null;
    critical_since?: string | null;
    imminent_since?: string | null;
    signatures: TTailoredSignature[] | null;
    ship_size: TShipSize | null;
    jumps_mass_sum: number;
    /** Patch 32: jumps logged since the mass status was last set (the ones that count against its band). */
    jumps_mass_since_status?: number;
    mass_status_updated_at?: string | null;
    /** Patch 37: someone last picked a type / mass / life status or pressed ✓ Checked in game. */
    checked_at?: string | null;
    checked_by_name?: string | null;
    /** How they looked: "checked", "marked Reduced", "set the type", … */
    checked_note?: string | null;
    /** Who set the mass status (null: the jump log or unknown). */
    mass_status_set_by_name?: string | null;
    /** Patch 37: an old chain's pipe that came back with a reconnect, drawn faded until someone jumps, marks or checks it. */
    from_memory?: boolean;
    /** Patch 33: the jump log set this status (not a person). */
    mass_status_from_log?: boolean;
    /** Patch 33: the log says more went through than the hole can hold. */
    should_have_rolled?: boolean;
    jumps_count: number;
    jumps?: TConnectionJump[];
    /** Patch 37: someone is "⚖ Adding mass…" on this hole (everyone on the map sees it). */
    mass_session?: { id: number; by: string | null; goal: string } | null;
    /** Patch 37: 👁 watched from new: every jump through it is logged. */
    mass_watched_at?: string | null;
    mass_watched_by_name?: string | null;
    /** Patch 39: the watch banner is open (else a small Fresh chip). */
    mass_watch_open?: boolean;
    /** Patch 39: the last click in the watch banner ("still on it?" after 30 min without one). */
    mass_watch_touched_at?: string | null;
    /** Patch 39: jumps logged since it was marked fresh / watched (old: no longer sent). */
    jumps_mass_since_watch?: number;
    /** Patch 40c: "every jump logged" on since then (the watcher's switch): only jumps since count. */
    mass_counting_since?: string | null;
    /** Patch 52: the hole size a mass session pinned down (left = size − every logged jump); low null: only the top. */
    kept_size_low?: number | null;
    kept_size_high?: number | null;
    kept_size_from?: 'session' | 'kept' | null;
    kept_size_at?: string | null;
    /** Patch 52: "Keep the range" over a mark that didn't fit it. */
    kept_ack_at?: string | null;
    jumps_mass_since_counting?: number;
    created_at: string;
    updated_at: string;
};

export type TConnectionJump = {
    id: number;
    character_id: number | null;
    character_name: string | null;
    ship_type_id: number | null;
    ship_type_name: string | null;
    ship_name: string | null;
    mass: number;
    is_manual: boolean;
    /** Patch 37: logged while the pilot's JUMPING HOT switch was on. */
    is_hot?: boolean;
    /** Patch 37: logged with the 🧵 thread switch on (entanglers). */
    is_thread?: boolean;
    from_solarsystem_id: number;
    to_solarsystem_id: number;
    created_at: string;
};

export type TWormhole = {
    id: number;
    name: string;
    total_mass: number;
    maximum_jump_mass: number;
    maximum_lifetime: number;
    leads_to: string;
    signature_strength: number | null;
};

export type TTailoredSignature = {
    id: number;
    signature_id: string;
    map_solarsystem_id: number;
    target_class: TStringedSolarsystemClass | null;
    extra: string | null;
    wormhole: TWormhole | null;
    signature_category: TSignatureCategory | null;
    signature_type: TSignatureType | null;
    /** 29 Dec: the type's code ("J377"), also for the few types without wormhole data. */
    type_code?: string | null;
    raw_type_name: string;
    created_at: string;
    updated_at: string;
    lifetime_status: TLifetimeStatus | null;
    lifetime_status_updated_at: string | null;
    mass_status: TMassStatus | null;
    map_connection_id: number | null;
    alias?: string | null;
    is_static?: boolean;
    is_wandering?: boolean;
    /** Patch 37: who pasted or added it, and who set its type. */
    created_by_name?: string | null;
    type_set_by_name?: string | null;
    type_set_at?: string | null;
};

export type TSelectedMapSolarsystemBase = Omit<TMapSolarsystemBase, 'signatures'> & {
    notes: string | null;
    signatures: TSignature[];
    audits: TAudit[];
    /** Patch 58b: the system's structures in short, for the Notes panel. */
    intel_structures?: TIntelStructureBrief[];
    map_connections: TMapConnection[];
};

export type TSelectedMapSolarsystem = TSelectedMapSolarsystemBase & {
    solarsystem?: TResolvedSolarsystem | null;
};

export type TResolvedSelectedMapSolarsystem = TSelectedMapSolarsystemBase & {
    solarsystem: TResolvedSolarsystem;
};

export type TResolvedMapRouteSolarsystem = Omit<TMapRouteSolarsystem, 'solarsystem'> & {
    solarsystem: TResolvedSolarsystem;
};

export type TResolvedMapNavigation = {
    destinations: TResolvedMapRouteSolarsystem[];
};

export type TSelectedMapSolarsystemStatic = {
    id: number;
    leads_to: string;
    name: string;
    maximum_lifetime: number;
    maximum_jump_mass: number;
    total_mass: number;
    signature_strength: number | null;
};

export type TTailoredConstellation = {
    id: number;
    name: string;
};

export type TSignatureCategory = {
    id: number;
    name: string;
};

export type TSignatureType = {
    id: number;
    name: string;
};

export type TMapSummary = {
    id: number;
    name: string;
    slug: string;
    layout: 'manual' | 'tree';
    allow_layout_override: boolean;
    constant_width_enabled: boolean;
    bookmark_format_wormhole: string;
    bookmark_format_kspace: string;
    bookmark_format_return: string;
    bookmark_alias_scheme: TAliasScheme;
    bookmark_ignored_alias: string;
    is_public: boolean;
    role: 'viewer' | 'member' | 'manager' | 'owner' | null;
    map_solarsystems_count: number;
    map_connections_count: number;
    map_user_setting: TMapUserSetting;
};

export type TMapInfo = {
    id: number;
    name: string;
    slug: string;
    map_user_settin: TMapUserSetting;
    owner: {
        id: number;
        name: string;
    };
};

/** Patch 58b: one structure in the Notes panel's short list. */
export type TIntelStructureBrief = {
    id: number;
    kind: string;
    name: string | null;
    owner: string | null;
    state: string;
    timer_at: string | null;
    seen_at: string;
};
