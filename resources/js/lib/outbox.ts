import type { TRawSignature } from '@/lib/SignatureParser';

/**
 * 31 Dec: what you did while the mapper was away: signatures pasted and systems jumped into, in
 * order. Kept on this PC and done again once the mapper is back (useOutbox.ts).
 */
export type TOutboxMove = { kind: 'move'; at: number; characterId: number; name: string; from: number; to: number };
/** By EVE's system number: a system jumped into meanwhile isn't on the map yet. */
export type TOutboxPaste = { kind: 'paste'; at: number; solarsystemId: number; label: string; signatures: TRawSignature[] };
export type TOutboxItem = TOutboxMove | TOutboxPaste;

/** Older than this, a jump or scan says nothing about the chain any more. */
const KEEP_MS = 3 * 3_600_000;
const MOST = 60;
const key = (slug: string) => `dr-outbox:${slug}`;

function read(slug: string): TOutboxItem[] {
    try {
        const items = JSON.parse(localStorage.getItem(key(slug)) ?? '[]') as TOutboxItem[];
        return Array.isArray(items) ? items : [];
    } catch {
        return [];
    }
}

/** Adds one; a second paste for a system takes the first one's place (the newest scan, before you jumped on). */
export function addToOutbox(slug: string, item: TOutboxItem): number {
    const items = read(slug);
    if (item.kind === 'paste') {
        const index = items.findIndex((old) => old.kind === 'paste' && old.solarsystemId === item.solarsystemId);
        if (index >= 0) items[index] = item;
        else items.push(item);
    } else {
        const last = items.findLast((old) => old.kind === 'move' && old.characterId === item.characterId) as TOutboxMove | undefined;
        // The same move reported twice.
        if (last?.to !== item.to) items.push(item);
    }
    const kept = items.slice(-MOST);
    try {
        localStorage.setItem(key(slug), JSON.stringify(kept));
    } catch {
        return 0;
    }
    return kept.length;
}

/** The kept jumps, left where they are. */
export function keptMoves(slug: string, now = Date.now()): TOutboxMove[] {
    return read(slug).filter((item): item is TOutboxMove => item.kind === 'move' && now - item.at < KEEP_MS);
}

/** What this window does of it, taken out at once so no two windows do it twice; too old is thrown away. */
export function takeOutbox(slug: string, isMine: (item: TOutboxItem) => boolean = () => true, now = Date.now()): TOutboxItem[] {
    const items = read(slug).filter((item) => now - item.at < KEEP_MS);
    const mine = items.filter(isMine);
    const rest = items.filter((item) => !isMine(item));
    try {
        if (rest.length) localStorage.setItem(key(slug), JSON.stringify(rest));
        else localStorage.removeItem(key(slug));
    } catch {
        return [];
    }
    return mine;
}

/** "2 jumps, 1 scan" */
export function outboxText(items: readonly TOutboxItem[]): string {
    const moves = items.filter((item) => item.kind === 'move').length;
    const scans = items.length - moves;
    return [moves && `${moves} jump${moves === 1 ? '' : 's'}`, scans && `${scans} scan${scans === 1 ? '' : 's'}`].filter(Boolean).join(', ');
}

/**
 * A pilot went A → B → C while the mapper was away; afterwards it only sees A → C. That isn't a
 * hole: is this move made of the ones we already have?
 */
export function coveredByMoves(moves: readonly TOutboxMove[], characterName: string | null, from: number, to: number): boolean {
    const own = moves.filter((move) => characterName === null || move.name === characterName);
    const places = new Set(own.flatMap((move) => [move.from, move.to]));
    return places.has(from) && places.has(to);
}
