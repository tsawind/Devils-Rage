import type { TVisitor } from '@/lib/watchBoard';
import { ref } from 'vue';

/**
 * 29 Dec (Tsa: "clicking on that activation shouldn't bring up the live stream, it should be a
 * smart package about what happened"): the card of one jump a camera saw. One at a time.
 */
export type TJumpCard = { eventId: number; x: number; y: number };
export const jumpCard = ref<TJumpCard | null>(null);

export function openJumpCard(eventId: number, x: number, y: number): void {
    jumpCard.value = jumpCard.value?.eventId === eventId ? null : { eventId, x, y };
}

export function closeJumpCard(): void {
    jumpCard.value = null;
}

/** Two cameras on one hole note the same jump this close together. */
const SAME_JUMP_MS = 12_000;

/** The visitors this jump may have been: last seen at one end of the hole, with this jump after it. */
export function suspectsFor(happenedAt: string, ends: readonly number[], visitors: readonly TVisitor[]): TVisitor[] {
    const at = Date.parse(happenedAt);
    return visitors.filter(
        (visitor) =>
            visitor.map_solarsystem_id !== null &&
            ends.includes(visitor.map_solarsystem_id) &&
            visitor.crossings.some((crossing) => Math.abs(Date.parse(crossing.at) - at) <= SAME_JUMP_MS),
    );
}

/** Which way a jump from `systemId` went through the pipe, as the jump log says it. */
export function directionFrom(systemId: number | null, connection: { from_map_solarsystem_id: number; to_map_solarsystem_id: number }): 'outbound' | 'inbound' | 'unknown' {
    if (systemId === connection.from_map_solarsystem_id) return 'outbound';
    if (systemId === connection.to_map_solarsystem_id) return 'inbound';
    return 'unknown';
}

/** "just now", "4 min ago". */
export function agoText(at: number, now: number): string {
    const seconds = Math.max(0, Math.round((now - at) / 1000));
    if (seconds < 60) return seconds < 10 ? 'just now' : `${seconds} s ago`;
    const minutes = Math.floor(seconds / 60);
    return minutes < 60 ? `${minutes} min ago` : `${Math.floor(minutes / 60)} h ago`;
}
