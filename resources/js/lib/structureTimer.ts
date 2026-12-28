/**
 * A structure's timer, typed the way EVE shows it: "Reinforced: 1d 23h 30m 1s", "1day 23hours",
 * "47h", or when it ends in EVE time: "17:30", "30 Dec 17:30", "2026.12.30 17:30".
 */
const UNIT_MS: Record<string, number> = { d: 86_400_000, h: 3_600_000, m: 60_000, s: 1000 };
const MONTHS = ['jan', 'feb', 'mar', 'apr', 'may', 'jun', 'jul', 'aug', 'sep', 'oct', 'nov', 'dec'];

/** A structure's longest timers are about a week; anything over a month is a typo. */
const LONGEST_MS = 31 * UNIT_MS.d;

function duration(text: string): number | null {
    let total = 0;
    let found = false;
    const rest = text.replace(
        /(\d+(?:\.\d+)?)\s*(days?|d|hours?|hrs?|h|minutes?|mins?|m|seconds?|secs?|s)(?![a-z])/g,
        (_match, amount: string, unit: string) => {
            total += Number(amount) * UNIT_MS[unit[0]];
            found = true;
            return ' ';
        },
    );
    return found && total > 0 && !rest.replace(/\band\b|[,\s]/g, '') ? total : null;
}

function eveMoment(text: string, now: Date): Date | null {
    const clock = text.match(/^(.*?)\s*(\d{1,2}):(\d{2})(?::\d{2})?$/);
    if (!clock) return null;
    const [hour, minute] = [Number(clock[2]), Number(clock[3])];
    if (hour > 23 || minute > 59) return null;
    const day = clock[1].trim().replace(/,$/, '');
    const at = (year: number, month: number, date: number): Date | null => {
        const moment = new Date(Date.UTC(year, month, date, hour, minute));
        return moment.getUTCMonth() === month && moment.getUTCDate() === date ? moment : null;
    };
    if (!day) {
        const today = at(now.getUTCFullYear(), now.getUTCMonth(), now.getUTCDate()) as Date;
        return today.getTime() > now.getTime() ? today : new Date(today.getTime() + UNIT_MS.d);
    }
    const full = day.match(/^(\d{4})[.\-/](\d{1,2})[.\-/](\d{1,2})$/);
    if (full) return at(Number(full[1]), Number(full[2]) - 1, Number(full[3]));
    const named = day.match(/^(?:(\d{1,2})\s+([a-z]{3})[a-z]*|([a-z]{3})[a-z]*\s+(\d{1,2}))$/);
    if (!named) return null;
    const month = MONTHS.indexOf(named[2] ?? named[3]);
    if (month === -1) return null;
    const thisYear = at(now.getUTCFullYear(), month, Number(named[1] ?? named[4]));
    // In December, "2 Jan" is next year's.
    return thisYear && thisYear.getTime() < now.getTime() - 180 * UNIT_MS.d
        ? at(now.getUTCFullYear() + 1, month, Number(named[1] ?? named[4]))
        : thisYear;
}

/** When the timer ends, or null when the text isn't one. */
export function parseStructureTimer(text: string, now: Date = new Date()): Date | null {
    const clean = text
        .toLowerCase()
        .replace(/\[?\s*low power\s*\]?/g, ' ')
        .replace(/^\s*(?:reinforced|anchoring|unanchoring|timer|ends?(?: in| at)?|in)\s*:?\s*/, '')
        .replace(/\b(?:eve|utc)(?: time)?\s*$/, '')
        .replace(/\s+/g, ' ')
        .trim();
    if (!clean) return null;
    const left = duration(clean);
    if (left !== null) return left <= LONGEST_MS ? new Date(now.getTime() + left) : null;
    return eveMoment(clean, now);
}

/** EVE time, as the field shows a saved timer (it reads back as the same minute): "30 Dec 17:30". */
export function eveTimerText(iso: string): string {
    const date = new Date(iso);
    const month = MONTHS[date.getUTCMonth()];
    return `${date.getUTCDate()} ${month[0].toUpperCase()}${month.slice(1)} ${date.toISOString().slice(11, 16)}`;
}

/** "in 1d 23h", "in 4h 05m", "ended". */
export function timerLeft(iso: string, now: Date = new Date()): string {
    const minutes = Math.floor((new Date(iso).getTime() - now.getTime()) / 60_000);
    if (minutes < 0) return 'ended';
    const [days, hours] = [Math.floor(minutes / 1440), Math.floor((minutes % 1440) / 60)];
    if (days) return `in ${days}d ${hours}h`;
    return hours ? `in ${hours}h ${String(minutes % 60).padStart(2, '0')}m` : `in ${minutes}m`;
}
