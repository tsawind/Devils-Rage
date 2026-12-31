import type { TCharacterStatus } from '@/types/models';

type TWokeUp = NonNullable<TCharacterStatus['woke_up']>;

/** 30 Dec: the pilot is in this system because it woke up in a clone there, not through a hole. */
export function wokeUpThere(status: Pick<TCharacterStatus, 'woke_up'> | null | undefined, solarsystemId: number | null | undefined): boolean {
    return Boolean(status?.woke_up && solarsystemId && status.woke_up.to_solarsystem_id === solarsystemId);
}

/** What the map says about it. */
export function wokeUpText(name: string, woke: Pick<TWokeUp, 'died'>, system: string | null): { title: string; description: string } {
    const where = system ?? 'another system';
    return {
        title: woke.died ? `${name} died` : `${name} clone jumped`,
        description: `Woke up docked in ${where}, so that was no wormhole. Nothing is added to the map for it.`,
    };
}
