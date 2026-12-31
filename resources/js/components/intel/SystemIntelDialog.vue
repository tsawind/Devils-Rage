<script setup lang="ts">
import SystemIntelController from '@/actions/App/Http/Controllers/SystemIntelController';
import WatchBoardController from '@/actions/App/Http/Controllers/WatchBoardController';
import LocalSummary from '@/components/intel/LocalSummary.vue';
import ScanSummary from '@/components/intel/ScanSummary.vue';
import { Dialog, DialogDescription, DialogScrollContent, DialogTitle } from '@/components/ui/dialog';
import usePermission from '@/composables/usePermission';
import StructureTimerInput from '@/components/intel/StructureTimerInput.vue';
import SystemIntelligence from '@/components/intel/SystemIntelligence.vue';
import { jsonFetch } from '@/lib/jsonFetch';
import type { TLocalScan } from '@/lib/localList';
import type { TScan } from '@/lib/watchBoard';
import type { TSystemIntelligence } from '@/types/models';
import { APP_COPY_EVENT, APP_INTEL_EVENT, type TAppScan } from '@/lib/desktopApp';
import { hasStructureLink, readCopiedText } from '@/lib/structureText';
import { eveTimerText, timerLeft } from '@/lib/structureTimer';
import { driverHeaders } from '@/lib/windowDriver';
import { useElementSize, useEventListener } from '@vueuse/core';
import { computed, reactive, ref, watch } from 'vue';

/**
 * Patch 55: a system's intel, opened big from the Notes panel: who lives there (from the kills the
 * mapper keeps), structures and POS (each change logged), D-scans, fits, screenshots and notes,
 * and the log of everything, kept for good. A first version for testing in game.
 *
 * Patch 57: in a small window it shows one part at a time (Summary, Structures, Scans, Log), and
 * whatever is pasted while it's open is recognised: a D-scan is saved (its structures added), overview
 * rows add their structures, an image is saved as a screenshot, a bare name asks what structure it is.
 */
type TStructure = {
    id: number;
    kind: string;
    /** 28 Dec: its own number in EVE, and about when it was put up. */
    eve_id: number | null;
    age: { at: string; close: boolean } | null;
    name: string | null;
    owner: string | null;
    location: string | null;
    state: string;
    vulnerable_window: string | null;
    timer_at: string | null;
    fit: string | null;
    note: string | null;
    seen_at: string;
    created_by_name: string | null;
    updated_by_name: string | null;
};
type TEntry = {
    id: number;
    kind: string;
    body: string | null;
    data: ({ objects?: number; on_grid?: number; types?: { type: string; count: number }[] } & Partial<TScan>) | null;
    intel_structure_id: number | null;
    author_name: string | null;
    created_at: string;
    image_url: string | null;
};
type TAssessment = {
    kills: number;
    since: string;
    hours: number[];
    peak: { from: number; to: number } | null;
    fleet: { median: number; max: number } | null;
    corporations: { name: string; kills: number; losses: number; days: number }[];
    ships: { name: string; count: number }[];
};
type TIntel = {
    groups?: Record<string, string>;
    group_names?: string[];
    suggested_group?: string | null;
    solarsystem_id: number; structures: TStructure[]; entries: TEntry[]; assessment: TAssessment; intelligence?: TSystemIntelligence; kinds: string[]; states: string[] };

const { mapSolarsystemId, systemLabel, mapSlug = null } = defineProps<{ mapSolarsystemId: number; systemLabel: string; mapSlug?: string | null }>();
const open = defineModel<boolean>('open', { default: false });
const { canEdit } = usePermission();

const intel = ref<TIntel | null>(null);
const loading = ref(false);
const error = ref<string | null>(null);

async function load(): Promise<void> {
    loading.value = true;
    error.value = null;
    const answer = await jsonFetch<TIntel>(SystemIntelController.show(mapSolarsystemId).url);
    loading.value = false;
    if (answer) intel.value = answer;
    else error.value = 'Could not load the intel.';
}
watch(open, (isOpen) => isOpen && void load(), { immediate: true });
watch(() => mapSolarsystemId, () => open.value && void load());

const KIND_LABELS: Record<string, string> = {
    astrahus: 'Astrahus',
    fortizar: 'Fortizar',
    keepstar: 'Keepstar',
    raitaru: 'Raitaru',
    azbel: 'Azbel',
    sotiyo: 'Sotiyo',
    athanor: 'Athanor',
    tatara: 'Tatara',
    pos: 'POS tower',
    other: 'Other',
};
const STATE_LABELS: Record<string, string> = {
    online: 'Online',
    low_power: 'Low power',
    abandoned: 'Abandoned',
    anchoring: 'Anchoring',
    armor_timer: 'Armor timer',
    hull_timer: 'Hull timer',
    offline: 'Offline',
    unanchoring: 'Unanchoring',
    gone: 'Gone',
};
const STATE_CLASSES: Record<string, string> = {
    online: 'bg-green-900/70 text-green-200',
    low_power: 'bg-amber-900/60 text-amber-200',
    abandoned: 'bg-neutral-700 text-neutral-200',
    anchoring: 'bg-sky-900/60 text-sky-200',
    armor_timer: 'bg-amber-900/70 text-amber-100',
    hull_timer: 'bg-red-900/70 text-red-100',
    offline: 'bg-neutral-800 text-neutral-300',
    unanchoring: 'bg-sky-900/60 text-sky-200',
    gone: 'bg-neutral-800 text-neutral-400 line-through',
};

/** "about Nov 2024" (close to the day), "about 2018" (older ones, within months). */
function builtText(age: { at: string; close: boolean }): string {
    const date = new Date(`${age.at}T00:00:00Z`);
    return age.close ? date.toLocaleDateString('en-GB', { month: 'short', year: 'numeric', timeZone: 'UTC' }) : String(date.getUTCFullYear());
}
/** Not looked at for this long: worth another look before anyone counts on it. */
const STALE_DAYS = 30;
const isStale = (structure: TStructure) => structure.state !== 'gone' && Date.now() - new Date(structure.seen_at).getTime() > STALE_DAYS * 86_400_000;
const timerEnded = (structure: TStructure) => Boolean(structure.timer_at) && new Date(structure.timer_at as string).getTime() < Date.now();

/** EVE time, short: "Oct 24 20:05". */
function eveTime(iso: string | null): string {
    if (!iso) return '';
    const date = new Date(iso);
    return `${date.toLocaleString('en-GB', { month: 'short', day: '2-digit', timeZone: 'UTC' })} ${date.toISOString().slice(11, 16)}`;
}
function ago(iso: string): string {
    const minutes = Math.max(0, Math.round((Date.now() - new Date(iso).getTime()) / 60_000));
    if (minutes < 60) return `${minutes} min ago`;
    if (minutes < 48 * 60) return `${Math.round(minutes / 60)} h ago`;
    return `${Math.round(minutes / 1440)} d ago`;
}
const structureName = (id: number | null) => {
    const structure = intel.value?.structures.find((candidate) => candidate.id === id);
    return structure ? `${KIND_LABELS[structure.kind] ?? structure.kind}${structure.name ? ` "${structure.name}"` : ''}` : null;
};

// --- Structures ------------------------------------------------------------

const editing = ref<number | 'new' | null>(null);
const form = reactive({
    kind: 'astrahus',
    name: '',
    owner: '',
    location: '',
    state: 'online',
    vulnerable_window: '',
    timer_at: '',
    fit: '',
    note: '',
});
const saving = ref(false);

const timerUnread = ref(false);
const TIMERLESS_STATES = ['online', 'abandoned', 'offline', 'gone'];
/** Local time next to EVE's: "Wed 10:29 AM". */
const yourTime = (iso: string) => new Date(iso).toLocaleString(undefined, { weekday: 'short', hour: 'numeric', minute: '2-digit' });

/** A timer state replaces "Low power", so the note keeps that; a state without a timer clears the timer. */
function pickState(state: string): void {
    if (form.state === 'low_power' && (state === 'armor_timer' || state === 'hull_timer') && !/low power/i.test(form.note)) {
        form.note = form.note.trim() ? `Low power. ${form.note.trim()}` : 'Low power';
    }
    if (TIMERLESS_STATES.includes(state)) {
        form.timer_at = '';
        timerUnread.value = false;
    }
    form.state = state;
}

/** The Timer button on a structure: type the time, pick armor or hull, done. */
const timing = ref<number | null>(null);
function startTimer(structure: TStructure): void {
    startStructure(structure);
    editing.value = null;
    timing.value = structure.id;
    form.timer_at = '';
}
async function saveTimer(state: 'armor_timer' | 'hull_timer'): Promise<void> {
    if (!form.timer_at || timing.value === null) return;
    pickState(state);
    editing.value = timing.value;
    timing.value = null;
    await saveStructure();
}

function startStructure(structure: TStructure | null): void {
    editing.value = structure ? structure.id : 'new';
    timing.value = null;
    timerUnread.value = false;
    Object.assign(form, {
        kind: structure?.kind ?? 'astrahus',
        name: structure?.name ?? '',
        owner: structure?.owner ?? '',
        location: structure?.location ?? '',
        state: structure?.state ?? 'online',
        vulnerable_window: structure?.vulnerable_window ?? '',
        timer_at: structure?.timer_at ?? '',
        fit: structure?.fit ?? '',
        note: structure?.note ?? '',
    });
}

function structureBody(): Record<string, string | null> {
    return {
        kind: form.kind,
        name: form.name.trim() || null,
        owner: form.owner.trim() || null,
        location: form.location.trim() || null,
        state: form.state,
        vulnerable_window: form.vulnerable_window.trim() || null,
        timer_at: form.timer_at || null,
        fit: form.fit.trim() || null,
        note: form.note.trim() || null,
    };
}

async function saveStructure(): Promise<void> {
    saving.value = true;
    const target = editing.value;
    const answer =
        target === 'new'
            ? await jsonFetch(SystemIntelController.storeStructure(mapSolarsystemId).url, 'POST', structureBody())
            : await jsonFetch(SystemIntelController.updateStructure({ mapSolarsystem: mapSolarsystemId, structure: target as number }).url, 'PUT', structureBody());
    saving.value = false;
    if (!answer) {
        error.value = 'Could not save the structure.';
        return;
    }
    editing.value = null;
    await load();
}

/** "Seen now": the same details, a fresh time stamp in the log. */
async function seenNow(structure: TStructure): Promise<void> {
    startStructure(structure);
    editing.value = structure.id;
    await saveStructure();
}

/** Patch 57: a D-scan, fit, note or screenshot added by mistake. */
const confirmingDelete = ref<number | null>(null);
async function removeEntry(entry: TEntry): Promise<void> {
    // First click arms it ("Sure?"), the second deletes (no browser pop-up: it blocks the app window).
    if (confirmingDelete.value !== entry.id) {
        confirmingDelete.value = entry.id;
        return;
    }
    confirmingDelete.value = null;
    await jsonFetch(SystemIntelController.destroyEntry({ mapSolarsystem: mapSolarsystemId, entry: entry.id }).url, 'DELETE');
    await load();
}

async function removeStructure(structure: TStructure): Promise<void> {
    await jsonFetch(SystemIntelController.destroyStructure({ mapSolarsystem: mapSolarsystemId, structure: structure.id }).url, 'DELETE');
    await load();
}

/** 28 Dec: whose farm a corporation or alliance is, as linked on this map. */
const groupOf = (name: string | null): string | null => (name ? (intel.value?.groups?.[name.toLowerCase()] ?? null) : null);
async function linkGroup(member: string, group: string | null): Promise<void> {
    if (!mapSlug) return;
    const answer = await jsonFetch<{ groups: Record<string, string> }>(WatchBoardController.linkGroup(mapSlug).url, 'PUT', { member, group });
    if (!answer) {
        error.value = 'Could not save the link.';
        return;
    }
    await load();
}

// --- D-scan, fit, note, screenshot --------------------------------------------

const adding = ref<'dscan' | 'fit' | 'note' | 'screenshot' | null>(null);
const entryText = ref('');
const entryStructure = ref<number | null>(null);
const caption = ref('');
const image = ref<File | null>(null);
const imagePreview = computed(() => (image.value ? URL.createObjectURL(image.value) : null));

function startEntry(kind: 'dscan' | 'fit' | 'note' | 'screenshot', structureId: number | null = null): void {
    adding.value = kind;
    entryText.value = '';
    caption.value = '';
    image.value = null;
    entryStructure.value = structureId;
}

// --- Small window, paste anywhere (patch 57) ----------------------------------

const root = ref<HTMLElement | null>(null);
const { width } = useElementSize(root);
const compact = computed(() => width.value > 0 && width.value < 640);
const tab = ref<'summary' | 'structures' | 'scans' | 'log'>('summary');
const shows = (part: 'who' | 'structures' | 'add' | 'log') => {
    if (!compact.value) return true;
    if (part === 'who') return tab.value === 'summary';
    if (part === 'structures') return tab.value === 'summary' || tab.value === 'structures';
    if (part === 'add') return tab.value === 'scans';
    return tab.value === 'log' || tab.value === 'scans';
};
const shownEntries = computed(() => {
    const entries = intel.value?.entries ?? [];
    return compact.value && tab.value === 'scans' ? entries.filter((entry) => entry.kind !== 'structure' && entry.kind !== 'note') : entries;
});
const scanCount = computed(() => (intel.value?.entries ?? []).filter((entry) => entry.kind === 'dscan' || entry.kind === 'fit' || entry.kind === 'screenshot').length);

const tabs = computed<{ value: 'summary' | 'structures' | 'scans' | 'log'; label: string }[]>(() => [
    { value: 'summary', label: 'Summary' },
    { value: 'structures', label: `Structures ${intel.value?.structures.length ?? 0}` },
    { value: 'scans', label: `Scans ${scanCount.value}` },
    { value: 'log', label: 'Log' },
]);

const notice = ref<string | null>(null);
let noticeTimer: ReturnType<typeof setTimeout> | null = null;
function tell(message: string): void {
    notice.value = message;
    if (noticeTimer) clearTimeout(noticeTimer);
    noticeTimer = setTimeout(() => (notice.value = null), 6000);
}

/** A bare name was pasted: which structure is it? */
const askKind = ref<string | null>(null);
const askOwner = ref<string | null>(null);

async function importText(text: string): Promise<void> {
    const answer = await jsonFetch<{ added: number[]; updated: number[]; news?: string[] }>(SystemIntelController.importStructures(mapSolarsystemId).url, 'POST', { text });
    if (!answer) {
        error.value = 'Could not add the structures.';
        return;
    }
    const parts = [answer.added.length ? `${answer.added.length} added` : null, answer.updated.length ? `${answer.updated.length} seen again` : null].filter(Boolean);
    tell(answer.news?.length ? `${answer.news.join('. ')}.` : parts.length ? `Structures: ${parts.join(', ')}.` : 'No structures in what you pasted.');
    await load();
}

async function addNamed(kind: string): Promise<void> {
    const name = askKind.value;
    if (!name) return;
    askKind.value = null;
    const answer = await jsonFetch(SystemIntelController.storeStructure(mapSolarsystemId).url, 'POST', { kind, name, owner: askOwner.value, state: 'online' });
    if (!answer) {
        error.value = 'Could not add the structure.';
        return;
    }
    tell(`Added ${KIND_LABELS[kind] ?? kind} "${name}".`);
    await load();
}

async function onPaste(event: ClipboardEvent): Promise<void> {
    const file = [...(event.clipboardData?.files ?? [])].find((candidate) => candidate.type.startsWith('image/'));
    if (adding.value === 'screenshot') {
        if (file) image.value = file;
        return;
    }
    const target = event.target as HTMLElement | null;
    if (!canEdit.value || !intel.value || (target && (target.tagName === 'TEXTAREA' || target.tagName === 'INPUT' || target.isContentEditable))) return;

    if (file) {
        event.preventDefault();
        startEntry('screenshot');
        image.value = file;
        await saveEntry();
        tell('Screenshot saved.');
        return;
    }
    const text = event.clipboardData?.getData('text/plain') ?? '';
    const read = readCopiedText(text);
    if (read.kind === 'other') return;
    event.preventDefault();
    if (read.kind === 'dscan') {
        startEntry('dscan');
        entryText.value = text;
        await saveEntry();
        tell(read.structures ? `D-scan saved, ${read.structures} structure${read.structures === 1 ? '' : 's'} in it.` : 'D-scan saved.');
    } else if (read.kind === 'structures') {
        await importText(text);
    } else {
        // Show Info gives the owner in brackets; with its "Citadel - Fortizar" line too, no question.
        askKind.value = read.name;
        askOwner.value = read.owner;
        if (read.structureKind) await addNamed(read.structureKind);
    }
}
useEventListener(() => (open.value ? document : null), 'paste', (event: ClipboardEvent) => void onPaste(event));

/**
 * Patch 58: with the intel window open, a structure's name copied in EVE (Show Info, a chat link)
 * comes straight here from the app and asks what type it is; structures the app added from a
 * D-scan or overview copy show up without reopening.
 */
useEventListener(
    () => (open.value ? window : null),
    APP_COPY_EVENT,
    (raw: Event) => {
        const copy = (raw as CustomEvent<TAppScan>).detail;
        if (!copy || !canEdit.value || !intel.value) return;
        // A copied chat link goes in by itself (useDesktopAppScans); this only shows it.
        if (hasStructureLink(copy.text)) {
            setTimeout(() => void load(), 1500);
            return;
        }
        const read = readCopiedText(copy.text);
        if (read.kind !== 'name') return;
        askKind.value = read.name;
        askOwner.value = read.owner;
        tab.value = 'summary';
    },
);
useEventListener(
    () => (open.value ? window : null),
    APP_INTEL_EVENT,
    () => setTimeout(() => void load(), 1500),
);
function onPick(event: Event): void {
    image.value = (event.target as HTMLInputElement).files?.[0] ?? null;
}

async function saveEntry(): Promise<void> {
    saving.value = true;
    let ok = false;
    if (adding.value === 'screenshot') {
        if (!image.value) {
            saving.value = false;
            return;
        }
        const body = new FormData();
        body.append('image', image.value);
        if (caption.value.trim()) body.append('caption', caption.value.trim());
        if (entryStructure.value) body.append('intel_structure_id', String(entryStructure.value));
        const token = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
        try {
            const response = await fetch(SystemIntelController.storeScreenshot(mapSolarsystemId).url, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-XSRF-TOKEN': token ? decodeURIComponent(token[1]) : '', ...driverHeaders() },
                body,
            });
            ok = response.ok;
        } catch {
            ok = false;
        }
    } else if (adding.value && entryText.value.trim()) {
        ok = Boolean(
            await jsonFetch(SystemIntelController.storeEntry(mapSolarsystemId).url, 'POST', {
                kind: adding.value,
                body: entryText.value,
                intel_structure_id: entryStructure.value,
            }),
        );
    }
    saving.value = false;
    if (!ok) {
        error.value = 'Could not save it.';
        return;
    }
    adding.value = null;
    await load();
}

const PLACEHOLDERS: Record<string, string> = {
    dscan: 'Paste the D-scan window here (select all, Ctrl+C in EVE)',
    fit: 'Paste a ship scan or the fitting (one module per line)',
    note: 'What you saw: who, how many, what they fly, anything that matters later',
};
const KIND_BADGES: Record<string, string> = {
    structure: 'bg-red-900/60 text-red-100',
    dscan: 'bg-sky-900/60 text-sky-100',
    fit: 'bg-violet-900/60 text-violet-100',
    screenshot: 'bg-amber-900/60 text-amber-100',
    note: 'bg-neutral-700 text-neutral-100',
    local: 'bg-orange-900/60 text-orange-100',
};
</script>

<template>
    <Dialog v-model:open="open">
        <DialogScrollContent local class="w-[min(1180px,96vw)] max-w-[min(1180px,96vw)] gap-3 p-4 sm:max-w-[min(1180px,96vw)]">
            <div ref="root" class="flex min-w-0 flex-col gap-3">
            <div class="flex flex-wrap items-baseline gap-2 pr-8">
                <DialogTitle class="text-base">Intel · {{ systemLabel }}</DialogTitle>
                <DialogDescription class="text-xs">{{ compact ? 'Paste a D-scan, overview rows, a name or a screenshot.' : 'Structures, scans and screenshots, kept for good. Paste a D-scan, overview rows, a structure name or a screenshot anywhere here.' }}</DialogDescription>
            </div>

            <div v-if="compact && intel" class="flex flex-wrap gap-1" role="tablist" aria-label="Intel parts">
                <button
                    v-for="part in tabs"
                    :key="part.value"
                    type="button"
                    role="tab"
                    :aria-selected="tab === part.value"
                    class="rounded-full border px-2.5 py-1 text-xs"
                    :class="tab === part.value ? 'border-red-800 bg-red-950 font-semibold text-red-100' : 'border-border text-muted-foreground'"
                    @click="tab = part.value"
                >
                    {{ part.label }}
                </button>
            </div>

            <p v-if="notice" class="rounded bg-green-950/60 px-2 py-1 text-xs text-green-200" role="status">{{ notice }}</p>
            <div v-if="askKind" class="flex flex-col gap-2 rounded-md border-2 border-red-700 bg-red-950/40 p-2 text-xs shadow-lg shadow-red-950/50" role="dialog" aria-label="Which structure is it?">
                <span>What is <b>{{ askKind }}</b><template v-if="askOwner"> ({{ askOwner }})</template>?</span>
                <div class="flex flex-wrap gap-1">
                    <button
                        v-for="kind in intel?.kinds ?? []"
                        :key="kind"
                        type="button"
                        class="rounded border border-border px-2 py-1 hover:border-red-600 hover:bg-red-950"
                        @click="addNamed(kind)"
                    >
                        {{ KIND_LABELS[kind] ?? kind }}
                    </button>
                    <button type="button" class="rounded px-2 py-1 text-muted-foreground" @click="askKind = null">Cancel</button>
                </div>
            </div>

            <p v-if="error" class="rounded bg-red-950/60 px-2 py-1 text-xs text-red-200">{{ error }}</p>
            <p v-if="loading && !intel" class="text-xs text-muted-foreground">Loading…</p>

            <div v-if="intel" class="grid gap-4" :class="compact ? '' : 'lg:grid-cols-2'">
                <!-- Left: who lives here, structures -->
                <div class="flex min-w-0 flex-col gap-4">
                    <section v-if="shows('who')" class="flex flex-col gap-2">
                        <h3 class="text-[11px] font-semibold tracking-wider text-muted-foreground uppercase">
                            Who lives here <span class="font-normal normal-case">· {{ (intel.intelligence ?? intel.assessment).kills }} kills since {{ (intel.intelligence ?? intel.assessment).since }}</span>
                        </h3>
                        <!-- Patch 58: residents / hunters / passers with the evidence, never counting us -->
                        <SystemIntelligence
                            v-if="intel.intelligence"
                            :intel="intel.intelligence"
                            :solarsystem-id="intel.solarsystem_id"
                            :groups="intel.groups"
                            :group-names="intel.group_names"
                            :suggested-group="intel.suggested_group"
                            :can-link="canEdit && Boolean(mapSlug)"
                            @link="linkGroup"
                        />
                    </section>

                    <section v-if="shows('structures')" class="flex flex-col gap-2">
                        <div class="flex items-center gap-2">
                            <h3 class="text-[11px] font-semibold tracking-wider text-muted-foreground uppercase">Structures</h3>
                            <span class="rounded-full bg-muted px-2 text-[11px]">{{ intel.structures.length }}</span>
                            <div class="flex-1" />
                            <button v-if="canEdit && editing === null" type="button" class="rounded bg-red-800 px-2 py-1 text-xs font-semibold text-red-50 hover:bg-red-700" @click="startStructure(null)">
                                + Structure / POS
                            </button>
                        </div>

                        <form v-if="editing !== null" class="flex flex-col gap-2 rounded-md border border-red-900/70 bg-muted/30 p-3 text-xs" @submit.prevent="saveStructure">
                            <div class="flex flex-wrap gap-1">
                                <button
                                    v-for="kind in intel.kinds"
                                    :key="kind"
                                    type="button"
                                    class="rounded border px-2 py-1"
                                    :class="form.kind === kind ? 'border-red-600 bg-red-950 text-red-100' : 'border-border text-muted-foreground'"
                                    @click="form.kind = kind"
                                >
                                    {{ KIND_LABELS[kind] ?? kind }}
                                </button>
                            </div>
                            <div class="grid gap-2 sm:grid-cols-2">
                                <label class="flex flex-col gap-1 text-muted-foreground">Name<input v-model="form.name" class="rounded border border-border bg-background px-2 py-1 text-foreground" /></label>
                                <label class="flex flex-col gap-1 text-muted-foreground">Owner (corp / alliance)<input v-model="form.owner" class="rounded border border-border bg-background px-2 py-1 text-foreground" /></label>
                                <label class="flex flex-col gap-1 text-muted-foreground">Where (planet, moon)<input v-model="form.location" class="rounded border border-border bg-background px-2 py-1 text-foreground" /></label>
                                <label class="flex flex-col gap-1 text-muted-foreground">Vulnerable window<input v-model="form.vulnerable_window" placeholder="Sun 19:00 – 22:00" class="rounded border border-border bg-background px-2 py-1 text-foreground" /></label>
                            </div>
                            <div class="flex flex-wrap gap-1">
                                <button
                                    v-for="state in intel.states"
                                    :key="state"
                                    type="button"
                                    class="rounded border px-2 py-1"
                                    :class="form.state === state ? 'border-amber-500 bg-amber-950 text-amber-100' : 'border-border text-muted-foreground'"
                                    @click="pickState(state)"
                                >
                                    {{ STATE_LABELS[state] ?? state }}
                                </button>
                            </div>
                            <StructureTimerInput :key="String(editing)" v-if="!TIMERLESS_STATES.includes(form.state)" v-model="form.timer_at" @unread="(unread) => (timerUnread = unread)" />
                            <label class="flex flex-col gap-1 text-muted-foreground"
                                >Fit (paste a scan or the fitting)<textarea v-model="form.fit" rows="4" class="rounded border border-border bg-background px-2 py-1 font-mono text-foreground"
                            /></label>
                            <label class="flex flex-col gap-1 text-muted-foreground">Note<input v-model="form.note" class="rounded border border-border bg-background px-2 py-1 text-foreground" /></label>
                            <div class="flex items-center gap-2">
                                <span class="text-[11px] text-muted-foreground">Saved now, in the log; older versions stay in the log.</span>
                                <div class="flex-1" />
                                <button type="button" class="rounded border border-border px-3 py-1" @click="editing = null">Cancel</button>
                                <button type="submit" :disabled="saving || timerUnread" class="rounded bg-red-700 px-3 py-1 font-semibold text-white disabled:opacity-50">Save</button>
                            </div>
                        </form>

                        <p v-if="!intel.structures.length && editing === null" class="text-xs text-muted-foreground">None noted yet.</p>
                        <p v-if="canEdit && editing === null" class="text-[11px] text-muted-foreground">
                            Put a structure's link in any chat, right-click it → Copy: its number comes along, so renames, new owners and its age show here.
                        </p>
                        <div v-for="structure in intel.structures" :key="structure.id" class="flex flex-col gap-1 rounded-md border border-border bg-muted/30 p-2 text-xs">
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="font-semibold">{{ KIND_LABELS[structure.kind] ?? structure.kind }}</span>
                                <span v-if="structure.name">{{ structure.name }}</span>
                                <span class="rounded px-1.5 text-[11px] font-semibold" :class="STATE_CLASSES[structure.state]">{{ STATE_LABELS[structure.state] ?? structure.state }}</span>
                                <div class="flex-1" />
                                <span class="text-[11px] text-muted-foreground">seen {{ ago(structure.seen_at) }}<template v-if="structure.updated_by_name"> · {{ structure.updated_by_name }}</template></span>
                            </div>
                            <div class="flex flex-wrap gap-x-3 text-muted-foreground">
                                <span v-if="structure.owner">Owner <b class="text-foreground">{{ structure.owner }}</b><template v-if="groupOf(structure.owner)"> · {{ groupOf(structure.owner) }}</template></span>
                                <span v-if="structure.age" :title="`Number ${structure.eve_id}. Numbers go up over time, so this is about when it was put up${structure.age.close ? '' : ' (within some months)'}.`">Built about {{ builtText(structure.age) }}</span>
                                <span v-if="structure.location">{{ structure.location }}</span>
                                <span v-if="structure.vulnerable_window">Vulnerable <b class="text-amber-300">{{ structure.vulnerable_window }}</b></span>
                                <span v-if="structure.timer_at">Timer ends <b class="text-amber-300">{{ eveTimerText(structure.timer_at) }} EVE</b> · {{ yourTime(structure.timer_at) }} your time · {{ timerLeft(structure.timer_at) }}</span>
                                <span v-if="timerEnded(structure)" class="text-red-300">Timer's over: is it still there?</span>
                                <span v-else-if="isStale(structure)" class="text-amber-300">Not seen for {{ ago(structure.seen_at).replace(' ago', '') }}: check it</span>
                                <span v-if="structure.fit">Fit: {{ structure.fit.split('\n').filter(Boolean).length }} modules</span>
                            </div>
                            <p v-if="structure.note" class="text-muted-foreground">{{ structure.note }}</p>
                            <div v-if="canEdit" class="flex flex-wrap gap-1">
                                <button type="button" class="rounded border border-border px-2 py-0.5 hover:bg-muted" @click="seenNow(structure)">Seen now</button>
                                <button type="button" class="rounded border border-border px-2 py-0.5 hover:bg-muted" @click="timing === structure.id ? (timing = null) : startTimer(structure)">Timer</button>
                                <button type="button" class="rounded border border-border px-2 py-0.5 hover:bg-muted" @click="startStructure(structure)">Edit</button>
                                <button type="button" class="rounded border border-border px-2 py-0.5 hover:bg-muted" @click="startEntry('fit', structure.id)">Fit</button>
                                <button type="button" class="rounded border border-border px-2 py-0.5 hover:bg-muted" @click="startEntry('screenshot', structure.id)">Screenshot</button>
                                <button type="button" class="rounded border border-border px-2 py-0.5 text-red-300 hover:bg-red-950" @click="removeStructure(structure)">Remove</button>
                            </div>
                            <form v-if="timing === structure.id" class="flex flex-wrap items-end gap-1" @submit.prevent>
                                <StructureTimerInput v-model="form.timer_at" class="min-w-60 flex-1" />
                                <button type="button" :disabled="saving || !form.timer_at" class="rounded border border-amber-700 px-2 py-1 text-amber-100 disabled:opacity-40" @click="saveTimer('armor_timer')">Armor</button>
                                <button type="button" :disabled="saving || !form.timer_at" class="rounded border border-red-700 px-2 py-1 text-red-100 disabled:opacity-40" @click="saveTimer('hull_timer')">Hull</button>
                            </form>
                        </div>
                    </section>
                </div>

                <!-- Right: add scans / screenshots / notes, and the log -->
                <div class="flex min-w-0 flex-col gap-4">
                    <section v-if="canEdit && shows('add')" class="flex flex-col gap-2">
                        <div class="flex flex-wrap items-center gap-1">
                            <h3 class="mr-1 text-[11px] font-semibold tracking-wider text-muted-foreground uppercase">Add</h3>
                            <button type="button" class="rounded border border-border px-2 py-1 text-xs hover:bg-muted" @click="startEntry('dscan')">D-scan</button>
                            <button type="button" class="rounded border border-border px-2 py-1 text-xs hover:bg-muted" @click="startEntry('fit')">Fit</button>
                            <button type="button" class="rounded border border-border px-2 py-1 text-xs hover:bg-muted" @click="startEntry('screenshot')">Screenshot</button>
                            <button type="button" class="rounded border border-border px-2 py-1 text-xs hover:bg-muted" @click="startEntry('note')">Note</button>
                        </div>
                        <form v-if="adding" class="flex flex-col gap-2 rounded-md border border-border bg-muted/30 p-3 text-xs" @submit.prevent="saveEntry">
                            <template v-if="adding === 'screenshot'">
                                <div class="flex flex-wrap items-center gap-2">
                                    <input type="file" accept="image/png,image/jpeg,image/webp,image/gif" class="text-xs" @change="onPick" />
                                    <span class="text-muted-foreground">or paste an image here (Ctrl+V)</span>
                                </div>
                                <img v-if="imagePreview" :src="imagePreview" alt="Screenshot to save" class="max-h-48 rounded border border-border object-contain" />
                                <input v-model="caption" placeholder="What it shows (e.g. Fortizar location at planet IV)" class="rounded border border-border bg-background px-2 py-1" />
                            </template>
                            <textarea v-else v-model="entryText" rows="6" :placeholder="PLACEHOLDERS[adding]" class="rounded border border-border bg-background px-2 py-1 font-mono" />
                            <label v-if="intel.structures.length && adding !== 'dscan'" class="flex items-center gap-2 text-muted-foreground"
                                >For
                                <select v-model="entryStructure" class="rounded border border-border bg-background px-1 py-0.5 text-foreground">
                                    <option :value="null">the system</option>
                                    <option v-for="structure in intel.structures" :key="structure.id" :value="structure.id">{{ structureName(structure.id) }}</option>
                                </select>
                            </label>
                            <div class="flex justify-end gap-2">
                                <button type="button" class="rounded border border-border px-3 py-1" @click="adding = null">Cancel</button>
                                <button type="submit" :disabled="saving" class="rounded bg-red-700 px-3 py-1 font-semibold text-white disabled:opacity-50">Save</button>
                            </div>
                        </form>
                    </section>

                    <section v-if="shows('log')" class="flex flex-col gap-2">
                        <h3 class="text-[11px] font-semibold tracking-wider text-muted-foreground uppercase">Log <span class="font-normal normal-case">· kept for good</span></h3>
                        <p v-if="!shownEntries.length" class="text-xs text-muted-foreground">Nothing yet.</p>
                        <div v-for="entry in shownEntries" :key="entry.id" class="flex flex-col gap-1 border-b border-border/50 pb-2 text-xs">
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="font-mono text-muted-foreground">{{ eveTime(entry.created_at) }}</span>
                                <span class="rounded px-1.5 text-[10px] font-semibold uppercase" :class="KIND_BADGES[entry.kind]">{{ entry.kind === 'dscan' ? 'D-scan' : entry.kind }}</span>
                                <span v-if="entry.author_name" class="text-muted-foreground">{{ entry.author_name }}</span>
                                <span v-if="structureName(entry.intel_structure_id) && entry.kind !== 'structure'" class="text-muted-foreground">· {{ structureName(entry.intel_structure_id) }}</span>
                                <button
                                    v-if="canEdit && entry.kind !== 'structure'"
                                    type="button"
                                    class="ml-auto rounded px-1.5 text-[11px] text-muted-foreground hover:bg-red-950 hover:text-red-200"
                                    :aria-label="`Delete this ${entry.kind === 'dscan' ? 'D-scan' : entry.kind}`"
                                    @click="removeEntry(entry)"
                                >
                                    {{ confirmingDelete === entry.id ? 'Sure? Delete' : 'Delete' }}
                                </button>
                            </div>
                            <template v-if="entry.kind === 'dscan' && entry.data">
                                <ScanSummary v-if="entry.data.classes" :scan="entry.data" />
                                <span class="text-muted-foreground"
                                    >{{ entry.data.objects }} objects<template v-if="entry.data.on_grid"> · {{ entry.data.on_grid }} on grid</template>:
                                    {{ (entry.data.types ?? []).slice(0, 12).map((type) => `${type.count}× ${type.type}`).join(', ') }}</span
                                >
                                <details>
                                    <summary class="cursor-pointer text-muted-foreground">The whole scan</summary>
                                    <pre class="max-h-60 overflow-auto font-mono whitespace-pre-wrap">{{ entry.body }}</pre>
                                </details>
                            </template>
                            <LocalSummary v-else-if="entry.kind === 'local' && entry.data" short :scan="entry.data as unknown as TLocalScan" />
                            <pre v-else-if="entry.kind === 'fit'" class="font-mono whitespace-pre-wrap">{{ entry.body }}</pre>
                            <a v-else-if="entry.kind === 'screenshot' && entry.image_url" :href="entry.image_url" target="_blank" rel="noopener" class="flex flex-col gap-1">
                                <img :src="entry.image_url" :alt="entry.body || 'Screenshot'" class="max-h-56 self-start rounded border border-border object-contain" loading="lazy" />
                                <span v-if="entry.body" class="text-muted-foreground">{{ entry.body }}</span>
                            </a>
                            <span v-else class="whitespace-pre-wrap">{{ entry.body }}</span>
                        </div>
                    </section>
                </div>
            </div>
            </div>
        </DialogScrollContent>
    </Dialog>
</template>
