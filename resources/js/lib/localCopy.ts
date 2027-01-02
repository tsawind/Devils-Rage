/** 1 Jan 2027: this PC's copies of maps, as the desktop app tells it. */
export type TLocalMap = { id: number; name: string; systems: number; copied_at: string | null; there: string | null; changed_here: boolean };

export function mapOnPc(maps: readonly TLocalMap[] | undefined, id: number): TLocalMap | undefined {
    return maps?.find((map) => map.id === id);
}

/** What came of putting this PC's changes on the corp's map, in one line. */
export function localChangesText(done: { added: number; changed: number; removed: number; left: number }): string {
    const parts = [
        [done.added, 'added'],
        [done.changed, 'changed'],
        [done.removed, 'taken off'],
    ]
        .filter(([count]) => Number(count) > 0)
        .map(([count, what]) => `${count} ${what}`);
    const text = parts.length ? `On the corp's map: ${parts.join(', ')}.` : "Everything was on the corp's map already.";
    return done.left > 0 && parts.length ? `${text} ${done.left} left as they were there.` : text;
}
