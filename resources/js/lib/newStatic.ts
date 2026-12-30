import { orderStatics, staticSlotAliasAt } from '@/lib/alias';
import { classCode } from '@/lib/staticCertainty';

/**
 * 30 Dec (Tsa: "I got rolled out into alpha, kept as a side chain, but now new alpha is named
 * bravo"): the static of a system just went, and somebody jumps a hole nobody scanned from there to
 * the class the static leads to: that's the new static, it takes its name (Alpha) at once.
 */
export const NEW_STATIC_MS = 60 * 60_000;

/** Map system id → when its static was seen leaving. */
const leftAt = new Map<number, number>();

export function noteStaticLeft(systemId: number, at = Date.now()): void {
    leftAt.set(systemId, at);
}

export function staticIsBack(systemId: number): void {
    leftAt.delete(systemId);
}

/** Minutes since its static left, or null when it's there (or left too long ago to say). */
export function minutesWithoutStatic(systemId: number, now = Date.now()): number | null {
    const at = leftAt.get(systemId);
    return at === undefined || now - at > NEW_STATIC_MS ? null : Math.floor((now - at) / 60_000);
}

export function newStaticAlias(input: {
    system: { id: number; alias?: string | null; combat_color?: string | null; combat_home?: boolean | null; solarsystem?: { statics?: { name: string; leads_to: string }[] | null } | null };
    targetClass: string | null | undefined;
    /** Names in use on the map. */
    aliases: readonly (string | null | undefined)[];
    ignoredAlias?: string;
    now?: number;
}): string | null {
    const { system } = input;
    if (system.combat_color || minutesWithoutStatic(system.id, input.now) === null) return null;
    const target = classCode(input.targetClass ?? null);
    const statics = orderStatics(system.solarsystem?.statics ?? []);
    const taken = new Set(input.aliases.map((alias) => (alias ?? '').trim().toUpperCase()));
    for (const [index, entry] of statics.entries()) {
        if (!target || entry.leads_to.toLowerCase() !== target) continue;
        const slot = staticSlotAliasAt(system.alias, index, input.ignoredAlias, Boolean(system.combat_home));
        if (slot && !taken.has(slot.toUpperCase())) return slot;
    }
    return null;
}
