import type { THit } from './broadcaster';

/** You count as clicking or typing in a client for this long. */
const CLICKING_MS = 4000;

/**
 * 30 Nov (Tsa: closing the Locations window, or a scan result going away, set off "Activation ·
 * while playing"): a picture-only hit on the client you're clicking or typing in right now is your
 * own window changing, not a jump. Heard by sound too, it still counts.
 * 1 Jan (Tsa: "someone jumped, but we didn't get an alert"): an activation the app itself saw is the
 * hole's orange flare, which no window of yours makes. It counts whatever you're doing.
 */
export function isYourOwnWindow(hit: Pick<THit, 'kind' | 'heardBy' | 'playing'>, seenByApp: boolean, active: { character: string | null; idleMs: number }, client: string | undefined): boolean {
    if (hit.kind === 'shrunk' || (hit.kind === 'activation' && seenByApp)) return false;
    return Boolean(hit.playing) && hit.heardBy === 'picture' && active.character === client && active.idleMs < CLICKING_MS;
}
