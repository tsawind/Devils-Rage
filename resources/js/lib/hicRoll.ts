import { POLARIZATION_SECONDS } from '@/lib/massPlan';

/**
 * 30 Dec: closing a hole with a group of Higgs HICs / cruisers, the way Tsa does it, one step at a
 * time: everyone out hot, home hot a few at a time until it goes crit, everyone but one threads
 * home (entanglers), that one comes home hot, then a closer goes out cold and comes home hot until
 * it's gone. Each step only says what is safe whatever the hole's real size still can be (90–110 %
 * of its type, narrowed by every look): it never closes behind anyone but the last one home.
 */
export type TRollPilot = {
    id: number;
    name: string;
    side: 'home' | 'out';
    hot: number;
    cold: number;
    /** With every entangler on; null: this ship has none. */
    thread: number | null;
    /** Seconds since this pilot's last jump out / home through this hole (null: none). */
    lastOut: number | null;
    lastHome: number | null;
};

export type TRollNow = {
    /** What's left: the least and the most it can be. */
    low: number;
    high: number;
    logged: number;
    status: 'fresh' | 'reduced' | 'critical';
    /** The biggest jump it lets through (null: not known). */
    maxJump: number | null;
    /** Which way the last jump went (null: nobody jumped yet). */
    lastDirection: 'out' | 'home' | null;
};

export type TRollMode = 'hot' | 'cold' | 'thread';

export type TRollAdvice = {
    step: 'out' | 'home' | 'thread' | 'last' | 'closer' | 'wait' | 'none';
    /** The one line to act on. */
    title: string;
    detail: string;
    /** Who jumps now, in order. */
    pilots: { id: number; name: string; mode: TRollMode; mass: number }[];
    /** What the JUMPING switch should be for this step. */
    mode: TRollMode | null;
    /** How likely this step closes it (0–1), when it can. */
    closes: number | null;
    /** Whether to look at the hole before the next step. */
    look: boolean;
};

const M = 1_000_000;
const mass = (kg: number): string => (kg >= 1000 * M ? `${(kg / (1000 * M)).toFixed(2)}b` : `${Math.round(kg / M)}m`);
const sum = (values: readonly number[]): number => values.reduce((total, value) => total + value, 0);
const lightest = (pilot: TRollPilot): number => pilot.thread ?? pilot.cold;
const ago = (seconds: number | null): number => seconds ?? Infinity;

/** How likely what's left is at most this, when every size it still can be is as likely. */
export function chanceLeftAtMost(kg: number, low: number, high: number): number {
    if (kg >= high) return 1;
    if (kg < low) return 0;
    return high > low ? (kg - low) / (high - low) : 1;
}

/** The one ship clearly heavier than the rest (a Panther, a battleship): it comes home last. */
function doorstop(pilots: readonly TRollPilot[]): TRollPilot | null {
    const sorted = [...pilots].sort((a, b) => b.hot - a.hot);
    return sorted.length > 1 && sorted[0].hot > sorted[1].hot * 1.3 ? sorted[0] : null;
}

/** Home hot: ships without entanglers first (they can't thread), the heaviest last. */
export function homeOrder(out: readonly TRollPilot[]): TRollPilot[] {
    const last = doorstop(out);
    const rank = (pilot: TRollPilot): number => (pilot === last ? 2 : pilot.thread === null ? 0 : 1);
    return [...out].sort((a, b) => rank(a) - rank(b) || ago(b.lastOut) - ago(a.lastOut));
}

/** Seconds until this pilot may jump that way again (polarization, 5 minutes per direction). */
const wait = (pilot: TRollPilot, direction: 'out' | 'home'): number =>
    Math.max(0, POLARIZATION_SECONDS - ago(direction === 'out' ? pilot.lastOut : pilot.lastHome));

const jump = (pilot: TRollPilot, mode: TRollMode): TRollAdvice['pilots'][number] => ({
    id: pilot.id,
    name: pilot.name,
    mode,
    mass: mode === 'hot' ? pilot.hot : mode === 'cold' ? pilot.cold : lightest(pilot),
});

const names = (pilots: readonly { name: string }[]): string => pilots.map((pilot) => pilot.name).join(', ');

export function hicRoll(pilots: readonly TRollPilot[], now: TRollNow): TRollAdvice {
    const base: TRollAdvice = { step: 'none', title: '', detail: '', pilots: [], mode: null, closes: null, look: false };
    const usable = pilots.filter((pilot) => now.maxJump === null || pilot.hot <= now.maxJump);
    const out = usable.filter((pilot) => pilot.side === 'out');
    const home = usable.filter((pilot) => pilot.side === 'home');
    if (!usable.length) return { ...base, title: 'Nobody to roll with', detail: 'Tick the ships that roll, and be at either end of the hole.' };
    const crit = now.status === 'critical';
    const waiting = (pilot: TRollPilot, seconds: number, why: string): TRollAdvice => ({
        ...base,
        step: 'wait',
        title: `Wait ${Math.floor(Math.ceil(seconds) / 60)}:${String(Math.ceil(seconds) % 60).padStart(2, '0')} for ${pilot.name}`,
        detail: why,
    });
    const soonest = (group: readonly TRollPilot[]): TRollPilot => [...group].sort((a, b) => wait(a, 'home') - wait(b, 'home'))[0];
    // Crit = at most 10 % of its size left, and its size is what's left + what went through.
    const low = Math.max(0, now.low);
    const high = Math.max(low, crit ? Math.min(now.high, now.logged > 0 ? now.logged / 9 : now.high) : now.high);

    if (crit && out.length > 1) {
        const last = doorstop(out) ?? [...out].sort((a, b) => b.hot - a.hot || ago(b.lastOut) - ago(a.lastOut))[0];
        const others = out.filter((pilot) => pilot !== last);
        const rest = others.filter((pilot) => wait(pilot, 'home') === 0).sort((a, b) => lightest(a) - lightest(b));
        if (!rest.length)
            return waiting(
                soonest(others),
                wait(soonest(others), 'home'),
                'CRIT, and those outside are still polarized: they thread home as soon as they can.',
            );
        const total = sum(rest.map(lightest));
        return {
            ...base,
            step: 'thread',
            title: rest.length === others.length ? `CRIT: thread everyone home but ${last.name}` : `CRIT: thread home ${names(rest)}`,
            detail: `${rest.length} home with entanglers on, ${mass(total)} together${total >= low ? `. Not sure to fit: at least ${mass(low)} left` : ''}. ${last.name} stays out for the hot jump.`,
            pilots: rest.map((pilot) => jump(pilot, pilot.thread === null ? 'cold' : 'thread')),
            mode: 'thread',
        };
    }
    if (crit && out.length === 1) {
        if (wait(out[0], 'home') > 0) return waiting(out[0], wait(out[0], 'home'), 'Still polarized; everyone else is home.');
        const closes = chanceLeftAtMost(out[0].hot, low, high);
        return {
            ...base,
            step: 'last',
            title: `${out[0].name} home HOT`,
            detail: `Everyone else is home, so it may close now. ${mass(low)}–${mass(high)} left, this jump is ${mass(out[0].hot)}.`,
            pilots: [jump(out[0], 'hot')],
            mode: 'hot',
            closes,
            look: true,
        };
    }

    /** One ship out and back, going out as heavy as can't close it behind them. */
    const closer = (): TRollAdvice => {
        const both = (pilot: TRollPilot): number => Math.max(wait(pilot, 'out'), wait(pilot, 'home'));
        const ready = home.filter((pilot) => both(pilot) === 0);
        if (!ready.length) {
            const first = [...home].sort((x, y) => both(x) - both(y))[0];
            return waiting(first, both(first), 'Everyone is still polarized: a closer who goes now is stuck outside until the timer ends.');
        }
        const ways = ready.flatMap((pilot) =>
            (['hot', 'cold', 'thread'] as const)
                .filter((mode) => mode !== 'thread' || pilot.thread !== null)
                .map((mode) => ({ pilot, mode, there: jump(pilot, mode).mass }))
                // A little room: the log is only as good as every jump being counted.
                .filter((way) => way.there < low - 2 * M || (way.mode === 'thread' && way.there < Math.max(low, high * 0.05))),
        );
        const best = ways.sort((a, b) => b.there + b.pilot.hot - (a.there + a.pilot.hot) || ago(b.pilot.lastHome) - ago(a.pilot.lastHome))[0];
        if (!best)
            return {
                ...base,
                title: 'Almost gone: leave it, or send someone who may stay out',
                detail: `At most ${mass(high)} left: any jump out can close it behind them.`,
            };
        const mass2 = best.there + best.pilot.hot;
        const behind = chanceLeftAtMost(best.there, low, high);
        const way = { hot: 'HOT', cold: 'COLD', thread: 'with entanglers' }[best.mode];
        return {
            ...base,
            step: 'closer',
            title: `Closer: ${best.pilot.name} out ${way}, home HOT`,
            detail: `${mass(low)}–${mass(high)} left; out ${mass(best.there)} ${behind > 0 ? `closes it behind them about ${Math.max(1, Math.round(behind * 100))}% of the time` : "can't close it behind them"}, both ways are ${mass(mass2)}.`,
            pilots: [jump(best.pilot, best.mode), jump(best.pilot, 'hot')],
            mode: best.mode,
            closes: chanceLeftAtMost(mass2, low, high),
            look: true,
        };
    };
    if (crit) return closer();

    const smallest = low + now.logged;
    const comingHome = out.length > 0 && (now.lastDirection === 'home' || !home.length);
    if (!comingHome) {
        // Out hot while it surely stays above crit, whatever its size, with room for all to come home.
        const biggest = high + now.logged;
        const room = sum(usable.map(lightest));
        const goers = [...home].sort((a, b) => ago(b.lastHome) - ago(a.lastHome) || b.hot - a.hot);
        const going: TRollPilot[] = [];
        let left = low;
        for (const pilot of goers) {
            if (wait(pilot, 'out') > 0) continue;
            if (left - pilot.hot <= Math.max(biggest * 0.1, room)) continue;
            left -= pilot.hot;
            going.push(pilot);
        }
        if (going.length) {
            const all = going.length === home.length;
            return {
                ...base,
                step: 'out',
                title: `${all ? 'Everyone' : going.length} out HOT${all ? ` (${going.length})` : ''}`,
                detail: `${mass(sum(going.map((pilot) => pilot.hot)))}. It can't go crit on the way out: at least ${mass(left)} stays.${all ? '' : ` Keep home: ${names(home.filter((pilot) => !going.includes(pilot)))}.`}`,
                pilots: going.map((pilot) => jump(pilot, 'hot')),
                mode: 'hot',
            };
        }
        if (!out.length) return closer();
    }

    const order = homeOrder(out.filter((pilot) => wait(pilot, 'home') === 0));
    if (!order.length) return waiting(soonest(out), wait(soonest(out), 'home'), 'Those outside are still polarized.');
    let left = low;
    let free = 0;
    for (const pilot of order) {
        // The smallest hole it can be is the first to go crit.
        if (left - pilot.hot <= smallest * 0.1) break;
        left -= pilot.hot;
        free++;
    }
    if (free >= 2 || free === order.length) {
        return {
            ...base,
            step: 'home',
            title: free === out.length ? `Everyone home HOT (${free})` : `${free} home HOT, in any groups`,
            detail: `It can't go crit before that, whatever its size. First: ${names(order.slice(0, free))}.`,
            pilots: order.slice(0, free).map((pilot) => jump(pilot, 'hot')),
            mode: 'hot',
            look: true,
        };
    }
    // If the first of them makes it crit, at least this is left before the next.
    const second = order[1];
    const pair = out.length > 2 && second !== undefined && smallest * 0.1 - order[0].hot - second.hot > 0;
    const group = order.slice(0, pair ? 2 : 1);
    return {
        ...base,
        step: 'home',
        title: `${pair ? '2' : group[0].name} home HOT, then look at the hole`,
        detail: `${pair ? `${names(group)}. ` : ''}It can go crit from here on. Not 3 at once: the third could close it with people outside.`,
        pilots: group.map((pilot) => jump(pilot, 'hot')),
        mode: 'hot',
        closes: out.length === 1 ? chanceLeftAtMost(group[0].hot, low, high) : null,
        look: true,
    };
}
