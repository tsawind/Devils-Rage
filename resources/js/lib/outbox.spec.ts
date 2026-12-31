import { addToOutbox, coveredByMoves, outboxText, takeOutbox, type TOutboxMove, type TOutboxPaste } from '@/lib/outbox';
import { beforeEach, describe, expect, it } from 'vitest';

const kept = new Map<string, string>();
beforeEach(() => {
    kept.clear();
    (globalThis as unknown as { localStorage: unknown }).localStorage = { getItem: (k: string) => kept.get(k) ?? null, setItem: (k: string, v: string) => kept.set(k, v), removeItem: (k: string) => kept.delete(k) };
});
const move = (from: number, to: number, at = Date.now()): TOutboxMove => ({ kind: 'move', at, characterId: 1, name: 'Ada', from, to });
const paste = (id: number, first: string): TOutboxPaste => ({ kind: 'paste', at: Date.now(), solarsystemId: id, label: 'A2', signatures: [{ signature_id: first }] as never });

describe('the outbox', () => {
    it('keeps the order, one scan per system, and no move twice', () => {
        addToOutbox('daisy', move(1, 2));
        addToOutbox('daisy', move(1, 2));
        addToOutbox('daisy', paste(9, 'ABC-123'));
        addToOutbox('daisy', move(2, 3));
        addToOutbox('daisy', paste(9, 'XYZ-789'));
        const items = takeOutbox('daisy');
        expect(items.map((item) => item.kind)).toEqual(['move', 'paste', 'move']);
        expect((items[1] as TOutboxPaste).signatures[0].signature_id).toBe('XYZ-789');
        expect(outboxText(items)).toBe('2 jumps, 1 scan');
        expect(takeOutbox('daisy')).toEqual([]);
    });
    it('forgets what is too old, and each map has its own', () => {
        addToOutbox('daisy', move(1, 2, Date.now() - 4 * 3_600_000));
        addToOutbox('other', move(1, 2));
        expect(takeOutbox('daisy')).toEqual([]);
        expect(takeOutbox('other')).toHaveLength(1);
    });
    it('leaves what another window does', () => {
        addToOutbox('daisy', move(1, 2));
        addToOutbox('daisy', paste(9, 'ABC-123'));
        expect(takeOutbox('daisy', (item) => item.kind === 'paste')).toHaveLength(1);
        expect(takeOutbox('daisy').map((item) => item.kind)).toEqual(['move']);
    });
    it('knows a leap over jumps it has', () => {
        const moves = [move(1, 2), move(2, 3)];
        expect(coveredByMoves(moves, 'Ada', 1, 3)).toBe(true);
        expect(coveredByMoves(moves, null, 1, 3)).toBe(true);
        expect(coveredByMoves(moves, 'Bron', 1, 3)).toBe(false);
        expect(coveredByMoves(moves, 'Ada', 3, 4)).toBe(false);
    });
});
