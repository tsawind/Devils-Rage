import { requestStaticCheck } from '@/composables/signatures/useStaticCertainty';
import { savedMapAt } from '@/lib/mapCopy';
import { addToOutbox, coveredByMoves, keptMoves, outboxText, takeOutbox, type TOutboxItem, type TOutboxMove, type TOutboxPaste } from '@/lib/outbox';
import { onServerAway, serverAway } from '@/lib/serverReconnect';
import { signatureToast as toast } from '@/lib/signatureToast';
import { pasteSignatures } from '@/map/actions/pasteSignatures';
import { tryUseMapStore } from '@/map/store/mapStore';
import { onBeforeUnmount, onMounted } from 'vue';

type TJumped = { characterId: number; name: string; from: number; to: number };
type TOptions = {
    slug: () => string | null;
    /** Does this window map this pilot's jumps? */
    isMine: (characterId: number) => boolean;
    isOnMap: (solarsystemId: number) => boolean;
    /** Maps one jump the usual way (its questions too); done when it's finished. */
    jump: (move: TOutboxMove) => Promise<void>;
    /** Jumps being mapped when the mapper went away. */
    unfinished: () => TJumped[];
};

/** The page and its windows settle first. */
const START_MS = 3_000;
/** A system jumped into comes onto the map a moment after its jump. */
const ON_MAP_MS = 15_000;
/** The app tells where everyone is again after the reload; those aren't new jumps. */
const SETTLE_MS = 30_000;

/**
 * 31 Dec: what you did while the mapper was away goes onto the map when it's back, in the order
 * you did it: a scan before the jump out of that system, a system before what was scanned in it.
 */
export function useOutbox(options: TOptions): { covers: (name: string | null, from: number, to: number) => boolean } {
    // From the start: the app tells everyone's place again as soon as the page is there.
    const first = options.slug();
    let moves: TOutboxMove[] = first && !savedMapAt() ? keptMoves(first) : [];
    let gone = false;

    const waitFor = async (ready: () => boolean, ms: number): Promise<boolean> => {
        const until = Date.now() + ms;
        while (!ready()) {
            if (gone || Date.now() > until) return false;
            await new Promise((resolve) => setTimeout(resolve, 250));
        }
        return true;
    };

    async function paste(item: TOutboxPaste): Promise<boolean> {
        if (!(await waitFor(() => options.isOnMap(item.solarsystemId), ON_MAP_MS))) return false;
        const system = [...(tryUseMapStore()?.systems.values() ?? [])].find((candidate) => candidate.solarsystem_id === item.solarsystemId);
        if (!system) return false;
        return new Promise((resolve) => {
            const late = setTimeout(() => resolve(false), 20_000);
            pasteSignatures(system.id, item.signatures, () => {
                clearTimeout(late);
                requestStaticCheck(system.id, system);
                resolve(true);
            });
        });
    }

    async function putIn(slug: string): Promise<void> {
        const items = takeOutbox(slug, (item) => item.kind === 'paste' || options.isMine(item.characterId));
        const settled = () => setTimeout(() => (moves = []), SETTLE_MS);
        if (!items.length) return void settled();
        toast.info('Putting in what you did while the mapper was away', { description: outboxText(items) });
        const missed: TOutboxItem[] = [];
        for (const [index, item] of items.entries()) {
            // Away again (or this page is closing): the rest stays kept.
            if (gone || serverAway.value) {
                for (const left of items.slice(index)) addToOutbox(slug, left);
                return;
            }
            if (item.kind === 'paste') {
                if (!(await paste(item))) missed.push(item);
            } else if (await waitFor(() => options.isOnMap(item.from), ON_MAP_MS)) {
                await options.jump(item);
            } else missed.push(item);
        }
        settled();
        if (missed.length) {
            const which = missed.map((item) => (item.kind === 'paste' ? `the scan of ${item.label}` : `${item.name}'s jump`));
            toast.warning(`Not put in: ${[...new Set(which)].join(', ')}`, { description: 'Its system is not on the map.', duration: 20_000 });
        }
    }

    onMounted(() => {
        // The copy kept on this PC: the mapper is still away.
        if (savedMapAt()) return;
        setTimeout(() => {
            const slug = options.slug();
            if (!gone && slug && !serverAway.value) void putIn(slug);
        }, START_MS);
    });
    const stop = onServerAway(() => {
        const slug = options.slug();
        if (!slug) return;
        for (const jump of options.unfinished()) addToOutbox(slug, { kind: 'move', at: Date.now(), ...jump });
    });
    onBeforeUnmount(() => {
        gone = true;
        stop();
    });

    return { covers: (name, from, to) => coveredByMoves(moves, name, from, to) };
}
