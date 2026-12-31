import { holeTypeCode, returnFlag, staticNames } from '@/lib/chainNumbering';
import { recordJump } from '@/composables/signatures/recentJump';
import { useActiveMapCharacter } from '@/composables/useActiveMapCharacter';
import { useMapIgnoredSystems } from '@/composables/useMapIgnoredSystems';
import { useMapUserSettings } from '@/composables/useMapUserSettings';
import { useShowMap } from '@/composables/useShowMap';
import { useStaticData } from '@/composables/useStaticData';
import { useCharacterPills } from '@/composables/useCharacterPills';
import { useTrackedAlts } from '@/composables/useTrackedAlts';
import { useTrackingSystems } from '@/composables/useTrackingSystems';
import { announce, joinWindows, mapsAltHere, mapsMainHere } from '@/lib/windowRegistry';
import { soloTab } from '@/lib/windowDriver';
import { useCombat } from '@/composables/combat/useCombat';
import { clearHeldWayBack, heldWayBack, offerWayBack } from '@/composables/signatures/wayBack';
import { wokeUpText, wokeUpThere } from '@/lib/wokeUp';
import useUser from '@/composables/useUser';
import { aliasTargetKind, displayAlias, isIgnoredAlias, staticSlotAlias, staticSlotAliasAt, suggestAlias } from '@/lib/alias';
import { askLoop } from '@/composables/signatures/loopPrompt';
import { isStampedName } from '@/lib/floatingNames';
import { minutesWithoutStatic, newStaticAlias } from '@/lib/newStatic';
import { countsUp } from '@/lib/numberingHubs';
import { isWormholeSignature, planAliasesForSystem } from '@/lib/aliasPlan';
import { jumpMatchesArm, myArmedHole } from '@/lib/arming';
import { formatBookmarkName, isFrigateOnly } from '@/lib/bookmark';
import { chainAliases } from '@/lib/combat';
import { groupSignatureOptions } from '@/lib/signatureCompatibility';
import { isWormholeSystem } from '@/lib/solarsystem';
import { disarmSignature } from '@/map/actions/arm';
import { useOutbox } from '@/composables/signatures/useOutbox';
import { serverAway } from '@/lib/serverReconnect';
import { requestStaticCheck } from '@/composables/signatures/useStaticCertainty';
import { useMapStore } from '@/map/store/mapStore';
import { updateMapSolarsystem } from '@/map/actions/updateMapSolarsystem';
import { createTracking, updateMapUserSettings, useMapSolarsystems } from '@/map/api';
import { show } from '@/routes/maps';
import { TLifetimeStatus, TMassStatus, TShipSize, TSignature } from '@/types/models';
import { router } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import { signatureToast as toast } from '@/lib/signatureToast';

export function useTracking() {
    const character = useActiveMapCharacter();
    const map_user_settings = useMapUserSettings();
    const { isIgnored } = useMapIgnoredSystems();
    const page = useShowMap();
    const { staticData } = useStaticData();
    const { map_solarsystems } = useMapSolarsystems();
    const user = useUser();
    const { is_combat } = useCombat();

    const is_tracking = computed(() => map_user_settings.value?.is_tracking && character.value && map_user_settings.value?.tracking_allowed);
    const is_tracking_allowed = computed(() => map_user_settings.value.tracking_allowed);
    const can_track = computed(() => character.value && map_user_settings.value.tracking_allowed);

    const { origin_map_solarsystem, target_solarsystem, update } = useTrackingSystems();

    const show_signature_modal = ref(false);
    // All of the origin's signatures; the dialog demotes the ones that cannot
    // lead to the target instead of hiding them.
    const signatures = computed(() => origin_map_solarsystem.value?.signatures?.toSorted(sortSignatures));
    const possible_signatures = computed(() => groupSignatureOptions(signatures.value ?? [], target_solarsystem.value?.class).likely);
    const existing_map_solarsystem = computed(() => map_solarsystems.value.find((s) => s.solarsystem_id === target_solarsystem.value?.id));
    /**
     * Patch 20: a connection between the two systems already on the map (the way back, even when
     * its signature on this side was never pasted): jumping along it never asks anything.
     */
    function connectedOnMap(): boolean {
        const origin = origin_map_solarsystem.value;
        const target = existing_map_solarsystem.value;
        if (!origin || !target) return false;
        let store;
        try {
            store = useMapStore();
        } catch {
            return false;
        }
        for (const connection of store.connections.values()) {
            const ends = [connection.from_map_solarsystem_id, connection.to_map_solarsystem_id];
            if (ends.includes(origin.id) && ends.includes(target.id)) return true;
        }
        return false;
    }

    /**
     * Patch 20: any move that isn't through your armed hole disarms it (jumping back, another
     * hole, a gate). Waits a moment so it doesn't cut off the jump's own requests.
     */
    function releaseArms(exceptSignatureId: number | null, leftLabel: string | null): void {
        const me = user.value?.id ?? null;
        if (me === null) return;
        const mine: { id: number; name: string }[] = [];
        for (const system of map_solarsystems.value) {
            for (const hole of system.pending_holes ?? []) {
                if (hole.armed_by_user_id !== me || hole.id === exceptSignatureId) continue;
                mine.push({ id: hole.id, name: hole.alias ? displayAlias(hole.alias) : (hole.signature_id?.slice(0, 3) ?? 'your hole') });
            }
        }
        if (mine.length === 0) return;
        setTimeout(() => {
            for (const hole of mine) disarmSignature(hole.id);
        }, 4000);
        toast.info(`${mine.map((hole) => hole.name).join(', ')} disarmed`, { description: leftLabel ? `You left ${leftLabel}.` : 'You moved without jumping it.' });
    }

    const existing_connection = computed(() => {
        if (!existing_map_solarsystem.value) return null;
        return (
            signatures.value?.find(
                (s) =>
                    s.map_connection?.to_map_solarsystem_id === existing_map_solarsystem.value?.id ||
                    s.map_connection?.from_map_solarsystem_id === existing_map_solarsystem.value?.id,
            ) || null
        );
    });

    // The origin as the map knows it: its combat chain, and whether it is a combat home.
    const origin_map_system = computed(() => map_solarsystems.value.find((s) => s.id === origin_map_solarsystem.value?.id) ?? null);
    const origin_is_combat_home = computed(() => Boolean(origin_map_system.value?.combat_home));

    // Numbers already used in the origin's chain (each combat chain numbers from 1 on its own).
    const known_aliases = computed(() => chainAliases(map_solarsystems.value, origin_map_system.value));

    // The origin's reserved static slot and the hole already marked as its static.
    const static_slot_alias = computed(() =>
        staticSlotAlias(origin_map_solarsystem.value?.alias, page.props.map.bookmark_ignored_alias, origin_is_combat_home.value),
    );
    const reserved_static_slots = computed(() => {
        const origin = origin_map_solarsystem.value;
        if (!origin || origin_map_system.value?.combat_color) return [];
        const count = origin.solarsystem?.statics?.length ?? 1;
        return Array.from({ length: count }, (_, index) =>
            staticSlotAliasAt(origin.alias, index, page.props.map.bookmark_ignored_alias, origin_is_combat_home.value),
        );
    });
    const static_owner_id = computed(() => signatures.value?.find((signature) => signature.is_static)?.id ?? null);
    // The slot the jump prompt moves a hole to when Static is ticked. Combat chains never
    // switch a hole to 0 on their own (patch 12): the hole keeps its jump-order number.
    const prompt_static_slot_alias = computed(() => (origin_map_system.value?.combat_color ? null : static_slot_alias.value));

    // The alias each unjumped wormhole in the origin has reserved (statics
    // first), so the jump dialog can prefill the one for the chosen signature.
    // Empty when the target already carries an alias or suggestions are off.
    const planned_aliases = computed<Map<number, string>>(() => {
        // Patch 39: holes into a system already on the map keep their own number too (a loop's floating name).
        if (!map_user_settings.value.suggest_alias_enabled) return new Map();

        const origin = origin_map_solarsystem.value;
        return planAliasesForSystem({
            signatures: signatures.value,
            system: origin
                ? {
                      id: origin_map_system.value?.id,
                      alias: origin.alias,
                      solarsystem: origin.solarsystem,
                      combat_home: origin_is_combat_home.value,
                      combat_color: origin_map_system.value?.combat_color ?? null,
                      hole_slot_high: origin_map_system.value?.hole_slot_high ?? null,
                  }
                : null,
            aliases: known_aliases.value,
            formats: page.props.map,
        });
    });

    // Pre-fill the signature dialog's alias field. An alias the target already
    // carries on the map wins; otherwise we guess the next chain alias.
    const suggested_alias = computed(() => {
        if (existing_map_solarsystem.value?.alias) {
            return existing_map_solarsystem.value.alias;
        }

        if (!map_user_settings.value.suggest_alias_enabled) return null;

        const origin = origin_map_solarsystem.value;
        const target = target_solarsystem.value;
        if (!origin || !target) return null;

        const targetIsWormhole = isWormholeSystem(target);

        return suggestAlias({
            parentAlias: origin.alias,
            targetIsWormhole,
            originIsWormhole: isWormholeSystem(origin.solarsystem),
            // Skip slots already reserved by other unjumped holes, and the static's slot.
            // Patch 20: every static's reserved slot (A0, A1 for two statics) stays free.
            aliases: [...known_aliases.value, ...planned_aliases.value.values(), static_slot_alias.value, ...reserved_static_slots.value],
            scheme: page.props.map.bookmark_alias_scheme,
            targetKind: aliasTargetKind(targetIsWormhole, target.class),
            ignoredAlias: page.props.map.bookmark_ignored_alias,
            combatHome: origin_is_combat_home.value,
            targetClass: target.class,
            countUp: countsUp(origin_map_system.value),
            slotHigh: origin_map_system.value?.hole_slot_high ?? null,
        });
    });

    /**
     * Patch 24: jumps are mapped one at a time (the origin and target of the jump being
     * mapped live in the page props, and there is one prompt): your main's and any tracked
     * alt's. A jump waits while another one is being mapped or prompted.
     */
    type TJump = { from: number; to: number; byMain: boolean; name: string | null; characterId: number; onDone?: () => void };
    const jump_queue: TJump[] = [];
    let jump_running = false;
    const current_jump = ref<TJump | null>(null);
    /** Patch 24: whose jump the prompt is for (null: your main). */
    const jumper_name = computed(() => (current_jump.value && !current_jump.value.byMain ? current_jump.value.name : null));

    function enqueueJump(jump: TJump): void {
        jump_queue.push(jump);
        runNextJump();
    }

    function runNextJump(): void {
        if (jump_running || show_signature_modal.value) return;
        const jump = jump_queue.shift();
        if (!jump) return;
        jump_running = true;
        current_jump.value = jump;
        if (jump.byMain) recordJump(jump.from, jump.to);
        else toast.info(`${jump.name ?? 'Your alt'} jumped`, { description: 'Tracked alt: mapping its jump.' });
        if (!handleSolarsystemJump(jump.from, jump.to)) return finishJump();
        // If the lookup for this jump never comes back, don't hold up the next one forever.
        setTimeout(() => {
            if (current_jump.value === jump && jump_running && !show_signature_modal.value) finishJump();
        }, 20_000);
    }

    function finishJump(): void {
        if (!jump_running) return;
        jump_running = false;
        current_jump.value?.onDone?.();
        runNextJump();
    }

    const { trackedIds } = useTrackedAlts();
    // 31 Dec: jumps and scans from while the mapper was away. This window does those of its own pilots.
    const outbox = useOutbox({
        slug: () => page.props.map?.slug ?? null,
        isMine: (characterId) => {
            if (!map_user_settings.value.is_tracking) return false;
            if (characterId === character.value?.id) return mapsMainHere(page.props.map?.slug ?? null, characterId);
            return !soloTab.value && trackedIds(page.props.map?.slug).has(characterId) && mapsAltHere(page.props.map?.slug ?? null, characterId);
        },
        isOnMap: (solarsystemId) => map_solarsystems.value.some((system) => system.solarsystem_id === solarsystemId),
        jump: (move) =>
            new Promise((resolve) => {
                const byMain = move.characterId === character.value?.id;
                enqueueJump({ from: move.from, to: move.to, byMain, name: byMain ? null : move.name, characterId: move.characterId, onDone: resolve });
            }),
        unfinished: () => {
            const jumps = [...(jump_running && current_jump.value ? [current_jump.value] : []), ...jump_queue.splice(0)];
            const pilots = page.props.map_characters ?? [];
            return jumps.map((jump) => ({ characterId: jump.characterId, name: jump.name ?? pilots.find((pilot) => pilot.id === jump.characterId)?.name ?? '', from: jump.from, to: jump.to }));
        },
    });

    // A prompted jump is done once its prompt closes (answered or dismissed).
    watch(show_signature_modal, (open) => {
        if (!open) finishJump();
    });

    watch(
        () => [character.value?.id, character.value?.status?.solarsystem_id] as const,
        ([new_character_id, new_solarsystem_id], [old_character_id, old_solarsystem_id]) => {
            if (!map_user_settings.value.is_tracking) return;
            if (!new_solarsystem_id || !old_solarsystem_id) return;
            if (new_solarsystem_id === old_solarsystem_id) return;
            // Only a single character moving between systems is a real jump. When
            // the active character is switched the watched system id also changes,
            // but that must not create a connection between the two characters' systems.
            if (new_character_id !== old_character_id) return;
            // Patch 39: an older window on this map with the same main maps it.
            if (!mapsMainHere(page.props.map?.slug ?? null, new_character_id ?? null)) return;

            if (wokeUpThere(character.value?.status, new_solarsystem_id)) return;
            // 31 Dec: kept while the mapper was away: put in one by one (useOutbox).
            if (serverAway.value || outbox.covers(character.value?.name ?? null, old_solarsystem_id, new_solarsystem_id)) return;

            enqueueJump({ from: old_solarsystem_id, to: new_solarsystem_id, byMain: true, name: null, characterId: new_character_id! });
        },
    );

    // Patch 24: your tracked alts (several at once): their jumps are mapped like your main's.
    // Patch 25: alts' jumps can skip the clipboard and the "which signature?" prompt.
    const { altClipboard, altPrompts } = useCharacterPills();
    // Patch 39: windows tell each other their map and main; each character is mapped by one window.
    joinWindows();
    watch(
        () => [page.props.map?.slug ?? null, character.value?.id ?? null] as const,
        ([slug, driver]) => announce(slug, driver),
        { immediate: true },
    );
    const tracked_alt_locations = computed(() => {
        const tracked = trackedIds(page.props.map?.slug);
        const slug = page.props.map?.slug ?? null;
        const locations = new Map<number, { solarsystem_id: number | null; name: string; woke: boolean }>();
        // A full tab maps its one main only.
        if (soloTab.value) return locations;
        for (const mapped of page.props.map_characters ?? []) {
            if (!tracked.has(mapped.id) || mapped.id === character.value?.id) continue;
            if (!mapsAltHere(slug, mapped.id)) continue;
            locations.set(mapped.id, {
                solarsystem_id: mapped.status?.solarsystem_id ?? null,
                name: mapped.name,
                woke: wokeUpThere(mapped.status, mapped.status?.solarsystem_id),
            });
        }
        return locations;
    });
    watch(tracked_alt_locations, (now, before) => {
        if (!map_user_settings.value.is_tracking) return;
        for (const [id, alt] of now) {
            const was = before?.get(id)?.solarsystem_id ?? null;
            if (!alt.solarsystem_id || !was || alt.solarsystem_id === was || alt.woke) continue;
            if (serverAway.value || outbox.covers(alt.name, was, alt.solarsystem_id)) continue;
            enqueueJump({ from: was, to: alt.solarsystem_id, byMain: false, name: alt.name, characterId: id });
        }
    });

    /**
     * 30 Dec (Tsa self-destructed and the map drew a hole to his home station): the server found out
     * that your main or a tracked alt died or clone jumped. It took the hole off again; here the
     * questions about that jump go too, and a message says what happened.
     */
    const told = new Set<string>();
    watch(
        () => {
            const tracked = trackedIds(page.props.map?.slug);
            return (page.props.map_characters ?? []).filter((mapped) => mapped.status?.woke_up && (mapped.id === character.value?.id || tracked.has(mapped.id)));
        },
        (pilots) => {
            for (const pilot of pilots) {
                const woke = pilot.status!.woke_up!;
                const key = `${pilot.id}:${woke.at}`;
                if (told.has(key)) continue;
                told.add(key);
                const byMain = pilot.id === character.value?.id;
                const isIt = (jump: TJump) => jump.to === woke.to_solarsystem_id && jump.from === woke.from_solarsystem_id && (jump.byMain ? byMain : jump.name === pilot.name);
                for (let index = jump_queue.length - 1; index >= 0; index--) if (isIt(jump_queue[index])) jump_queue.splice(index, 1);
                if (show_signature_modal.value && current_jump.value && isIt(current_jump.value)) show_signature_modal.value = false;
                const held = heldWayBack.value;
                if (held && (held.alt ? held.alt.solarsystemId === woke.to_solarsystem_id : byMain)) clearHeldWayBack();
                const text = wokeUpText(pilot.name, woke, staticData.value?.solarsystems.find((system) => system.id === woke.to_solarsystem_id)?.name ?? null);
                toast.info(text.title, { description: text.description, duration: 20_000 });
            }
        },
        { immediate: true },
    );

    // Follow the pilot: select the system the character jumped into, so the
    // signature panel and details follow it.
    //
    // Always called once the system is known to be on the map — either it
    // already was, or the tracking request that added it has come back. That
    // ordering matters: the requests a jump fires off (the tracking lookup, the
    // tracking POST) carry the pre-jump URL, and whichever lands last decides
    // what the page URL is. Selecting after them, rather than racing them, is
    // what keeps the selection from being reverted.
    function followInto(solarsystem_id: number, attempt = 0, byMain = true) {
        // Patch 24: Follow sticks to your main; a tracked alt's jump never moves your view.
        if (!byMain) return;
        if (!map_user_settings.value.follow_character_enabled) return;

        // Patch 21: another save started right after the jump (a signature update, the static
        // check…) can cancel this visit, or land after it with the old URL and put the old
        // system back. Then try again (twice at most) while you are still in that system.
        const stillThere = () => character.value?.status?.solarsystem_id === solarsystem_id;
        const selected = () => page.props.selected_map_solarsystem?.solarsystem_id === solarsystem_id;
        const retry = () => {
            if (attempt >= 2) return;
            setTimeout(() => {
                if (stillThere() && !selected()) followInto(solarsystem_id, attempt + 1, byMain);
            }, 800);
        };

        router.visit(show(page.props.map.slug, { mergeQuery: { solarsystem_id } }).url, {
            preserveScroll: true,
            preserveState: true,
            only: ['map', 'selected_map_solarsystem', 'map_navigation', 'map_characters', 'eve_scout_connections', 'threat_analysis'],
            onCancel: retry,
            onSuccess: retry,
        });
    }

    /** Starts mapping a jump; false when there is nothing to map (patch 24: the queue moves on). */
    function handleSolarsystemJump(old_solarsystem_id: number | null, new_solarsystem_id: number): boolean {
        if (isIgnored(new_solarsystem_id)) return false;
        const old_map_solarsystem = map_solarsystems.value.find((s) => s.solarsystem_id === old_solarsystem_id);
        if (!old_map_solarsystem) return false;
        if (old_map_solarsystem.solarsystem_id === new_solarsystem_id) return false;
        update(old_map_solarsystem.solarsystem_id, new_solarsystem_id, () => {
            performJump();
            // A prompt finishes the jump when it closes; anything else is done now.
            if (!show_signature_modal.value) finishJump();
        });
        return true;
    }

    function isGateConnected(origin_solarsystem_id: number | null | undefined, target_solarsystem_id: number | null | undefined): boolean {
        if (!origin_solarsystem_id || !target_solarsystem_id) return false;
        return staticData.value?.connections[origin_solarsystem_id]?.includes(target_solarsystem_id) ?? false;
    }

    function sortSignatures(a: TSignature, b: TSignature) {
        if (!a.signature_id || !b.signature_id) return 0;
        return a.signature_id.localeCompare(b.signature_id);
    }

    function performJump() {
        const origin = origin_map_solarsystem.value;
        const leftLabel = origin ? displayAlias(origin.alias) || origin.solarsystem?.name || null : null;
        used_arm_id = null;
        performJumpChoice();
        // Patch 24: a tracked alt moving elsewhere doesn't release your arms.
        if (current_jump.value?.byMain !== false) releaseArms(used_arm_id, leftLabel);
        // Patch 20: the hole you jumped may be the origin's static now (the same check as a paste),
        // so a "maybe NRW?" box doesn't stay behind.
        if (origin) requestStaticCheck(origin.id, map_solarsystems.value.find((system) => system.id === origin.id) ?? null);
    }

    let used_arm_id: number | null = null;

    function performJumpChoice() {
        const target_solarsystem_id = target_solarsystem.value!.id;
        const byMain = current_jump.value?.byMain !== false;

        // 30 Dec: a second hole to a system that's linked already (a loop): you armed it, and it leads
        // to that class. An armed hole nobody typed proves nothing: you may have gone back the way you came.
        if (connectedOnMap() && armedLoop() && performArmedJump()) return;

        // Already connected (patch 20: also a connection with no signature on this side, e.g. jumping
        // back the way you came): the system is on the map, nothing to ask or wait for.
        if (existing_connection.value?.map_connection_id || connectedOnMap()) {
            followInto(target_solarsystem_id, 0, byMain);

            return;
        }

        const gate_connected = isGateConnected(origin_map_solarsystem.value?.solarsystem_id, target_solarsystem.value?.id);

        // Patch 13: you armed a hole in the system you left: that's the one you jumped.
        if (!gate_connected && performArmedJump()) {
            return;
        }

        // Skip the prompt when it is certain which hole was jumped (everyone, not just combat mode).
        if (!gate_connected && performCertainJump()) {
            return;
        }

        // Patch 14: combat mode never asks. The jump takes the next jump-order number with no
        // signature (sig IDs fill in when someone pastes a scan), so the scanner runs full speed.
        if (!gate_connected && is_combat.value) {
            const rolled = jumpedNewStatic();
            const alias = rolled ?? suggested_alias.value;
            if (rolled) tellNewStatic(rolled);
            else toast.info(`New system ${alias ? displayAlias(alias) : ''}`.trim(), { description: 'Rage Scanning: no prompt, numbered in jump order.' });
            handleSelectSignature({
                signatureId: null,
                alias,
                lifetime: 'healthy',
                massStatus: 'fresh',
                shipSize: null,
                isStatic: null,
                isWandering: null,
            });
            return;
        }

        const prompts = map_user_settings.value.prompt_for_signature_enabled && (byMain || altPrompts.value);
        if (gate_connected || !possible_signatures.value.length || !prompts) {
            return createTracking(origin_map_solarsystem.value!.id, target_solarsystem_id, {}, () => followInto(target_solarsystem_id, 0, byMain));
        }

        // The dialog defers the tracking request until the scout picks a
        // signature, so following waits for that path instead.
        show_signature_modal.value = true;
    }

    /** 30 Dec: an unscanned hole jumped right after the static went, to its class: the new static's name. */
    function jumpedNewStatic(): string | null {
        const origin = origin_map_system.value;
        if (!origin || existing_map_solarsystem.value || !map_user_settings.value.suggest_alias_enabled) return null;
        return newStaticAlias({
            system: origin,
            targetClass: target_solarsystem.value?.class,
            aliases: map_solarsystems.value.map((system) => system.alias),
            ignoredAlias: page.props.map.bookmark_ignored_alias,
        });
    }

    /** Says why it got the static's name, with a way back to the ordinary number. */
    function tellNewStatic(alias: string): void {
        const other = suggested_alias.value;
        const targetId = target_solarsystem.value?.id;
        const minutes = minutesWithoutStatic(origin_map_system.value?.id ?? 0) ?? 0;
        toast.success(`New ${displayAlias(alias)}`, {
            description: `The old static went ${minutes < 1 ? 'just now' : `${minutes} min ago`}, and this leads where it did.`,
            duration: 20_000,
            action: other
                ? {
                      label: `No, ${displayAlias(other)}`,
                      onClick: () => {
                          const system = map_solarsystems.value.find((candidate) => candidate.solarsystem_id === targetId);
                          if (system) updateMapSolarsystem(system, { alias: other });
                      },
                  }
                : undefined,
        });
    }

    /** Is your armed hole known to lead to the class you landed in? */
    function armedLoop(): boolean {
        const target = myArmedHole(signatures.value, user.value?.id ?? null)?.signature_type?.target_class ?? null;
        return target !== null && target !== 'unknown' && target === target_solarsystem.value?.class;
    }

    /**
     * Patch 13: the hole you armed in the system you left is the one you
     * jumped: link it with no prompt (its number is the one it was armed as).
     * When you clearly jumped another hole (its class doesn't match where you
     * landed), the arm is released and the usual rules decide.
     */
    function performArmedJump(): boolean {
        const armed = myArmedHole(signatures.value, user.value?.id ?? null);
        if (!armed) return false;

        const label = armed.signature_id?.slice(0, 3) ?? 'a hole';
        if (
            !jumpMatchesArm({
                armedTargetClass: armed.signature_type?.target_class ?? null,
                destinationClass: target_solarsystem.value?.class ?? null,
                connectedByOtherHole: false,
            })
        ) {
            disarmSignature(armed.id);
            toast.warning(`You armed ${label} but jumped another hole`, {
                description: `${label} released. Check the bookmark you made in game.`,
                duration: 15_000,
            });
            return false;
        }

        const alias = armed.alias ?? planned_aliases.value.get(armed.id) ?? suggested_alias.value;
        used_arm_id = armed.id;
        toast.info(`Jumped armed ${label}${alias ? ` → ${displayAlias(alias)}` : ''}`, { description: 'Linked to the hole you armed, no prompt.' });
        handleSelectSignature({
            signatureId: armed.id,
            alias,
            lifetime: armed.lifetime ?? 'healthy',
            massStatus: armed.mass_status ?? 'fresh',
            shipSize: armed.ship_size ?? null,
            isStatic: null,
            isWandering: null,
        });
        return true;
    }

    /**
     * When it is certain which hole was jumped, record the jump without asking.
     * No hole left that could lead here, and nothing unscanned, means a hole
     * that was never scanned (new system, next number, no signature); exactly
     * one unjumped wormhole that fits (and nothing unscanned) means that one.
     * Returns false when there is any other choice, so the prompt shows.
     */
    function performCertainJump(): boolean {
        const candidates = possible_signatures.value;
        const unidentified = candidates.filter((signature) => !isWormholeSignature(signature));
        const wormholes = candidates.filter((signature) => isWormholeSignature(signature));

        // Patch 20: no signature known to be a wormhole (nothing pasted, or only unscanned sigs):
        // no prompt, nobody could tell which one it was. The sig fills in once it's identified.
        if (wormholes.length === 0) {
            const rolled = jumpedNewStatic();
            const alias = rolled ?? suggested_alias.value;
            if (rolled) tellNewStatic(rolled);
            else if (alias && !existing_map_solarsystem.value)
                toast.info(`New system ${displayAlias(alias)}`, {
                    description: unidentified.length ? 'No signature here is known to be a wormhole yet, so none was linked.' : 'No scanned hole fits, so no signature was linked.',
                });
            handleSelectSignature({
                signatureId: null,
                alias,
                lifetime: 'healthy',
                massStatus: 'fresh',
                shipSize: null,
                isStatic: null,
                isWandering: null,
            });
            return true;
        }

        if (wormholes.length === 1 && unidentified.length === 0) {
            const signature = wormholes[0];
            const alias = signature.alias ?? planned_aliases.value.get(signature.id) ?? suggested_alias.value;
            toast.info(`Jumped ${signature.signature_id ?? 'the only hole'}${alias ? ` → ${displayAlias(alias)}` : ''}`, {
                description: 'The only hole that fits, so no prompt.',
            });
            handleSelectSignature({
                signatureId: signature.id,
                alias,
                lifetime: signature.lifetime ?? 'healthy',
                massStatus: signature.mass_status ?? 'fresh',
                shipSize: signature.ship_size ?? null,
                isStatic: null,
                isWandering: null,
            });
            return true;
        }

        return false;
    }

    function handleToggle() {
        if (!map_user_settings.value.tracking_allowed) return;

        updateMapUserSettings(page.props.map.slug, {
            is_tracking: !map_user_settings.value.is_tracking,
        });
    }

    const follow_enabled = computed(() => map_user_settings.value.follow_character_enabled);

    function handleToggleFollow() {
        updateMapUserSettings(page.props.map.slug, {
            follow_character_enabled: !map_user_settings.value.follow_character_enabled,
        });
    }

    function handleSelectSignature(selection: {
        signatureId: number | null;
        alias: string | null;
        lifetime: TLifetimeStatus;
        massStatus: TMassStatus;
        shipSize: TShipSize | null;
        isStatic: boolean | null;
        isWandering: boolean | null;
    }) {
        show_signature_modal.value = false;
        if (!origin_map_solarsystem.value || !target_solarsystem.value) return;

        const target_solarsystem_id = target_solarsystem.value.id;
        const byMain = current_jump.value?.byMain !== false;
        // A hole back into home is named after home (patch 12), never a loop.
        if (existing_map_solarsystem.value?.alias && isIgnoredAlias(existing_map_solarsystem.value.alias, page.props.map.bookmark_ignored_alias)) {
            selection = { ...selection, alias: existing_map_solarsystem.value.alias };
        }

        copyConnectionBookmark(selection.signatureId, selection.alias);
        // Patch 39: jumping into a system already on the map through a hole with another number: a loop.
        const existing = existing_map_solarsystem.value;
        const loop =
            byMain && selection.signatureId && existing?.alias && selection.alias && selection.alias.toUpperCase() !== existing.alias.toUpperCase() && !isStampedName(existing.alias)
                ? { systemId: existing.id, main: existing.alias, holeName: selection.alias, signatureId: selection.signatureId, originId: origin_map_solarsystem.value.id }
                : null;
        createTracking(
            origin_map_solarsystem.value.id,
            target_solarsystem_id,
            {
                signature_id: selection.signatureId,
                alias: selection.alias,
                lifetime: selection.lifetime,
                mass_status: selection.massStatus,
                ship_size: selection.shipSize,
                is_static: selection.isStatic,
                is_wandering: selection.isWandering,
            },
            () => {
                followInto(target_solarsystem_id, 0, byMain);
                if (loop) askLoop(loop);
            },
        );
    }

    // Copy the "way back" bookmark for the hole we just came through, named from
    // where we now stand: the origin system is the destination of that
    // bookmark, and the system we jumped into (its chosen alias) is `{here}`.
    // Jumping down-chain (from "1" into "12") gives the return name, e.g.
    // "  * 12"; jumping back up-chain (from "12" into "1") gives the forward
    // name of the hole we left, e.g. " 12", since that is the bookmark we need
    // on this side.
    function copyConnectionBookmark(signatureId: number | null, alias: string | null) {
        if (!map_user_settings.value.copy_bookmark_enabled) return;
        if (current_jump.value && !current_jump.value.byMain && !altClipboard.value) return;
        const origin = origin_map_solarsystem.value;
        if (!origin?.solarsystem || !target_solarsystem.value) return;

        const signature = signatures.value?.find((s) => s.id === signatureId) ?? null;
        // Patch 39: through a loop the way back says the hole's own number ("*@A2"), as seen from where it leads.
        const here = alias || existing_map_solarsystem.value?.alias || null;
        // The chain the system we jumped into belongs to; a new system joins the origin's chain.
        const here_color = existing_map_solarsystem.value
            ? (existing_map_solarsystem.value.combat_color ?? null)
            : (origin_map_system.value?.combat_color ?? null);

        const name = formatBookmarkName(
            {
                alias: origin.alias,
                occupier_alias: origin.occupier_alias,
                solarsystem: origin.solarsystem,
                combat_home: origin_is_combat_home.value,
                combat_color: origin_map_system.value?.combat_color ?? null,
            },
            {
                // The signature on this side of the hole isn't known yet.
                signatureId: null,
                // Patch 20: when the hole jumped is known not to be a K162, this side is its K162.
                // Patch 37: s / w when it's known how it spawned there (marked, or not one of its statics).
                classSuffix:
                    returnFlag(
                        {},
                        {
                            is_static: signature?.is_static,
                            is_wandering: signature?.is_wandering,
                            wormholeName: holeTypeCode(signature),
                            staticNames: origin_map_system.value ? staticNames(origin_map_system.value) : null,
                        },
                    ) || null,
                frigate: isFrigateOnly({ wormholeName: holeTypeCode(signature), shipSize: signature?.ship_size, typeExtra: signature?.signature_type?.extra }),
                shipSize: signature?.ship_size ?? null,
                massStatus: signature?.mass_status ?? null,
                lifetime: signature?.lifetime ?? 'healthy',
                wormholeCode: null,
            },
            page.props.map,
            here,
            here,
            target_solarsystem.value.class,
            here_color,
            Boolean(existing_map_solarsystem.value?.combat_home),
        );

        if (!name) return;

        // Patch 14: EVE has focus right after a jump, so the mapper may have to hold it (see wayBack).
        // Patch 37: an alt's jump: its paste goes into its system, the way back is copied with it.
        const jump = current_jump.value;
        offerWayBack(name, 'way back', jump && !jump.byMain ? { characterName: jump.name ?? 'Your alt', solarsystemId: jump.to } : null);
    }

    return {
        toggle: handleToggle,
        toggle_follow: handleToggleFollow,
        follow_enabled,
        is_tracking,
        is_tracking_allowed,
        can_track,
        signatures,
        show_signature_modal,
        handleSelectSignature,
        origin_map_solarsystem,
        target_solarsystem,
        existing_map_solarsystem,
        suggested_alias,
        planned_aliases,
        static_slot_alias,
        prompt_static_slot_alias,
        static_owner_id,
        jumper_name,
    };
}
