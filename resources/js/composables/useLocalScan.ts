import LocalScanController from '@/actions/App/Http/Controllers/LocalScanController';
import { jsonFetch, jsonFetchWhy } from '@/lib/jsonFetch';
import { appSignal, inDesktopApp } from '@/lib/desktopApp';
import { localHeadline, looksLikeLocal, type TLocalScan } from '@/lib/localList';
import { signatureToast as toast } from '@/lib/signatureToast';
import { ref } from 'vue';

/** 31 Dec: the Local window: which system it is for, and what it shows. One for the page. */
export const localTarget = ref<{ slug: string; solarsystemId: number | null; label: string } | null>(null);
export const localScan = ref<TLocalScan | null>(null);
export const localHistory = ref<TLocalScan[]>([]);
export const localBusy = ref(false);
export const localError = ref<string | null>(null);

export type TLocalWhere = { slug: string; solarsystemId: number | null; label: string };

export async function openLocal(where: TLocalWhere, scan: TLocalScan | null = null): Promise<void> {
    localTarget.value = where;
    localScan.value = scan;
    localError.value = null;
    const answer = await jsonFetch<{ scans: TLocalScan[] }>(LocalScanController.index(where.slug).url);
    localHistory.value = answer?.scans ?? [];
    localScan.value ??= localHistory.value.find((one) => one.solarsystem_id === where.solarsystemId) ?? null;
}

/** Reads a member list and, unless its window is open, says in one line who is there. */
export async function readLocal(text: string, where: TLocalWhere, pilot: string | null = null): Promise<void> {
    localBusy.value = true;
    localError.value = null;
    const answer = await jsonFetchWhy<{ scan: TLocalScan }>(LocalScanController.store(where.slug).url, 'POST', { text, solarsystem_id: where.solarsystemId, pilot });
    localBusy.value = false;
    const why = answer.message ?? "Couldn't read that Local list. Try again.";
    if (localTarget.value) {
        if (!answer.data) {
            localError.value = why;
            return;
        }
        localTarget.value = where;
        localScan.value = answer.data.scan;
        localHistory.value = [answer.data.scan, ...localHistory.value].slice(0, 20);
        return;
    }
    if (!answer.data) {
        toast.error("Couldn't read Local", { description: why });
        return;
    }
    const scan = answer.data.scan;
    toast.warning(`Local in ${where.label}`, { description: localHeadline(scan), duration: 15_000, action: { label: 'Who are they?', onClick: () => void openLocal(where, scan) } });
}

let waiting: { where: TLocalWhere; timer: ReturnType<typeof setTimeout> } | null = null;

/** Where a list the app hands back after a Ctrl+V belongs; null when nobody pasted one just now. */
export function takePastedLocal(): TLocalWhere | null {
    if (!waiting) return null;
    clearTimeout(waiting.timer);
    const { where } = waiting;
    waiting = null;
    return where;
}

/**
 * Ctrl+V of a Local list. In the desktop app the app gets the list first and hands it
 * back without the characters you keep hidden on this PC, so those never reach the server.
 */
export function pasteLocal(text: string, where: TLocalWhere): boolean {
    if (!looksLikeLocal(text)) return false;
    if (!inDesktopApp()) {
        void readLocal(text, where);
        return true;
    }
    takePastedLocal();
    waiting = {
        where,
        timer: setTimeout(() => {
            waiting = null;
            const why = 'Update the app first: it takes your hidden characters off the list before it leaves this PC.';
            if (localTarget.value) localError.value = why;
            else toast.error("Local wasn't sent", { description: why });
        }, 2000),
    };
    appSignal(`local-list?text=${encodeURIComponent(text)}`);
    return true;
}
