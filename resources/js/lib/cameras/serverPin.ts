export type TServerPin = { id: number; map_connection_id: number | null; signature_id: number | null };

/**
 * Patch 62o: where the mapper has a camera now, for the box it belongs to: another hole ("c:12" /
 * "h:34"), 'gone', or null when nothing changed. A pipe deleted and its hole mapped again is a new
 * pipe: the box follows it.
 * 31 Dec (Tsa: "When you know for sure that someone stopped watching a hole"): a hole taken off the
 * map with its signature (collapsed, rolled) is gone: nothing is left to watch.
 */
export function serverPin(pin: string, camera: TServerPin): string | 'gone' | null {
    if (!pin.startsWith('c:') && !pin.startsWith('h:')) return null;
    const now = camera.map_connection_id !== null ? `c:${camera.map_connection_id}` : camera.signature_id !== null ? `h:${camera.signature_id}` : 'gone';
    return now === pin ? null : now;
}
