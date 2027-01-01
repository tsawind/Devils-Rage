import { displayAlias } from '@/lib/alias';

/**
 * 30 Dec: "Bring a pilot here": the ways a pilot in k-space gets back into the chain, by gates
 * or with a jump drive. The numbers come from the server (WayInController); this writes them.
 */
export type TWaySystem = { id: number; name: string; security: number };
export type TWayExit = TWaySystem & { map_solarsystem_id: number; alias: string | null };
export type TWay = { to: TWaySystem; gates: number; low: number; waypoints: number[]; kills: (TWaySystem & { kills: number })[] };
export type TJumpWay = TWay & { ly: number; fuel: number | null };
export type TMeetWay = TWay & { cyno: TWaySystem; cyno_gates: number; first_ly: number; second_ly: number; fuel: number | null };
/** Another of your pilots in k-space, who could light the cyno. */
export type TLighter = { character_id: number; name: string; ship: string | null; ship_type_id: number | null; system: TWaySystem; gates: number; low: number; keep_safe: boolean };
export type TCyno = 'normal' | 'covert' | 'industrial';
export type TJumpPlan = {
    hull: string;
    cyno: string;
    jdc: number;
    assumed: boolean;
    range_ly: number;
    fatigue_ends: string | null;
    /** Where the cyno goes: the exit, or the nearest lowsec to a highsec exit. */
    landing: (TWaySystem & { gates: number }) | null;
    lighters: TLighter[];
    now: { ly: number; fuel: number | null } | null;
    safest: TJumpWay | null;
    fastest: TJumpWay | null;
    meet: TMeetWay | null;
    hops: { stops: (TWaySystem & { ly: number })[]; fuel: number | null } | null;
};
export type TWayInPlan =
    | {
          ok: true;
          pilot: { id: number; name: string; online: boolean; ship: string | null; system: TWaySystem };
          exit: TWayExit;
          here: boolean;
          linked: boolean;
          fits: 'yes' | 'no' | 'unknown' | null;
          gates: { safest: TWay | null; fastest: TWay | null } | null;
          jump: TJumpPlan | null;
      }
    | { ok: false; reason: string };

type TNearest = { exit: TWayExit; gates: number; low: number };
export type TPilotWay = {
    character_id: number;
    name: string;
    online: boolean;
    system: TWaySystem;
    ship: string | null;
    hull: string | null;
    gates: { safest: TNearest; fastest: TNearest } | null;
    jump: { to: TWaySystem; gates: number; low: number; exit: TWayExit; ly: number } | null;
};

export const gatesWord = (count: number): string => `${count} ${count === 1 ? 'gate' : 'gates'}`;
export const ly = (distance: number): string => `${distance.toFixed(2)} ly`;

/** "A000-421-3 Isid", or just "Isid" when the map has no other name for it. */
export function exitName(exit: Pick<TWayExit, 'alias' | 'name'>): string {
    const alias = displayAlias(exit.alias);
    return alias && alias !== exit.name ? `${alias} ${exit.name}` : exit.name;
}

/** "all highsec" / "3 lowsec" */
export const lowText = (low: number): string => (low === 0 ? 'all highsec' : `${low} lowsec`);

export const fuelText = (fuel: number | null): string | null => (fuel === null ? null : `${fuel.toLocaleString('en-US')} isotopes`);

/** The deadliest systems on the way: "Munory 3, Amdonen 3, Kulu 1 and 2 more systems". */
export function killsText(kills: TWay['kills']): string {
    const worst = [...kills].sort((a, b) => b.kills - a.kills);
    const more = worst.length - 5;
    return worst.slice(0, 5).map((system) => `${system.name} ${system.kills}`).join(', ') + (more > 0 ? ` and ${more} more ${more === 1 ? 'system' : 'systems'}` : '');
}

/**
 * The line under a pilot's pill while it flies in k-space: gates to the chain, and for a jump
 * ship the gates to jump range. Null when there is nothing to say (on the chain already).
 */
export function pillWay(way: TPilotWay | null | undefined): { text: string; title: string; exit: TWayExit; inRange: boolean } | null {
    if (!way) return null;
    const near = way.gates?.fastest ?? null;
    if (near?.gates === 0) return null;
    const jump = way.jump;
    if (!near && !jump) return null;
    const byGates = near ? `${near.gates}j to chain` : null;
    const byJump = jump ? (jump.gates === 0 ? '⚡ in range' : `⚡ ${jump.gates}j`) : null;
    const safest = way.gates?.safest;
    const title = [
        near ? `${way.name}: ${gatesWord(near.gates)} to ${exitName(near.exit)} (${lowText(near.low)}).` : null,
        safest && near && safest.low < near.low ? `Safest: ${gatesWord(safest.gates)} to ${exitName(safest.exit)} (${lowText(safest.low)}).` : null,
        jump
            ? jump.gates === 0
                ? `In jump range of ${exitName(jump.exit)} now: ${ly(jump.ly)}.`
                : `Jump drive: ${gatesWord(jump.gates)} to ${jump.to.name} (${lowText(jump.low)}), then ${ly(jump.ly)} to ${exitName(jump.exit)}.`
            : null,
        'Click for every way in.',
    ].filter(Boolean);
    return { text: [byGates, byJump].filter(Boolean).join(' · '), title: title.join('\n'), exit: jump?.exit ?? near!.exit, inRange: jump?.gates === 0 };
}

/** The cynos among a fit's modules. */
export function cynosIn(modules: readonly { name: string }[]): TCyno[] {
    const fields = modules.filter((module) => module.name.includes('Cynosural Field Generator'));
    return [...new Set(fields.map((module) => (module.name.startsWith('Covert') ? 'covert' : module.name.startsWith('Industrial') ? 'industrial' : 'normal')))];
}

/** Whether a hull can jump to one of these cynos. */
export function landsOn(hull: string, cynos: readonly TCyno[]): boolean {
    if (hull === 'Black Ops') return cynos.length > 0;
    return cynos.includes('normal') || (cynos.includes('industrial') && (hull === 'Jump Freighter' || hull === 'Rorqual'));
}

export type TCanLight = 'yes' | 'wrong' | 'none' | 'unknown';
/**
 * 31 Dec: who can light, as far as SeAT's copy of their fits tells. `modules` null: that pilot's fit
 * isn't known. Fitted right first, then not known; the ones you keep safe last of all.
 */
export function whoCanLight(hull: string, lighters: readonly TLighter[], modulesOf: (lighter: TLighter) => readonly { name: string }[] | null): (TLighter & { can: TCanLight; cynos: TCyno[] })[] {
    const order: TCanLight[] = ['yes', 'unknown', 'wrong', 'none'];
    return lighters
        .map((lighter) => {
            const modules = modulesOf(lighter);
            const cynos = cynosIn(modules ?? []);
            const can: TCanLight = modules === null ? 'unknown' : cynos.length === 0 ? 'none' : landsOn(hull, cynos) ? 'yes' : 'wrong';
            return { ...lighter, can, cynos };
        })
        .sort((a, b) => Number(a.keep_safe) - Number(b.keep_safe) || order.indexOf(a.can) - order.indexOf(b.can) || a.gates - b.gates);
}

/** Fleet-chat text for one way in. */
export function wayText(plan: Extract<TWayInPlan, { ok: true }>, kind: 'gates' | 'jump' | 'meet' | 'hops', way: TWay | TJumpWay | TMeetWay | null): string {
    const into = exitName(plan.exit);
    const who = plan.pilot.name;
    if (kind === 'hops' && plan.jump?.hops) return `${who} to ${into}, cynos in: ${plan.jump.hops.stops.map((stop) => `${stop.name} (${ly(stop.ly)})`).join(' → ')}`;
    if (!way) return `${who} to ${into}`;
    const start = way.gates === 0 ? `from ${way.to.name}` : `${gatesWord(way.gates)} to ${way.to.name} (${lowText(way.low)})`;
    if (kind === 'gates') return `${who} to ${into}: ${gatesWord(way.gates)} (${lowText(way.low)})`;
    if (kind === 'meet' && 'cyno' in way) return `${who} to ${into}: ${start}, jump to ${way.cyno.name} (${ly(way.first_ly)}), then to ${plan.jump?.landing?.name ?? plan.exit.name} (${ly(way.second_ly)})`;
    const landing = plan.jump?.landing;
    const after = landing && landing.gates > 0 ? `, then ${gatesWord(landing.gates)}` : '';
    return `${who} to ${into}: ${start}, jump ${'ly' in way ? ly(way.ly) : ''} to ${landing?.name ?? plan.exit.name}${after}`;
}

export type TWatchState = { text: string; ready: boolean };

/** The chip for a pilot you're waiting for: "Tsawind: 14j to Kulu, then 6.82 ly" → "in range of Isid". */
export function watchState(plan: Extract<TWayInPlan, { ok: true }>): TWatchState {
    const who = plan.pilot.name;
    const into = exitName(plan.exit);
    if (plan.here) return { text: `${who} is in ${into}`, ready: true };
    if (plan.jump?.now) return { text: `${who} is in jump range of ${plan.jump.landing?.name ?? into}: ${ly(plan.jump.now.ly)}`, ready: true };
    const way = plan.jump?.safest;
    if (way) return { text: `${who}: ${gatesWord(way.gates)} to ${way.to.name}, then ${ly(way.ly)}`, ready: false };
    const gates = plan.gates?.safest;
    if (gates) return { text: `${who}: ${gatesWord(gates.gates)} to ${into}`, ready: false };
    return { text: `${who}: no way to ${into} from here`, ready: false };
}
