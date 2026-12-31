import { eveClock } from '@/lib/watchBoard';

type TDrifters = { count: number; at: string; missed_at: string | null };

/** 31 Dec: "☠ 3 drifters · 12m" on a system. A later scan without them doesn't prove they left. */
export function driftersText(drifters: TDrifters, now: number): { count: number; label: string; title: string; missed: boolean } {
    const minutes = Math.max(0, Math.floor((now - Date.parse(drifters.at)) / 60_000));
    const ago = minutes < 1 ? 'now' : minutes < 60 ? `${minutes}m` : `${Math.floor(minutes / 60)}h`;
    const missed = drifters.missed_at !== null;
    const what = `${drifters.count} drifter${drifters.count === 1 ? '' : 's'}`;
    return {
        count: drifters.count,
        label: `☠ ${what} · ${ago}${missed ? ' ?' : ''}`,
        title: `${what} seen at ${eveClock(drifters.at)} EVE.${missed ? ` Not on a D-scan at ${eveClock(drifters.missed_at!)}: gone, or out of its range.` : ''} Right-click the system → Drifters to change it.`,
        missed,
    };
}
