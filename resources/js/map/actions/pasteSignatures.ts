import { displayAlias } from '@/lib/alias';
import { addToOutbox } from '@/lib/outbox';
import { isServerDownResponse, serverAway } from '@/lib/serverReconnect';
import { TRawSignature } from '@/lib/SignatureParser';
import { signatureToast as toast } from '@/lib/signatureToast';
import { tryUseMapStore } from '@/map/store/mapStore';
import PasteSignatures from '@/routes/paste-signatures';
import { recordRestorable, undoToken } from '@/composables/undo/mapUndo';
import { latestScan, type TLatestScan } from '@/composables/signatures/latestScan';
import { lastPaste } from '@/composables/useRageRoll';
import { router, usePage } from '@inertiajs/vue3';

/** 31 Dec: the mapper is away: the scan is kept on this PC and goes in when it's back. */
export function keepPaste(solarsystemId: number, label: string, signatures: TRawSignature[]): void {
    const slug = (usePage().props as { map?: { slug: string } }).map?.slug;
    if (!slug || !addToOutbox(slug, { kind: 'paste', at: Date.now(), solarsystemId, label, signatures })) return;
    toast.info(`Kept: ${signatures.length} signature${signatures.length === 1 ? '' : 's'} for ${label}`, { description: 'They go in when the mapper is back.' });
}

export function pasteSignatures(map_solarsystem_id: number, signatures: TRawSignature[], onSuccess?: () => void): void {
    const keep = (): void => {
        const system = tryUseMapStore()?.systems.get(map_solarsystem_id);
        if (system) keepPaste(system.solarsystem_id, displayAlias(system.alias) || system.solarsystem?.name || 'this system', signatures);
    };
    if (serverAway.value) return keep();
    const scan: TLatestScan = { mapSolarsystemId: map_solarsystem_id, signatures, at: Date.now(), handled: false };
    // Patch 21: the server saves the system's signatures first, so Undo can put them back.
    const token = undoToken();
    // Patch 35: remember what was there, so a rage roll can ask "New Alpha?" about the new holes.
    const selected = (usePage().props as { selected_map_solarsystem?: { id: number; signatures?: { id: number }[] } | null }).selected_map_solarsystem;
    const beforeIds = new Set(selected?.id === map_solarsystem_id ? (selected.signatures ?? []).map((signature) => signature.id) : []);
    return router.post(
        PasteSignatures.store().url,
        {
            map_solarsystem_id,
            undo_token: token,
            signatures: signatures.map((signature) => ({
                signature_id: signature.signature_id,
                signature_category_id: signature.signature_category_id,
                signature_type_id: signature.signature_type_id,
                raw_type_name: !signature.signature_type_id ? signature.raw_type_name : undefined,
            })),
        },
        {
            preserveScroll: true,
            preserveState: true,
            only: ['map', 'selected_map_solarsystem'],
            onSuccess: () => {
                recordRestorable(`pasted ${signatures.length} signature${signatures.length === 1 ? '' : 's'}`, token);
                latestScan.value = scan;
                lastPaste.value = { mapSolarsystemId: map_solarsystem_id, beforeIds, at: Date.now() };
                onSuccess?.();
            },
            onNetworkError: keep,
            onHttpException: (response) => {
                if (isServerDownResponse(response.status, response.data)) keep();
            },
            onError: () => router.reload({ only: ['map'] }),
        },
    );
}
