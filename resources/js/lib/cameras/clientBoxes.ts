import { DEFAULT_STRICTNESS } from '@/lib/cameras/setups';
import type { TDetectMode } from '@/lib/cameras/broadcaster';

/**
 * 28 Dec: the boxes are drawn on the EVE client itself (the desktop app lays them over it).
 * This page still keeps them; the app gets one client's list and sends the changed one back.
 */
export type TClientBox = {
    key: string;
    role: 'camera' | 'watch' | 'hide';
    name: string;
    detect: TDetectMode;
    strictness: number;
    auto: boolean;
    quiet: boolean;
    x: number;
    y: number;
    w: number;
    h: number;
};
type TKept = {
    key: string;
    role?: 'camera' | 'watch' | 'hide';
    name: string;
    detect: TDetectMode;
    strictness?: number;
    auto?: boolean;
    quietWhenFront?: boolean;
    client?: string;
    x: number;
    y: number;
    w: number;
    h: number;
};

const ROLES = ['camera', 'watch', 'hide'];
const DETECTS = ['off', 'flash', 'rows', 'scan', 'local'];
export const SMALLEST = 0.01;
const MOST = 20;

export function boxesOf(boxes: readonly TKept[], client: string): TClientBox[] {
    return boxes
        .filter((box) => box.client === client)
        .map((box) => ({
            key: box.key,
            role: box.role ?? 'camera',
            name: box.name,
            detect: box.detect,
            strictness: box.strictness ?? DEFAULT_STRICTNESS,
            auto: box.auto !== false,
            quiet: Boolean(box.quietWhenFront),
            x: box.x,
            y: box.y,
            w: box.w,
            h: box.h,
        }));
}

const number = (value: unknown, low: number, high: number): number | null => {
    const read = Number(value);
    return Number.isFinite(read) ? Math.min(high, Math.max(low, read)) : null;
};

/** The app's list, checked: anything it can't be is left out. */
export function readBoxes(list: unknown): TClientBox[] {
    if (!Array.isArray(list)) return [];
    const seen = new Set<string>();
    return list.slice(0, MOST).flatMap((item: Record<string, unknown> | null) => {
        const key = String(item?.key ?? '');
        const role = String(item?.role ?? '');
        const detect = String(item?.detect ?? 'off');
        const [w, h] = [number(item?.w, SMALLEST, 1), number(item?.h, SMALLEST, 1)];
        if (!item || !/^[a-z0-9]{1,40}$/i.test(key) || seen.has(key) || !ROLES.includes(role) || !DETECTS.includes(detect) || w === null || h === null) return [];
        const [x, y] = [number(item.x, 0, 1 - w), number(item.y, 0, 1 - h)];
        if (x === null || y === null) return [];
        seen.add(key);
        return [
            {
                key,
                role: role as TClientBox['role'],
                name: String(item.name ?? '').slice(0, 80),
                detect: (role === 'watch' && detect === 'off' ? 'flash' : detect) as TDetectMode,
                strictness: Math.round(number(item.strictness, 1, 10) ?? DEFAULT_STRICTNESS),
                auto: item.auto !== false,
                quiet: item.quiet === true,
                x,
                y,
                w,
                h,
            },
        ];
    });
}
