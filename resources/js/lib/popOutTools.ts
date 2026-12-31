/** 31 Dec: how a character's pop-out is set up (kept on this PC, per character). */
export type TPopOutTools = { folded: boolean; locked: boolean; through: boolean; stuck: boolean };

export const DEFAULT_TOOLS: TPopOutTools = { folded: false, locked: false, through: false, stuck: false };

const keyOf = (characterId: number): string => `popout-tools:${characterId}`;

export function readTools(characterId: number): TPopOutTools {
    try {
        const kept = JSON.parse(window.localStorage.getItem(keyOf(characterId)) ?? '{}') as Partial<TPopOutTools> | null;
        return { folded: kept?.folded === true, locked: kept?.locked === true, through: kept?.through === true, stuck: kept?.stuck === true };
    } catch {
        return { ...DEFAULT_TOOLS };
    }
}

export function writeTools(characterId: number, tools: TPopOutTools): void {
    try {
        window.localStorage.setItem(keyOf(characterId), JSON.stringify(tools));
    } catch {
        // Not kept: it opens as usual next time.
    }
}

/** The clickable box, measured from the window's top right (it stays there when the width changes). */
export function hitboxOf(rect: { left: number; top: number; right: number; bottom: number } | null, width: number): { right: number; top: number; w: number; h: number } | null {
    if (!rect || rect.right <= rect.left || rect.bottom <= rect.top) return null;
    return { right: Math.max(0, Math.floor(width - rect.right)), top: Math.max(0, Math.floor(rect.top)), w: Math.ceil(rect.right - rect.left), h: Math.ceil(rect.bottom - rect.top) };
}
