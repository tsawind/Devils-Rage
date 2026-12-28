/**
 * 28 Dec (Tsa: "I'm logged out, it still thinks Luigi is recording?"): which shared clients are
 * really open. A client that closed (or went back to character select) stops watching; back
 * within ten minutes (a crash, a relog) it goes on where it was, later it's forgotten.
 */
export const GONE_MS = 6_000;
export const BACK_MS = 10 * 60_000;

export type TPresenceChange = { close: string[]; back: string[]; forget: string[] };

export class ClientPresence {
    private readonly missingSince = new Map<string, number>();
    private readonly awaySince = new Map<string, number>();

    /** Clients to bring back when they're open: shared last time, or closed just now. */
    expect(clients: Iterable<string>, now: number): void {
        for (const client of clients) this.awaySince.set(client, now);
    }

    /** Switched by hand (shared, or turned off): nothing to wait for any more. */
    settle(client: string): void {
        this.awaySince.delete(client);
        this.missingSince.delete(client);
    }

    look(open: Iterable<string>, shared: Iterable<string>, now: number): TPresenceChange {
        const here = new Set(open);
        const change: TPresenceChange = { close: [], back: [], forget: [] };
        const sharing = new Set(shared);
        for (const client of [...this.missingSince.keys()]) if (!sharing.has(client)) this.missingSince.delete(client);
        for (const client of sharing) {
            this.awaySince.delete(client);
            if (here.has(client)) {
                this.missingSince.delete(client);
                continue;
            }
            const since = this.missingSince.get(client) ?? now;
            this.missingSince.set(client, since);
            if (now - since < GONE_MS) continue;
            this.missingSince.delete(client);
            this.awaySince.set(client, now);
            change.close.push(client);
        }
        for (const [client, since] of [...this.awaySince]) {
            if (change.close.includes(client)) continue;
            if (now - since > BACK_MS) change.forget.push(client);
            else if (here.has(client)) change.back.push(client);
            else continue;
            this.awaySince.delete(client);
        }
        return change;
    }
}
