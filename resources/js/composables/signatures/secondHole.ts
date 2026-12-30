import { shallowRef } from 'vue';

/**
 * 30 Dec (Tsa found a loop: UEF, the static of A000, and LYT both go to B-1UJC): a hole linked by hand
 * to a pipe that another hole on this side already has. Is it a second hole to the same system, with a
 * pipe of its own, or the same hole under a new ID (they change at downtime)? Nothing is assumed.
 */
export type TSecondHole = {
    /** "LYT". */
    hole: string;
    /** The hole that has the pipe: "UEF". */
    other: string;
    /** Where it goes: "A000-0". */
    where: string;
    second: () => void;
    same: () => void;
};

export const secondHole = shallowRef<TSecondHole | null>(null);
