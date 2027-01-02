import AppChatLogController from '@/actions/App/Http/Controllers/AppChatLogController';
import AppLocationController from '@/actions/App/Http/Controllers/AppLocationController';
import SettingsController from '@/actions/App/Http/Controllers/SettingsController';
import { inDesktopApp } from '@/lib/desktopApp';
import { jsonFetch } from '@/lib/jsonFetch';
import { addToOutbox } from '@/lib/outbox';
import { savedMapAt } from '@/lib/mapCopy';
import { namesText } from '@/lib/pilotsWithoutLogin';
import { mapperAnswers, serverAway, waitForServer } from '@/lib/serverReconnect';
import { useStaticData } from '@/composables/useStaticData';
import useUser from '@/composables/useUser';
import type { TCharacter } from '@/types/models';
import { router, usePage } from '@inertiajs/vue3';
import { useEventListener } from '@vueuse/core';
import { computed } from 'vue';
import { toast } from 'vue-sonner';

type TAppLocation = { character_id: number; solarsystem: string };
type TAppChatLogs = { characters: { name: string; logging: boolean }[]; closed?: string[] };

/**
 * Patch 46: the desktop app reads EVE's Local chat logs and tells this page the moment one of
 * your characters changes system ("devils-rage-app:location"). The page passes it on to the
 * mapper, which moves the character straight away instead of waiting for ESI.
 *
 * Patch 54: the app also says which EVE clients open on the PC write chat logs at all
 * ("devils-rage-app:chat-logs"); Your accounts warns about the ones with Log Chat to File off.
 */
export function useDesktopAppLocation(): void {
    if (!inDesktopApp()) return;
    const page = usePage();
    const user = useUser();
    const { staticData } = useStaticData();
    const systemIdByName = computed(() => new Map((staticData.value?.solarsystems ?? []).map((system) => [system.name, system.id])));

    /**
     * 31 Dec: the mapper is away: the pilot moves on this page, and the jump is kept until it's
     * back (outbox.ts, useOutbox.ts). On the kept copy the first report only says where they are.
     */
    const placed = new Set<number>();
    function keepMove(detail: TAppLocation): void {
        const props = page.props as { map?: { slug: string }; map_characters?: TCharacter[] | null };
        const systemId = systemIdByName.value.get(detail.solarsystem);
        const character = props.map_characters?.find((candidate) => candidate.id === detail.character_id);
        if (!systemId || !character?.status) return;
        const from = character.status.solarsystem_id;
        const knownPlace = !savedMapAt() || placed.has(character.id);
        placed.add(character.id);
        if (from === systemId) return;
        if (knownPlace && from && props.map?.slug) {
            addToOutbox(props.map.slug, { kind: 'move', at: Date.now(), characterId: character.id, name: character.name, from, to: systemId });
        }
        character.status = { ...character.status, solarsystem_id: systemId, station_id: null, structure_id: null };
    }

    /**
     * 1 Jan (Tsa: "I don't see his characters on the mapper at all"): the mapper had lost the EVE
     * logins of all of Dagwar's pilots, and nothing said so: their jumps counted, the map stayed
     * empty. Said once for each pilot, in one message.
     */
    const withoutLogin = new Set<number>();
    function sayNoLogin(characterId: number): void {
        if (withoutLogin.has(characterId)) return;
        withoutLogin.add(characterId);
        const names = (user.value?.characters ?? []).filter((character) => withoutLogin.has(character.id)).map((character) => character.name);
        toast.warning(`${namesText(names)} ${names.length === 1 ? "isn't" : "aren't"} shown on the map`, {
            id: 'pilots-without-login',
            description: 'The mapper has no EVE login for them, or one without location, ship and online. Their jumps still count.',
            action: { label: 'Log in', onClick: () => router.visit(SettingsController.show({ query: { section: 'esi' } }).url) },
            duration: Number.POSITIVE_INFINITY,
            closeButton: true,
        });
    }

    useEventListener(window, 'devils-rage-app:location', async (event: Event) => {
        const detail = (event as CustomEvent<TAppLocation>).detail;
        if (!detail || !detail.character_id || !detail.solarsystem) return;
        if (serverAway.value) return keepMove(detail);
        const answer = await jsonFetch<{ moved: boolean; login?: boolean }>(AppLocationController.store().url, 'POST', { character_id: detail.character_id, solarsystem: detail.solarsystem });
        // Patch 54: the server has it now; this page moves the character itself instead of waiting
        // for the server's broadcast and a fresh download of everyone's location (a round trip less,
        // so the jump is mapped sooner). A later download says the same, so nothing moves twice.
        if (!answer && !(await mapperAnswers())) {
            waitForServer();
            return keepMove(detail);
        }
        if (answer?.login === false) sayNoLogin(detail.character_id);
        if (!answer?.moved) return;
        const systemId = systemIdByName.value.get(detail.solarsystem);
        const characters = (page.props as { map_characters?: TCharacter[] | null }).map_characters;
        const character = characters?.find((candidate) => candidate.id === detail.character_id);
        if (!systemId || !character?.status || character.status.solarsystem_id === systemId) return;
        character.status = { ...character.status, solarsystem_id: systemId, station_id: null, structure_id: null };
    });
    useEventListener(window, 'devils-rage-app:chat-logs', (event: Event) => {
        const detail = (event as CustomEvent<TAppChatLogs>).detail;
        if (!detail || !Array.isArray(detail.characters)) return;
        void jsonFetch(AppChatLogController.store().url, 'POST', { characters: detail.characters.slice(0, 50), closed: (detail.closed ?? []).slice(0, 50) });
    });
}
