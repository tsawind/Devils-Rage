import type { TRecentJump } from '@/composables/signatures/recentJump';
import type { TRawSignature } from '@/lib/SignatureParser';
import { shallowRef } from 'vue';

/**
 * 31 Dec (Tsa: "old chain (A632) is actually the return hole, auto-copy didn't figure that out"):
 * a scan copied right after a jump can be on the map before the signature panel shows the new
 * system, or before the jump's pipe is there. The last scan is kept, so the panel can still find
 * the way back in it as soon as it has both.
 */
export type TLatestScan = { mapSolarsystemId: number; signatures: TRawSignature[]; at: number; handled: boolean };

export const latestScan = shallowRef<TLatestScan | null>(null);

/** The mapper may notice the jump a moment after the scan came in. */
const JUMP_SEEN_LATE_MS = 5_000;

/** Whether the last scan is of this system, copied after this jump into it, and its way back isn't found yet. */
export function scanSinceJump(scan: TLatestScan | null, mapSolarsystemId: number, jump: Pick<TRecentJump, 'at'> | null): scan is TLatestScan {
    return scan !== null && !scan.handled && scan.mapSolarsystemId === mapSolarsystemId && jump !== null && scan.at >= jump.at - JUMP_SEEN_LATE_MS;
}
