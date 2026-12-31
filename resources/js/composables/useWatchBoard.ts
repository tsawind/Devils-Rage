import WatchBoardController from '@/actions/App/Http/Controllers/WatchBoardController';
import { jsonFetch } from '@/lib/jsonFetch';
import { playNotice } from '@/lib/rageSound';
import { dueWarnings, spokenWarnings, type TWatchBoard } from '@/lib/watchBoard';
import { ref, shallowRef } from 'vue';
import { toast } from 'vue-sonner';

/**
 * 28 Dec: the map's watch board, one copy per page. Reloads when someone changes intel (the
 * map's channel) and every two minutes; checks every 10 s whether a timer is about to end.
 */
const REFRESH_MS = 120_000;
const CHECK_MS = 10_000;

const slug = ref<string | null>(null);
const board = shallowRef<TWatchBoard | null>(null);
const now = ref(Date.now());
/** Asked and refused (a visitor): no board. */
const refused = ref(false);
const given = new Set<string>();
let soundsOn: () => boolean = () => true;
let poller: ReturnType<typeof setInterval> | null = null;
let checker: ReturnType<typeof setInterval> | null = null;
let pending: ReturnType<typeof setTimeout> | null = null;

export async function refreshWatchBoard(): Promise<void> {
    const asked = slug.value;
    if (!asked) return;
    const answer = await jsonFetch<TWatchBoard>(WatchBoardController.show(asked).url);
    if (slug.value !== asked) return;
    if (answer) board.value = answer;
    refused.value = !answer && !board.value;
    check();
}

export function refreshWatchBoardSoon(delayMs = 700): void {
    if (pending) clearTimeout(pending);
    pending = setTimeout(() => {
        pending = null;
        void refreshWatchBoard();
    }, delayMs);
}

function check(): void {
    now.value = Date.now();
    const warnings = dueWarnings(board.value?.timers ?? [], now.value, given);
    for (const { key, timer, minutes, left } of warnings) {
        given.add(key);
        const what = timer.name ?? timer.kind;
        toast.warning(minutes ? `⏱ ${timer.system}: ${what} comes out in ${left} min` : `⏱ ${timer.system}: ${what} is out now`, {
            description: [timer.state === 'hull_timer' ? 'Hull timer' : timer.state === 'armor_timer' ? 'Armor timer' : null, timer.owner].filter(Boolean).join(' · '),
            duration: minutes > 5 ? 30_000 : Infinity,
            closeButton: true,
        });
    }
    if (warnings.length && soundsOn()) playNotice(spokenWarnings(warnings));
}

export function startWatchBoard(mapSlug: string, sounds: () => boolean): void {
    stopWatchBoard();
    if (slug.value !== mapSlug) board.value = null;
    slug.value = mapSlug;
    soundsOn = sounds;
    void refreshWatchBoard();
    poller = setInterval(() => void refreshWatchBoard(), REFRESH_MS);
    checker = setInterval(check, CHECK_MS);
}

export function stopWatchBoard(): void {
    for (const timer of [poller, checker]) if (timer) clearInterval(timer);
    if (pending) clearTimeout(pending);
    poller = checker = pending = null;
}

export function useWatchBoard() {
    return { board, now, refused };
}
