import { focusedClipboard } from '@/lib/popOut';
import { useActiveMapCharacter } from '@/composables/useActiveMapCharacter';
import { useOnClient } from '@/composables/useOnClient';
import { useShowMap } from '@/composables/useShowMap';
import { getMapChannelName } from '@/const/channels';
import { SignatureCreatedEvent, SignatureDeletedEvent, SignatureUpdatedEvent } from '@/const/events';
import { signatureParser, TRawSignature } from '@/lib/SignatureParser';
import { deleteSignatures, pasteSignatures, useIsUsingInput } from '@/map/api';
import { TSelectedMapSolarsystem } from '@/pages/maps';
import { TSignature } from '@/types/models';
import { useEcho } from '@laravel/echo-vue';
import { useEventListener } from '@vueuse/core';
import { computed, type MaybeRefOrGetter, ref, toValue, watch } from 'vue';
import { signatureToast as toast } from '@/lib/signatureToast';
import { copyHeldWayBack, heldWayBack } from '@/composables/signatures/wayBack';
import { pasteLocal } from '@/composables/useLocalScan';
import { displayAlias } from '@/lib/alias';
import { requestStaticCheck } from '@/composables/signatures/useStaticCertainty';
import { tryUseMapStore } from '@/map/store/mapStore';
import { APP_SCAN_EVENT, pastedByAppJustNow, rememberAppScan, scanCharacter, type TAppScan } from '@/lib/desktopApp';

export function usePasteSignatures(
    map_solarsystem: MaybeRefOrGetter<TSelectedMapSolarsystem | null>,
    /** Runs once the pasted signatures are saved and the page has the fresh list. */
    onPasted?: (signatures: TRawSignature[]) => void,
    /**
     * Patch 39: the scanner pop-out listens for Ctrl+V in its own window, and checks the
     * pasted system against its own character's location (not this window's main).
     */
    options: { target?: () => EventTarget | null | undefined; locationSystemId?: () => number | null | undefined } = {},
) {
    const is_using_input = useIsUsingInput();
    const character = useActiveMapCharacter();
    const store = tryUseMapStore();

    const pending_signatures = ref<TRawSignature[] | null>(null);
    const show_system_mismatch_warning = ref(false);

    const signatures_with_status = computed(() => {
        const system = toValue(map_solarsystem);
        if (!system?.signatures) return [];
        return system.signatures.map((sig) => ({
            ...sig,
            deleted: isSignatureDeleted(sig),
            new: isSignatureNew(sig),
            updated: isSignatureUpdated(sig),
        }));
    });

    const pasted_signatures = ref<Partial<TSignature>[] | null>();
    const new_signatures = computed(() => {
        if (!pasted_signatures.value) {
            return [];
        }
        return getNewSignatures(pasted_signatures.value);
    });
    const updated_signatures = computed(() => {
        if (!pasted_signatures.value) {
            return [];
        }
        return getUpdatedSignatures(pasted_signatures.value);
    });

    const deleted_signatures = computed(() => {
        if (!pasted_signatures.value) {
            return [];
        }
        return getDeletedSignatures(pasted_signatures.value);
    });

    watch(
        () => toValue(map_solarsystem)?.id,
        () => {
            pasted_signatures.value = null;
        },
    );

    // When another user changes the signatures on this map, drop the local paste
    // selection. Otherwise the freshly appeared signatures would be highlighted as
    // "missing" against our stale paste, making people think they disappeared.
    const page = useShowMap();
    useOnClient(() =>
        useEcho(getMapChannelName(page.props.map.id), [SignatureCreatedEvent, SignatureUpdatedEvent, SignatureDeletedEvent], () => {
            pasted_signatures.value = null;
        }),
    );

    useEventListener(() => (options.target ? (options.target() ?? undefined) : window), 'paste', (raw: Event) => {
        const event = raw as ClipboardEvent;
        if (is_using_input.value || !toValue(map_solarsystem)) {
            return;
        }
        event.preventDefault();
        const clipboardData = event.clipboardData?.getData('text/plain');

        if (!clipboardData) {
            toast.error('No text found in clipboard.');
            return;
        }
        // 31 Dec: names, one a line: who's in Local.
        const system = toValue(map_solarsystem)!;
        if (pasteLocal(clipboardData, { slug: page.props.map.slug, solarsystemId: system.solarsystem_id, label: displayAlias(system.alias) || system.solarsystem?.name || 'this system' })) return;
        const signatures = signatureParser.parseSignatures(clipboardData);
        if (!signatures) {
            toast.error('Failed to parse signatures from clipboard.');
            return;
        }
        // Patch 47: the desktop app already pasted this scan when it was copied in EVE.
        if (pastedByAppJustNow(clipboardData)) {
            toast.info('Already pasted', { description: 'The app pasted this scan when you copied it.' });
            return;
        }
        processSignatures(signatures);
    });

    /**
     * Patch 47: a probe scan copied in EVE, handed over by the desktop app with the character whose
     * EVE window it came from. The panel showing that character's system takes it, with everything
     * a Ctrl+V here does (the return hole, the way back). Panels showing other systems leave it;
     * useDesktopAppScans pastes it into the character's system when no panel shows it.
     */
    useEventListener(window, APP_SCAN_EVENT, (raw: Event) => {
        const scan = (raw as CustomEvent<TAppScan>).detail;
        const system = toValue(map_solarsystem);
        if (!scan || scan.claimed || !system) return;
        const where = scanCharacter(scan, page.props.map_characters)?.status?.solarsystem_id;
        if (!where || where !== system.solarsystem_id) return;
        const signatures = signatureParser.parseSignatures(scan.text);
        if (!signatures || !signatures.length) return;
        scan.claimed = true;
        rememberAppScan(scan.text);
        pasted_signatures.value = signatures;
        pasteSignatures(system.id, signatures, () => onPasted?.(signatures));
        toast.success(`Pasted ${signatures.length} signature${signatures.length === 1 ? '' : 's'}`, { description: `${scan.character_name}'s scan, from the app` });
        // An alt's way back waits for its scan (patch 37).
        if (heldWayBack.value?.alt?.solarsystemId === where) void copyHeldWayBack();
    });

    function isSignatureDeleted(signature: Partial<TSignature>) {
        return Boolean(
            pasted_signatures.value &&
            !pasted_signatures.value.some((pasted_signature) => pasted_signature.signature_id === signature.signature_id && !pasted_signature.id),
        );
    }

    function isSignatureNew(signature: Partial<TSignature>) {
        return Boolean(new_signatures.value.some((new_signature) => new_signature.signature_id === signature.signature_id));
    }

    function isSignatureUpdated(signature: Partial<TSignature>) {
        return Boolean(updated_signatures.value.some((updated_signature) => updated_signature.signature_id === signature.signature_id));
    }

    function getNewSignatures(parsed_signatures: Partial<TSignature>[]) {
        const system = toValue(map_solarsystem);
        if (!system?.signatures) return [];
        return parsed_signatures.filter((signature) => {
            return !system.signatures!.some((existing_signature) => {
                return existing_signature.signature_id === signature.signature_id;
            });
        });
    }

    function getUpdatedSignatures(parsed_signatures: Partial<TSignature>[]) {
        const system = toValue(map_solarsystem);
        if (!system?.signatures) return [];
        return parsed_signatures.filter((signature) => {
            return system.signatures!.some((existing_signature) => {
                return existing_signature.signature_id === signature.signature_id;
            });
        });
    }

    function getDeletedSignatures(parsed_signatures: Partial<TSignature>[]) {
        const system = toValue(map_solarsystem);
        if (!system?.signatures) return [];
        return system.signatures.filter((signature) => {
            return !parsed_signatures.some((parsed_signature) => parsed_signature.signature_id === signature.signature_id);
        });
    }

    async function getSignaturesFromClipboard() {
        // ask for permission to read clipboard
        if (!focusedClipboard()?.readText) {
            toast.error('Clipboard access is not supported in this browser or permission is denied.');
            return false;
        }
        const clipboardText = await focusedClipboard().readText();
        return signatureParser.parseSignatures(clipboardText);
    }

    function deleteMissingSignatures(with_solarsystems = false) {
        const system = toValue(map_solarsystem);
        if (!system) return;
        deleteSignatures(
            system.id,
            deleted_signatures.value.map((signature) => signature.id),
            with_solarsystems,
        );
        pasted_signatures.value = null;
    }

    function processSignatures(signatures: TRawSignature[], skipWarning = false) {
        const system = toValue(map_solarsystem);
        if (!system) return;

        // Patch 37: right after an alt's jump, its paste goes into the alt's system (no warning:
        // the alt is there), the main's system stays in view, and the way back is copied.
        const alt = options.locationSystemId ? null : (heldWayBack.value?.alt ?? null);
        const altSystem = alt && store ? [...store.systems.values()].find((candidate) => candidate.solarsystem_id === alt.solarsystemId) : null;
        if (alt && altSystem && altSystem.id !== system.id) {
            const name = displayAlias(altSystem.alias) || altSystem.solarsystem.name;
            pasteSignatures(altSystem.id, signatures, () => {
                requestStaticCheck(altSystem.id, altSystem);
                toast.success(`Pasted ${signatures.length} signature${signatures.length === 1 ? '' : 's'} into ${name}`, { description: `${alt.characterName}'s scan` });
            });
            void copyHeldWayBack();
            return;
        }

        // Check if character's current location matches the target system
        const here = options.locationSystemId ? options.locationSystemId() : character.value?.status?.solarsystem_id;
        if (!skipWarning && here && here !== system.solarsystem_id) {
            pending_signatures.value = signatures;
            show_system_mismatch_warning.value = true;
            return;
        }

        pasted_signatures.value = signatures;
        pasteSignatures(system.id, signatures, () => onPasted?.(signatures));
    }

    function confirmPasteInDifferentSystem() {
        if (!pending_signatures.value) return;
        const system = toValue(map_solarsystem);
        if (!system) return;

        const pending = pending_signatures.value;
        pasted_signatures.value = pending;
        pasteSignatures(system.id, pending, () => onPasted?.(pending));

        pending_signatures.value = null;
        show_system_mismatch_warning.value = false;
    }

    function cancelPaste() {
        pending_signatures.value = null;
        show_system_mismatch_warning.value = false;
    }

    async function handlePasteSignatures() {
        const signatures = await getSignaturesFromClipboard();
        if (!signatures) {
            return;
        }

        processSignatures(signatures);
    }

    return {
        signatures: signatures_with_status,
        pasted_signatures,
        new_signatures,
        updated_signatures,
        deleted_signatures,
        pasteSignatures: handlePasteSignatures,
        deleteMissingSignatures,
        show_system_mismatch_warning,
        confirmPasteInDifferentSystem,
        cancelPaste,
    };
}
