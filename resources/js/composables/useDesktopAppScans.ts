import { copyHeldWayBack, heldWayBack } from '@/composables/signatures/wayBack';
import { requestStaticCheck } from '@/composables/signatures/useStaticCertainty';
import { useShowMap } from '@/composables/useShowMap';
import { displayAlias } from '@/lib/alias';
import MapVisitorController from '@/actions/App/Http/Controllers/MapVisitorController';
import SystemIntelController from '@/actions/App/Http/Controllers/SystemIntelController';
import { readLocal, takePastedLocal } from '@/composables/useLocalScan';
import { APP_COPY_EVENT, APP_INTEL_EVENT, APP_LOCAL_EVENT, APP_SCAN_EVENT, inDesktopApp, rememberAppScan, scanCharacter, type TAppScan } from '@/lib/desktopApp';
import { jsonFetch } from '@/lib/jsonFetch';
import { countsText, eveClock, hasScannedShip, type TScan } from '@/lib/watchBoard';
import { signatureParser } from '@/lib/SignatureParser';
import { signatureToast as toast } from '@/lib/signatureToast';
import { serverAway } from '@/lib/serverReconnect';
import { keepPaste } from '@/map/actions/pasteSignatures';
import { hasStructureLink, linkedSystemName, readCopiedText } from '@/lib/structureText';
import { pasteSignatures } from '@/map/api';
import { tryUseMapStore } from '@/map/store/mapStore';
import { router } from '@inertiajs/vue3';
import { useEventListener } from '@vueuse/core';

/** 31 Dec: copied within a second of a jump, the new system isn't on the map yet: wait for it (6 s) before saying so. */
const SOON_MS = 500;
const SOON_TRIES = 12;

/**
 * Patch 47: a probe scan the desktop app saw copied in EVE goes into the system of the character
 * who copied it. A signature panel showing that system takes it first (usePasteSignatures, same
 * as a Ctrl+V there); otherwise it is pasted straight into the character's system on this map.
 */
export function useDesktopAppScans(): void {
    if (!inDesktopApp()) return;
    const page = useShowMap();

    useEventListener(window, APP_SCAN_EVENT, (raw: Event) => {
        const scan = (raw as CustomEvent<TAppScan>).detail;
        if (scan && hasScannedShip(scan.text)) sendCombatScan(scan);
        // After the signature panels had their turn.
        const where = scan ? scanCharacter(scan, page.props.map_characters)?.status?.solarsystem_id : null;
        const pasteIt = (tries = 0) => {
            if (!scan || scan.claimed || scan.toasted) return;
            const signatures = signatureParser.parseSignatures(scan.text);
            if (!signatures || !signatures.length) return;
            // The map on screen now (not the one this listener started with: tabs keep old pages alive).
            const store = tryUseMapStore();
            const system = where && store ? [...store.systems.values()].find((candidate) => candidate.solarsystem_id === where) : null;
            const paste = (target: { id: number; alias?: string | null; solarsystem?: { name: string } | null }, solarsystemId: number | null | undefined) => {
                scan.claimed = true;
                rememberAppScan(scan.text);
                const name = displayAlias(target.alias) || target.solarsystem?.name || 'the system';
                const before = store?.systems.get(target.id);
                pasteSignatures(target.id, signatures, () => {
                    // 30 Dec: no signature list open on that system: the check for its static runs all the same.
                    requestStaticCheck(target.id, before);
                    toast.success(`Pasted ${signatures.length} signature${signatures.length === 1 ? '' : 's'} into ${name}`, { description: `${scan.character_name}'s scan, from the app` });
                });
                if (solarsystemId && heldWayBack.value?.alt?.solarsystemId === solarsystemId) void copyHeldWayBack();
            };
            // 31 Dec: the mapper is away: a system jumped into meanwhile isn't on the map yet.
            if (!system && where && serverAway.value) {
                scan.claimed = true;
                keepPaste(where, `${scan.character_name}'s system`, signatures);
                return;
            }
            if (!system && where && tries < SOON_TRIES) {
                setTimeout(() => pasteIt(tries + 1), SOON_MS);
                return;
            }
            if (!system) {
                scan.toasted = true;
                // The open system as a one-click way out when the pilot's location isn't known here.
                const selected = page.props.selected_map_solarsystem;
                toast.info(`${scan.character_name}'s scan wasn't pasted`, {
                    description: where ? 'Their system is not on this map yet. Paste it with Ctrl+V.' : 'Not sure where they are (is tracking on?). Paste it with Ctrl+V.',
                    action: selected
                        ? { label: `Paste into ${displayAlias(selected.alias) || selected.solarsystem?.name || 'the open system'}`, onClick: () => paste(selected, selected.solarsystem_id) }
                        : undefined,
                });
                return;
            }
            paste(system, where);
        };
        setTimeout(pasteIt, 0);
    });

    /**
     * 31 Dec: a Local member list, from the app (hidden characters taken off): copied in EVE it is
     * for that pilot's system; after a Ctrl+V here, for the system it was pasted on.
     */
    useEventListener(window, APP_LOCAL_EVENT, (raw: Event) => {
        const copy = (raw as CustomEvent<TAppScan & { pasted?: boolean }>).detail;
        if (!copy?.text) return;
        if (copy.pasted) {
            const where = takePastedLocal();
            if (where) void readLocal(copy.text, where);
            return;
        }
        const slug = page.props.map?.slug;
        if (!slug || copy.claimed) return;
        copy.claimed = true;
        const where = scanCharacter(copy, page.props.map_characters)?.status?.solarsystem_id ?? null;
        const store = tryUseMapStore();
        const system = where && store ? [...store.systems.values()].find((candidate) => candidate.solarsystem_id === where) : null;
        void readLocal(copy.text, { slug, solarsystemId: where, label: displayAlias(system?.alias) || system?.solarsystem.name || `${copy.character_name}'s system` }, copy.character_name);
    });

    /** 29 Dec: ships on combat probes: who's still in that system (the watch board's visitors). */
    function sendCombatScan(scan: TAppScan): void {
        const where = scanCharacter(scan, page.props.map_characters)?.status?.solarsystem_id;
        const store = tryUseMapStore();
        const system = where && store ? [...store.systems.values()].find((candidate) => candidate.solarsystem_id === where) : null;
        if (system) void jsonFetch(MapVisitorController.combatScan(system.id).url, 'POST', { body: scan.text.slice(0, 20_000), pilot: scan.character_name });
    }

    /** 31 Dec: a pilot's ship linked in a channel and copied, "Name (Helios)": who flies that ship. */
    async function nameVisitor(copy: TAppScan): Promise<void> {
        const text = copy.text.trim();
        if (!/^[^\n()]{3,37} \([^()\n]{2,60}\)$/.test(text) || /^J\d{6} - /i.test(text)) return;
        const where = scanCharacter(copy, page.props.map_characters)?.status?.solarsystem_id;
        const system = [...(tryUseMapStore()?.systems.values() ?? [])].find((candidate) => candidate.solarsystem_id === where);
        if (!system) return;
        const answer = await jsonFetch<{ pilot: string | null; type?: string }>(MapVisitorController.pilot(system.id).url, 'POST', { body: text, pilot: copy.character_name });
        if (!answer?.pilot) return;
        copy.claimed = true;
        toast.success(`${answer.pilot} flies that ${answer.type}`, { description: `In ${displayAlias(system.alias) || system.solarsystem?.name || 'that system'}, on the visitor list (the timer button).` });
    }

    /**
     * Patch 57: a D-scan or overview rows with structures copied in EVE: the structures go into
     * that pilot's system's intel (new ones added, known ones marked seen), with an Undo.
     */
    useEventListener(window, APP_INTEL_EVENT, (raw: Event) => {
        const copy = (raw as CustomEvent<TAppScan>).detail;
        const where = copy ? scanCharacter(copy, page.props.map_characters)?.status?.solarsystem_id : null;
        const addIt = (tries = 0) => {
            if (!copy || copy.claimed || copy.toasted) return;
            const store = tryUseMapStore();
            const system = where && store ? [...store.systems.values()].find((candidate) => candidate.solarsystem_id === where) : null;
            const isDscan = readCopiedText(copy.text).kind === 'dscan';
            const send = (target: { id: number; alias?: string | null; solarsystem?: { name: string } | null }) => {
                copy.claimed = true;
                void (isDscan ? keepDscan(target, copy) : importInto(target, copy));
            };
            if (system) {
                send(system);
                return;
            }
            if (where && tries < SOON_TRIES) {
                setTimeout(() => addIt(tries + 1), SOON_MS);
                return;
            }
            copy.toasted = true;
            const selected = page.props.selected_map_solarsystem;
            toast.info(`${copy.character_name}'s ${isDscan ? "D-scan wasn't" : "structures weren't"} added`, {
                description: where ? 'Their system is not on this map yet.' : 'Not sure where they are (is tracking on?).',
                action: selected ? { label: `Add to ${displayAlias(selected.alias) || selected.solarsystem?.name || 'the open system'}`, onClick: () => send(selected) } : undefined,
            });
        };
        setTimeout(addIt, 0);
    });

    /**
     * 28 Dec: a structure's chat link copied in EVE (right-click → Copy): it carries the
     * structure's number. EVE puts the system's name in front, so it goes there, wherever the
     * pilot is; one in a system that isn't on this map is left alone.
     */
    useEventListener(window, APP_COPY_EVENT, (raw: Event) => {
        const copy = (raw as CustomEvent<TAppScan>).detail;
        setTimeout(() => {
            if (copy && !copy.claimed && !copy.toasted) void nameVisitor(copy);
            if (!copy || copy.claimed || copy.toasted || !hasStructureLink(copy.text)) return;
            const store = tryUseMapStore();
            const systems = store ? [...store.systems.values()] : [];
            const named = linkedSystemName(copy.text)?.toLowerCase();
            const where = scanCharacter(copy, page.props.map_characters)?.status?.solarsystem_id;
            const system = named ? systems.find((candidate) => candidate.solarsystem?.name.toLowerCase() === named) : systems.find((candidate) => candidate.solarsystem_id === where);
            if (!system) {
                copy.toasted = true;
                toast.info("That structure wasn't added", { description: named ? `${named.toUpperCase()} isn't on this map.` : 'Not sure which system it is in.' });
                return;
            }
            copy.claimed = true;
            void importInto(system, copy);
        }, 0);
    });
}

/**
 * 28 Dec: a D-scan copied in any client on this PC goes onto the map (its structures too), so
 * everyone sees what the watchers see. Quiet unless ships came or someone is probing.
 */
async function keepDscan(target: { id: number; alias?: string | null; solarsystem?: { name: string } | null }, copy: TAppScan): Promise<void> {
    const name = displayAlias(target.alias) || target.solarsystem?.name || 'the system';
    const answer = await jsonFetch<{ entry: { data: TScan | null }; same_since?: string }>(SystemIntelController.storeEntry(target.id).url, 'POST', { kind: 'dscan', body: copy.text.slice(0, 20_000), pilot: copy.character_name });
    if (!answer) {
        toast.error(`Couldn't add ${copy.character_name}'s D-scan of ${name}`);
        return;
    }
    router.reload({ only: ['selected_map_solarsystem'] });
    const scan = answer.entry.data;
    // 29 Dec: the same picture again: say so (what came was told the first time).
    if (answer.same_since) {
        const ships = countsText(scan?.ship_types ?? {}, 6);
        toast.success(`${name}: no change since ${eveClock(answer.same_since)}`, { description: `${ships ? `Still ${ships}` : 'No ships'} · ${copy.character_name}'s D-scan` });
        return;
    }
    const came = countsText(scan?.change?.came ?? {}, 6);
    const probes = scan?.combat_probes ? `${scan.combat_probes} combat probes` : '';
    const news = [came && `new: ${came}`, probes].filter(Boolean).join(' · ');
    if (news) toast.warning(`${name}: ${news}`, { description: `${copy.character_name}'s D-scan`, duration: 12_000 });
    else toast.success(`${name}: ${scan?.ships ?? 0} ship${scan?.ships === 1 ? '' : 's'} on D-scan`, { description: `${copy.character_name}'s D-scan, on the map` });
}

async function importInto(target: { id: number; alias?: string | null; solarsystem?: { name: string } | null }, copy: TAppScan): Promise<void> {
    const name = displayAlias(target.alias) || target.solarsystem?.name || 'the system';
    const answer = await jsonFetch<{ added: number[]; updated: number[]; news?: string[]; structures: { id: number; kind: string; name: string | null }[] }>(
        SystemIntelController.importStructures(target.id).url,
        'POST',
        { text: copy.text },
    );
    if (!answer) {
        toast.error(`Couldn't add ${copy.character_name}'s structures to ${name}`);
        return;
    }
    // Patch 58b: the Notes panel's short structure list catches up.
    router.reload({ only: ['selected_map_solarsystem'] });
    const added = answer.structures.filter((structure) => answer.added.includes(structure.id));
    const label = (structure: { kind: string; name: string | null }) => `${structure.kind === 'pos' ? 'POS' : structure.kind[0].toUpperCase() + structure.kind.slice(1)}${structure.name ? ` (${structure.name})` : ''}`;
    if (answer.news?.length) {
        toast.warning(`${name}: ${answer.news.join('. ')}`, { description: `${copy.character_name}'s copy, from the app`, duration: 15_000 });
        return;
    }
    if (!added.length) {
        toast.success(`${answer.updated.length} structure${answer.updated.length === 1 ? '' : 's'} in ${name} seen again`, { description: `${copy.character_name}'s copy, from the app` });
        return;
    }
    toast.success(added.length === 1 ? `Added ${label(added[0])} to ${name} intel` : `Added ${added.length} structures to ${name} intel`, {
        description: answer.updated.length ? `${answer.updated.length} more seen again · ${copy.character_name}'s copy` : `${copy.character_name}'s copy, from the app`,
        duration: 10_000,
        action: {
            label: 'Undo',
            onClick: () => {
                for (const structure of added) {
                    void jsonFetch(SystemIntelController.destroyStructure({ mapSolarsystem: target.id, structure: structure.id }).url, 'DELETE');
                }
            },
        },
    });
}
