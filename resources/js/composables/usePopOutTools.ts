import { inDesktopApp } from '@/lib/desktopApp';
import { popOut, popOutWindow } from '@/lib/popOut';
import { DEFAULT_TOOLS, hitboxOf, readTools, writeTools, type TPopOutTools } from '@/lib/popOutTools';
import { useEventListener } from '@vueuse/core';
import { computed, nextTick, ref, watch, type Ref } from 'vue';

/**
 * 31 Dec (Tsa: "shrunk down to just a taskbar … click through … a little hitbox, and a lock box …
 * double click the title bar and it would just collapse upwards into it"): the pop-out's top bar:
 * folding up into it, and in the desktop app also locked in place, clicked through, and stuck to
 * its character's client. Remembered per character on this PC.
 */
export function usePopOutTools(bar: Ref<HTMLElement | null>, box: Ref<HTMLElement | null>) {
    const tools = ref<TPopOutTools>({ ...DEFAULT_TOOLS });
    /** Click-through without a clickable box: nothing in here takes clicks. */
    const boxHidden = ref(false);

    /** What the app offers (an older app, or a browser: folding only). */
    const app = computed(() => (popOutWindow.value as unknown as { __DR_POPOUT__?: { signal: (what: string) => void } } | null)?.__DR_POPOUT__ ?? null);
    const canFold = computed(() => app.value !== null || !inDesktopApp());

    const save = (): void => {
        if (popOut.value) writeTools(popOut.value.characterId, tools.value);
    };

    let fullHeight = 0;
    function applyFold(): void {
        const win = popOutWindow.value;
        const height = Math.ceil((bar.value?.offsetHeight ?? 30) + 4);
        if (app.value) {
            app.value.signal(`fold?on=${tools.value.folded ? 1 : 0}&h=${height}`);
            return;
        }
        if (!win) return;
        try {
            if (tools.value.folded) {
                fullHeight = win.innerHeight;
                win.resizeBy(0, height - win.innerHeight);
            } else if (fullHeight > 0) win.resizeBy(0, fullHeight - win.innerHeight);
        } catch {
            // The browser didn't allow it: only the content folds.
        }
    }
    function applyThrough(): void {
        const rect = tools.value.through && !boxHidden.value ? hitboxOf(box.value?.getBoundingClientRect() ?? null, popOutWindow.value?.innerWidth ?? 0) : null;
        const size = rect ?? { right: 0, top: 0, w: 0, h: 0 };
        app.value?.signal(`through?on=${tools.value.through ? 1 : 0}&right=${size.right}&top=${size.top}&w=${size.w}&h=${size.h}`);
    }
    const applyLock = (): void => app.value?.signal(`lock?on=${tools.value.locked ? 1 : 0}`);
    const applyStick = (first: boolean): void => app.value?.signal(`stick?on=${tools.value.stuck ? 1 : 0}&first=${first ? 1 : 0}&name=${encodeURIComponent(popOut.value?.name ?? '')}`);

    async function toggleFold(): Promise<void> {
        if (!canFold.value) return;
        tools.value.folded = !tools.value.folded;
        save();
        await nextTick();
        applyFold();
    }
    function toggleLock(): void {
        tools.value.locked = !tools.value.locked;
        save();
        applyLock();
    }
    function toggleStick(): void {
        tools.value.stuck = !tools.value.stuck;
        save();
        applyStick(false);
    }
    async function toggleThrough(): Promise<void> {
        tools.value.through = !tools.value.through;
        boxHidden.value = false;
        save();
        await nextTick();
        applyThrough();
    }
    function hideBox(): void {
        boxHidden.value = true;
        applyThrough();
    }

    // Opened, or given to another character: as it was for that one.
    watch(
        () => [popOutWindow.value, popOut.value?.characterId ?? null] as const,
        async ([win, characterId], before) => {
            if (!win || characterId === null) return;
            const opened = win !== before?.[0];
            const wasFolded = !opened && tools.value.folded;
            tools.value = readTools(characterId);
            boxHidden.value = false;
            await nextTick();
            // The bar has to be drawn (and the app's window placed) before it's measured.
            setTimeout(() => {
                if (popOutWindow.value !== win || popOut.value?.characterId !== characterId) return;
                if (tools.value.folded || wasFolded) applyFold();
                if (!app.value) return;
                applyLock();
                applyStick(opened);
                applyThrough();
            }, 350);
        },
        { immediate: true },
    );

    const doc = () => popOutWindow.value?.document ?? null;
    // Twice on the bar: the app counts it itself (its dragging takes the mouse away).
    useEventListener(doc, 'dr-popout:fold' as never, () => void toggleFold());
    // Its tab or pin on the mapper was clicked: it takes clicks again.
    useEventListener(doc, 'dr-popout:awake' as never, () => {
        tools.value.through = false;
        boxHidden.value = false;
        save();
    });
    function barDoubleClicked(event: MouseEvent): void {
        if (app.value || inDesktopApp()) return;
        if ((event.target as Element | null)?.closest?.('button, a, input')) return;
        void toggleFold();
    }

    return { tools, boxHidden, app, canFold, toggleFold, toggleLock, toggleStick, toggleThrough, hideBox, barDoubleClicked };
}
