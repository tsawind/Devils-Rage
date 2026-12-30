<script setup lang="ts">
import MapCameraClientController from '@/actions/App/Http/Controllers/MapCameraClientController';
import MapCameraController from '@/actions/App/Http/Controllers/MapCameraController';
import MapCameraEventController from '@/actions/App/Http/Controllers/MapCameraEventController';
import { Button } from '@/components/ui/button';
import { useOnClient } from '@/composables/useOnClient';
import useUser from '@/composables/useUser';
import { getUserChannelName } from '@/const/channels';
import { CameraControlEvent, CameraDirectEvent, CameraWantedEvent } from '@/const/events';
import AppLayout from '@/layouts/AppLayout.vue';
import SeoHead from '@/layouts/SeoHead.vue';
import { BoxCamera, ClientRecorder, SoundEar, startBeat, type TBoxRect, type TDetectMode, type THit, type THitKind } from '@/lib/cameras/broadcaster';
import { QUALITY, type TQuality, type TRelayPass } from '@/lib/cameras/rtc';
import { appCaptures, appClientFeed, appClip, appEveWindows, appStill, appWatch, appWatches, watchEntry, type TAppFeed, type TAppWindow, type TFeedStatus, type TWatchList } from '@/lib/cameras/appCapture';
import { boxesOf, readBoxes } from '@/lib/cameras/clientBoxes';
import { BACK_MS, ClientPresence } from '@/lib/cameras/presence';
import { clientOfWindowLabel, DEFAULT_STRICTNESS, defaultSetup } from '@/lib/cameras/setups';
import { appActive, appClients, appClosesCameraWindow, appAudioErrors, appHasClientAudio, appWindows, closeAppCameraWindow, appLevels, learnFromClient, listenToClients, onAppHeard, onAppLearned, playingClient, refreshAppClients } from '@/lib/cameras/appAudio';
import { appSignal, inDesktopApp } from '@/lib/desktopApp';
import { formFetch, jsonFetch, jsonFetchWhy } from '@/lib/jsonFetch';
import { Monitor, Play, Pause, Plus, Square, Trash2, Video } from 'lucide-vue-next';
import { useEcho } from '@laravel/echo-vue';
import { computed, markRaw, nextTick, onBeforeUnmount, onMounted, reactive, ref, shallowRef, watch } from 'vue';

/**
 * Patch 62: "Share a camera". Pick an EVE window (or the whole screen, which can bring its
 * sound), draw boxes on it (the hole in space, the overview, local, a structure) and each box
 * becomes a camera on the map. The hole watch looks for jumps in a box and tells the map.
 * Keep this tab open in its own window (behind EVE is fine; minimised isn't).
 *
 * The see-through frame you lay over the overview comes with the desktop app; here the box
 * is drawn on the picture.
 */
type TPlace = { id: number; name: string };
const props = defineProps<{
    map: { id: number; slug: string; name: string };
    places: { systems: TPlace[]; connections: TPlace[]; holes?: TPlace[] };
    characters: (TPlace & { online?: boolean })[];
    share_links: { id: number; label: string | null; access: string; expires_at: string | null; permanent: boolean }[];
}>();

type TKind = 'hole' | 'structure' | 'other' | 'pi' | 'screen' | 'watch';
/** Patch 62f: a camera (streamed), a watch area (only watches and reports) or a hide area (blacked out). */
type TRole = 'camera' | 'watch' | 'hide';
type TBox = TBoxRect & {
    role?: TRole;
    /** Watch areas: 1 (only big changes) … 10 (the slightest). */
    sensitivity?: number;
    /** Patch 62l: 1 (the slightest change) … 10 (only a clear one); watch areas start at 10. */
    strictness?: number;
    /** Patch 62l: starts when the client's camera is turned on (default yes). */
    auto?: boolean;
    /** Patch 62m: cameras: stream only while someone watches (default yes for new ones). */
    onDemand?: boolean;
    key: string;
    name: string;
    kind: TKind;
    quality: TQuality;
    /** 'c:<pipe id>', 's:<system id>' or '' */
    pin: string;
    guests: number[];
    detect: TDetectMode;
    listen: boolean;
    /** Patch 62d: in the desktop app, whose client's own sound this box listens to. */
    client?: string;
    /** Patch 73: no alerts while you're on this client (in front, or left it under 3 s ago). */
    quietWhenFront?: boolean;
};
type TRun = {
    camera: BoxCamera;
    id: number;
    /** Patch 62m: 'standby' = watching and recording here, streaming only while someone watches. */
    state: 'starting' | 'live' | 'paused' | 'reconnecting' | 'failed' | 'standby';
    error: string | null;
    hits: number;
    /** Patch 62e: hits by kind (activation / appeared / vanished). */
    kinds: Record<string, number>;
    lastHit: string | null;
};

const WATCHES: { value: TDetectMode; label: string; hint: string }[] = [
    { value: 'flash', label: 'Hole wobble / flash', hint: 'A small box tight around the wormhole in space: a jump makes it wobble.' },
    { value: 'rows', label: 'Overview: ships in / out', hint: 'A box over the overview list only (not its tabs or header).' },
    { value: 'scan', label: 'Probe scanner: results change', hint: 'A box over the probe scanner’s results list.' },
    { value: 'local', label: 'Local: pilots in / out', hint: 'A box over local’s member list.' },
];
const roleOf = (box: TBox): TRole => box.role ?? 'camera';
const ROLE_CHOICES: { role: TRole; label: string; hint: string }[] = [
    { role: 'camera', label: '📹 Camera', hint: 'Streamed to the map and recorded' },
    { role: 'watch', label: '👁 Trigger', hint: 'Not streamed: watches the hole, overview, probe scanner or local for a change and reports it' },
    { role: 'hide', label: '⬛ Hide area', hint: 'Blacked out of every camera, still and clip' },
];
/** Patch 62f: what gets drawn when you drag on empty picture. */
const drawRole = ref<TRole>('camera');

const KINDS: { value: TKind; label: string; detect: TDetectMode }[] = [
    { value: 'hole', label: 'Hole (in space)', detect: 'flash' },
    { value: 'other', label: 'Overview / local', detect: 'rows' },
    { value: 'structure', label: 'Structure', detect: 'off' },
    { value: 'pi', label: 'PI (planet)', detect: 'off' },
    { value: 'screen', label: 'Whole picture', detect: 'off' },
];
const BOXES_KEY = `camera-boxes-${props.map.id}`;

/**
 * Patch 62g: several EVE windows on one page, one per client. Each window's boxes belong to its
 * client (read from the window title "EVE - <name>"), and in the app they listen to that
 * client's sound only, so one PC can watch several holes with several clients.
 */
type TSource = { key: string; client: string; kind: 'window' | 'screen'; stream: MediaStream; label: string; guessed?: boolean };
const sources = shallowRef<TSource[]>([]);
const currentKey = ref<string | null>(null);
const currentSource = computed(() => sources.value.find((item) => item.key === currentKey.value) ?? sources.value[0] ?? null);
const source = computed(() => currentSource.value?.stream ?? null);
const sourceKind = computed(() => currentSource.value?.kind ?? null);
const videos = new Map<string, HTMLVideoElement>();
function setVideo(item: TSource, element: unknown): void {
    if (!(element instanceof HTMLVideoElement)) return;
    videos.set(item.key, element);
    if (element.srcObject !== item.stream) {
        element.srcObject = item.stream;
        void element.play().catch(() => undefined);
    }
}
/** "EVE - LuigiSquirrel" (the shared window's title) → "LuigiSquirrel". */
function clientFromStream(stream: MediaStream): string | null {
    const label = stream.getVideoTracks()[0]?.label ?? '';
    const match = label.match(/EVE\s*-\s*(.+)$/);
    return match ? match[1].trim() : null;
}
/**
 * Patch 62i: which client a newly shared window is. Chrome / the app name the picture
 * "window:1234:0", not "EVE - Name", so the name came from the character menu and every
 * window got the same one (a second window replaced the first). Now: the window title when
 * there is one, else the first client (app) or character not shared yet; the tab's menu fixes it.
 */
function nameForWindow(stream: MediaStream, kind: 'window' | 'screen'): { client: string; guessed: boolean } {
    const titled = clientFromStream(stream);
    if (titled) return { client: titled, guessed: false };
    if (kind === 'screen') return { client: 'Screen', guessed: false };
    // Patch 62l: the app knows each EVE window's handle, and the browser names the shared
    // window by it: the client for sure.
    const known = clientOfWindowLabel(stream.getVideoTracks()[0]?.label ?? '', appWindows.value);
    if (known) return { client: known, guessed: false };
    const taken = new Set(sources.value.map((item) => item.client));
    const choices = [...appClients.value, characterName(), ...props.characters.map((character) => character.name)].filter(Boolean);
    return { client: choices.find((name) => !taken.has(name)) ?? `Window ${sources.value.length + 1}`, guessed: true };
}
/** Names a tab can be set to: the app's EVE clients and your characters. */
const clientChoices = computed(() => [...new Set([...appClients.value, ...props.characters.map((character) => character.name)])]);
/**
 * Patch 62l: picking which client a window is switches to that client's setup (its own boxes,
 * or the standard one the first time). 62g–k moved the boxes over instead, which mixed two
 * clients' setups into one.
 */
function renameSource(item: TSource, client: string): void {
    if (!client || client === item.client || sources.value.some((other) => other.client === client)) return;
    for (const box of boxes.value.filter((candidate) => candidate.client === item.client)) void stopBox(box);
    sources.value = sources.value.map((other) => (other.key === item.key ? { ...other, client, guessed: false } : other));
    if (!boxes.value.some((box) => box.client === client)) applyDefaultSetup(client);
    selected.value = boxes.value.find((box) => box.client === client)?.key ?? selected.value;
    setUpEar();
    if (rememberedOn()[client]) void setClientOn(client, true);
}

/** Patch 62l: the standard setup for a client shared the first time (or started over). */
function applyDefaultSetup(client: string): void {
    for (const template of defaultSetup()) {
        boxes.value.push({
            ...template,
            key: Math.random().toString(36).slice(2, 10),
            quality: '480p2',
            onDemand: true,
            pin: '',
            guests: [],
            client,
        });
    }
    selected.value = boxes.value.find((box) => box.client === client)?.key ?? selected.value;
}
const sourceOf = (box: TBox): TSource | null => sources.value.find((item) => item.client === box.client) ?? null;
/**
 * The boxes of the window on show. Patch 62k: each client keeps its own boxes; boxes from
 * before windows had owners no longer join whichever window comes first (that mixed two
 * clients' setups together): they wait in "Boxes from before" until you give them a home.
 */
const visibleBoxes = computed(() => boxes.value.filter((box) => box.client && box.client === currentSource.value?.client));
const homelessBoxes = computed(() => boxes.value.filter((box) => !box.client));
function adoptHomeless(): void {
    const client = currentSource.value?.client;
    if (!client) return;
    for (const box of boxes.value) {
        if (!box.client) box.client = client;
    }
}
function dropHomeless(): void {
    boxes.value = boxes.value.filter((box) => box.client);
}
/** Patch 62k: this window's boxes all go (two clicks), to set it up again from nothing. */
const startingOver = ref(false);
function startOver(): void {
    const client = currentSource.value?.client;
    if (!client) return;
    if (!startingOver.value) {
        startingOver.value = true;
        setTimeout(() => (startingOver.value = false), 4000);
        return;
    }
    startingOver.value = false;
    for (const box of boxes.value.filter((item) => item.client === client)) void stopBox(box);
    boxes.value = boxes.value.filter((box) => box.client !== client);
    applyDefaultSetup(client);
}
const audioTrack = computed(() => source.value?.getAudioTracks()[0] ?? null);
const characterId = ref<number | null>(props.characters[0]?.id ?? null);
const error = ref<string | null>(null);

function loadBoxes(): TBox[] {
    try {
        const stored = JSON.parse(window.localStorage.getItem(BOXES_KEY) ?? '[]');
        return Array.isArray(stored) ? (stored as TBox[]) : [];
    } catch {
        return [];
    }
}
const boxes = ref<TBox[]>(loadBoxes());
watch(
    boxes,
    (value) => {
        try {
            window.localStorage.setItem(BOXES_KEY, JSON.stringify(value));
        } catch {
            // Remembered for this visit only.
        }
    },
    { deep: true },
);
const selected = ref<string | null>(boxes.value[0]?.key ?? null);
const runs = reactive(new Map<string, TRun>());

// ---- The picture --------------------------------------------------------------------------
/**
 * Patch 62n: the clients shared last time, so after closing this window (or the app) they come
 * back with a click each (the browser always asks which window; it can't pick one by itself).
 */
const SHARED_KEY = `camera-shared-${props.map.id}`;
function loadShared(): string[] {
    try {
        const stored = JSON.parse(window.localStorage.getItem(SHARED_KEY) ?? '[]');
        return Array.isArray(stored) ? stored.map(String) : [];
    } catch {
        return [];
    }
}
watch(
    () => sources.value.filter((item) => item.kind === 'window').map((item) => item.client),
    (clients) => {
        try {
            window.localStorage.setItem(SHARED_KEY, JSON.stringify(clients));
        } catch {
            // Remembered for this visit only.
        }
    },
);
/** Shared before, not shared yet this time. */
const loadSharedOnce = loadShared();
const toShareAgain = computed(() => loadSharedOnce.filter((client) => !sources.value.some((item) => item.client === client)));

async function pick(kind: 'window' | 'screen', expected: string | null = null): Promise<void> {
    error.value = null;
    if (clientAudio) refreshAppClients();
    try {
        const options = {
            video: { displaySurface: kind === 'window' ? 'window' : 'monitor', frameRate: 30 },
            // A browser can share sound only with the whole screen (not one window's).
            // Chrome offers "Share with system audio" for a window too; it's the whole computer's sound.
            // Patch 62l: the app hears each client by itself, so it asks for no sound (no toggle).
            audio: clientAudio ? false : { echoCancellation: false, noiseSuppression: false, autoGainControl: false },
            ...(clientAudio ? {} : { systemAudio: kind === 'screen' ? 'include' : 'exclude' }),
            selfBrowserSurface: 'exclude',
            surfaceSwitching: 'include',
        } as DisplayMediaStreamOptions;
        const stream = await navigator.mediaDevices.getDisplayMedia(options);
        const label = stream.getVideoTracks()[0]?.label ?? '';
        // The same window (or titled client) again: its new picture replaces the old one.
        const titled = clientFromStream(stream);
        const existing = sources.value.find((item) => (label !== '' && item.label === label) || (titled !== null && item.client === titled));
        // The app's list of windows may still be on its way.
        if (!existing && !titled && clientAudio && !clientOfWindowLabel(label, appWindows.value)) {
            refreshAppClients();
            await new Promise((resolve) => setTimeout(resolve, 700));
        }
        let named = existing ? { client: existing.client, guessed: Boolean(existing.guessed) } : nameForWindow(stream, kind);
        // Patch 62n: "Share X's window again": when it can't tell, it's the one you clicked for.
        if (expected && named.guessed && !sources.value.some((item) => item.client === expected)) named = { client: expected, guessed: false };
        if (existing) closeSource(existing.key);
        addSource({ client: named.client, kind, stream, label, guessed: named.guessed });
    } catch (problem) {
        error.value =
            problem instanceof Error && problem.name === 'NotAllowedError'
                ? null
                : inDesktopApp()
                  ? 'The app couldn’t open the window picker here. Use “Open in browser” for now.'
                  : 'Couldn’t start sharing (Chrome or Edge work best).';
    }
}

/** A shared window (or the app's picture of a client) becomes a tab with its client's boxes. */
function addSource(item: Omit<TSource, 'key'>): string {
    const key = Math.random().toString(36).slice(2, 10);
    const client = item.client;
    sources.value = [...sources.value, { ...item, key }];
    currentKey.value = key;
    item.stream.getVideoTracks()[0]?.addEventListener('ended', () => closeSource(key));
    if (!boxes.value.some((box) => box.client === client)) {
        if (item.kind === 'window') applyDefaultSetup(client);
        else addBox(true);
    }
    selected.value = boxes.value.find((box) => box.client === client)?.key ?? selected.value;
    setUpEar();
    // Patch 62k: a client that was on when its window closed comes back on.
    if (rememberedOn()[client]) void setClientOn(client, true);
    return key;
}

// ---- Patch 62s: the app shares clients itself (no window picker) ----------------------------
const appCapture = appCaptures();
const appFeeds = new Map<string, TAppFeed>();
const appOpen = ref<TAppWindow[]>([]);
const feedStatus = ref<Record<string, TFeedStatus>>({});
async function refreshAppWindows(): Promise<void> {
    appOpen.value = (await appEveWindows()) ?? [];
}
function shareAppClient(name: string): void {
    error.value = null;
    const already = sources.value.find((item) => item.client === name);
    if (already) {
        currentKey.value = already.key;
        return;
    }
    const feed = appClientFeed(name);
    const key = addSource({ client: name, kind: 'window', stream: feed.stream, label: `app:${name}`, guessed: false });
    appFeeds.set(key, feed);
    watch(feed.status, (status) => (feedStatus.value = { ...feedStatus.value, [name]: status }), { immediate: true });
}
function pickAppClient(event: Event): void {
    const select = event.target as HTMLSelectElement;
    const name = select.value;
    select.value = '';
    if (name) shareAppClient(name);
}
/**
 * The clients shared last time come back by themselves, also when they open a bit later; one that
 * closes or logs out stops watching (28 Dec, Tsa: logged out, and Luigi was still "recording").
 */
const PRESENCE_MS = 3000;
const presence = new ClientPresence();
let presenceTimer: ReturnType<typeof setInterval> | null = null;
let looking = false;
async function lookForClients(): Promise<void> {
    if (looking) return;
    looking = true;
    try {
        const open = await appEveWindows();
        // The app didn't answer: that says nothing about the clients.
        if (open === null) return;
        appOpen.value = open;
        const mine = sources.value.filter((item) => appFeeds.has(item.key));
        const change = presence.look(open.map((item) => item.name), mine.map((item) => item.client), Date.now());
        for (const client of change.close) {
            const gone = mine.find((item) => item.client === client);
            if (gone) closeSource(gone.key);
        }
        for (const client of change.back) shareAppClient(client);
        for (const client of change.forget) {
            rememberOn(client, false);
            setClientPin(client, '');
        }
    } finally {
        looking = false;
    }
}
if (appCapture) {
    onMounted(() => {
        // Left on long ago (the PC was off): its boxes come back, watching again is up to you.
        if (Date.now() - lastAlive() > BACK_MS) for (const client of loadSharedOnce) rememberOn(client, false);
        presence.expect(loadSharedOnce, Date.now());
        void lookForClients();
        presenceTimer = setInterval(() => void lookForClients(), PRESENCE_MS);
    });
    onBeforeUnmount(() => {
        if (presenceTimer) clearInterval(presenceTimer);
    });
}
const FEED_TEXT: Record<TFeedStatus, string> = {
    starting: 'starting…',
    ok: '',
    minimized: 'client minimized: restore it (behind other windows is fine)',
    gone: 'that EVE client is closed',
    blocked: 'the app refused the picture (update the app?)',
};

// ---- Boxes ---------------------------------------------------------------------------------
function addBox(whole = false, role: TRole = 'camera'): void {
    const key = Math.random().toString(36).slice(2, 10);
    const client = currentSource.value?.client ?? characterName();
    const count = boxes.value.filter((box) => roleOf(box) === role && box.client === client).length + 1;
    const names: Record<TRole, string> = { camera: `Camera ${count}`, watch: `Trigger ${count}`, hide: `Hidden ${count}` };
    boxes.value.push({
        key,
        role,
        strictness: DEFAULT_STRICTNESS,
        auto: true,
        name: whole ? (sourceKind.value === 'screen' ? 'Screen' : 'EVE client') : names[role],
        kind: role === 'watch' ? 'watch' : whole ? 'screen' : 'hole',
        quality: '480p2',
        onDemand: true,
        pin: '',
        guests: [],
        // Patch 62f: cameras stream; watching is what watch areas are for.
        detect: role === 'watch' ? 'flash' : 'off',
        listen: false,
        client,
        ...(whole ? { x: 0, y: 0, w: 1, h: 1 } : { x: 0.35, y: 0.3, w: 0.3, h: 0.3 }),
    });
    selected.value = key;
}

/** Patch 62f: hide areas, blacked out of every camera, still and clip. Patch 62k: of the same window only. */
function hideRectsOf(client: string | undefined): TBoxRect[] {
    return boxes.value.filter((box) => roleOf(box) === 'hide' && box.client === client).map((box) => ({ x: box.x, y: box.y, w: box.w, h: box.h }));
}
watch(
    () => boxes.value.filter((box) => roleOf(box) === 'hide').map((box) => `${box.client}:${box.x}:${box.y}:${box.w}:${box.h}`).join('|'),
    () => {
        for (const [key, run] of runs.entries()) run.camera.masks = hideRectsOf(boxes.value.find((box) => box.key === key)?.client);
        for (const [client, recorder] of recorders.entries()) recorder.masks = hideRectsOf(client);
    },
);

function removeBox(box: TBox): void {
    void stopBox(box);
    boxes.value = boxes.value.filter((item) => item.key !== box.key);
}

function setKind(box: TBox, kind: TKind): void {
    box.kind = kind;
    box.detect = KINDS.find((item) => item.value === kind)?.detect ?? 'off';
    if (kind === 'screen') Object.assign(box, { x: 0, y: 0, w: 1, h: 1 });
}

/** Dragging on the picture: new box on empty space, move inside a box, resize from its corner. */
const stage = ref<HTMLElement | null>(null);
let drag: { mode: 'new' | 'move' | 'size'; box: TBox; startX: number; startY: number; rect: TBoxRect } | null = null;

function point(event: PointerEvent): { x: number; y: number } {
    const area = stage.value?.getBoundingClientRect();
    if (!area) return { x: 0, y: 0 };
    return { x: Math.min(1, Math.max(0, (event.clientX - area.left) / area.width)), y: Math.min(1, Math.max(0, (event.clientY - area.top) / area.height)) };
}

function down(event: PointerEvent, box: TBox | null = null, mode: 'move' | 'size' = 'move'): void {
    if (!source.value) return;
    const at = point(event);
    if (!box) {
        addBox(false, drawRole.value);
        box = boxes.value[boxes.value.length - 1];
        Object.assign(box, { x: at.x, y: at.y, w: 0.01, h: 0.01 });
        drag = { mode: 'new', box, startX: at.x, startY: at.y, rect: { x: at.x, y: at.y, w: 0, h: 0 } };
    } else {
        selected.value = box.key;
        drag = { mode, box, startX: at.x, startY: at.y, rect: { x: box.x, y: box.y, w: box.w, h: box.h } };
    }
    (event.currentTarget as HTMLElement).setPointerCapture(event.pointerId);
}

function move(event: PointerEvent): void {
    if (!drag) return;
    const at = point(event);
    const { box, rect } = drag;
    if (drag.mode === 'new') {
        Object.assign(box, { x: Math.min(at.x, drag.startX), y: Math.min(at.y, drag.startY), w: Math.abs(at.x - drag.startX), h: Math.abs(at.y - drag.startY) });
    } else if (drag.mode === 'move') {
        box.x = Math.min(1 - rect.w, Math.max(0, rect.x + at.x - drag.startX));
        box.y = Math.min(1 - rect.h, Math.max(0, rect.y + at.y - drag.startY));
    } else {
        box.w = Math.max(0.02, Math.min(1 - rect.x, rect.w + at.x - drag.startX));
        box.h = Math.max(0.02, Math.min(1 - rect.y, rect.h + at.y - drag.startY));
    }
}

function up(): void {
    if (!drag) return;
    const { box } = drag;
    if (drag.mode === 'new' && (box.w < 0.02 || box.h < 0.02)) boxes.value = boxes.value.filter((item) => item.key !== box.key);
    else if (roleOf(box) === 'camera' && box.kind === 'screen' && (box.w < 1 || box.h < 1)) setKind(box, 'other');
    const run = runs.get(box.key);
    if (run) {
        run.camera.rect = { x: box.x, y: box.y, w: box.w, h: box.h };
        run.camera.resize();
    }
    drag = null;
}

// ---- Sound -------------------------------------------------------------------------------
const ear = shallowRef<SoundEar | null>(null);
const learning = ref(false);
const learned = ref(SoundEar.load() !== null);
function setUpEar(): void {
    ear.value?.close();
    ear.value = null;
    if (!source.value || !audioTrack.value) return;
    const listener = new SoundEar(new MediaStream([audioTrack.value]));
    listener.onLearned = () => {
        learning.value = false;
        learned.value = true;
    };
    ear.value = listener;
}
function learn(): void {
    ear.value?.learn();
    learning.value = true;
    setTimeout(() => (learning.value = false), 30_000);
}

// Patch 62d: in the desktop app, each box can listen to one EVE client's own sound (the app
// records that client by itself), so a sound is never credited to the wrong hole.
const clientAudio = appHasClientAudio();
const appLearning = ref<string | null>(null);
function characterName(): string {
    return props.characters.find((character) => character.id === characterId.value)?.name ?? '';
}
if (clientAudio) {
    refreshAppClients();
    const offHeard = onAppHeard((character) => {
        for (const box of boxes.value) {
            if (box.listen && box.client === character) runs.get(box.key)?.camera.hear();
        }
    });
    const offLearned = onAppLearned(() => {
        appLearning.value = null;
        learned.value = true;
    });
    onBeforeUnmount(() => {
        offHeard();
        offLearned();
        listenToClients([]);
    });
}
/** The clients to listen to: every running box with Listen on. */
watch(
    () =>
        [...runs.keys()].flatMap((key) => {
            const box = boxes.value.find((item) => item.key === key);
            return box?.listen && box.client ? [box.client] : [];
        }),
    (wanted) => {
        if (clientAudio) listenToClients(wanted);
    },
);
function learnFromApp(character: string): void {
    learnFromClient(character);
    appLearning.value = character;
    setTimeout(() => {
        if (appLearning.value === character) appLearning.value = null;
    }, 30_000);
}
/** Patch 62l: the app's camera window closes from here too (even when it's too busy to close itself). */
const canCloseWindow = inDesktopApp() && appClosesCameraWindow();
async function closeWindow(): Promise<void> {
    await Promise.race([Promise.all(boxes.value.map((box) => stopBox(box))), new Promise((resolve) => setTimeout(resolve, 2000))]);
    await jsonFetch(MapCameraClientController.report(props.map.slug).url, 'PUT', { clients: [] });
    closeAppCameraWindow();
}
/** In the app, a window that can't be shared here can still be shared from the browser. */
function openInBrowser(): void {
    appSignal(`open?url=${encodeURIComponent(window.location.href)}`);
}

// ---- Cameras -----------------------------------------------------------------------------
/** Patch 62e: what's burned into the picture: the camera's name and where it's pinned. */
function stampLabel(box: TBox): string {
    const [kind, id] = box.pin.split(':');
    const list = kind === 'h' ? props.places.holes : kind === 'c' ? props.places.connections : kind === 's' ? props.places.systems : [];
    const where = (list ?? []).find((place) => place.id === Number(id))?.name;
    return [box.name, where].filter(Boolean).join(' · ');
}

function pinFields(box: TBox): { map_connection_id: number | null; map_solarsystem_id: number | null; signature_id: number | null } {
    const [kind, id] = box.pin.split(':');
    if (kind === 'h') return { map_connection_id: null, map_solarsystem_id: null, signature_id: Number(id) };
    return { map_connection_id: kind === 'c' ? Number(id) : null, map_solarsystem_id: kind === 's' ? Number(id) : null, signature_id: null };
}

function details(box: TBox) {
    const watching = roleOf(box) === 'watch';
    return {
        name: box.name || (watching ? 'Watch' : 'Camera'),
        kind: watching ? 'watch' : box.kind === 'watch' ? 'hole' : box.kind,
        quality: box.quality,
        detect: watching || box.detect !== 'off' || box.listen,
        guest_share_link_ids: box.guests,
        blind: blindBoxes.has(box.key),
        ...pinFields(box),
    };
}

async function startBox(box: TBox): Promise<void> {
    const from = sourceOf(box);
    const element = from ? videos.get(from.key) : undefined;
    if (!from || !element || runs.has(box.key) || startingBoxes.has(box.key) || roleOf(box) === 'hide') return;
    startingBoxes.add(box.key);
    try {
        await startBoxNow(box, from, element);
    } finally {
        startingBoxes.delete(box.key);
    }
}
/** Asked twice at once (the app and the mapper both pass an ask on): one camera, not two. */
const startingBoxes = new Set<string>();
async function startBoxNow(box: TBox, from: TSource, element: HTMLVideoElement): Promise<void> {
    const ask = () =>
        jsonFetchWhy<{ camera: { id: number }; publish: TRelayPass }>(MapCameraController.store(props.map.slug).url, 'POST', {
            ...details(box),
            character_id: props.characters.find((character) => character.name === box.client)?.id ?? characterId.value,
            // Patch 62n: the same box again is the same camera on the map.
            box_key: box.key.replace(/[^a-z0-9]/gi, '').slice(0, 40),
        });
    let answer = await ask();
    // Patch 73: a box saved before a roll can point at a hole or guest link that's gone: drop those and try again.
    if (answer.status === 422) {
        const fields = Object.keys(answer.errors);
        if (fields.some((field) => ['map_connection_id', 'map_solarsystem_id', 'signature_id'].includes(field))) box.pin = '';
        if (fields.some((field) => field.startsWith('guest_share_link_ids'))) box.guests = [];
        answer = await ask();
        if (answer.data) error.value = `${box.name}: what it was pinned to is gone (rolled?), so it's on the map unpinned now: pick a pipe or system again.`;
    }
    const started = answer.data;
    if (!started) {
        error.value =
            answer.status === 404
                ? 'Cameras are switched off on the mapper.'
                : answer.status === 0
                  ? 'Couldn’t reach the mapper to start the camera.'
                  : `The mapper wouldn’t start ${box.name || 'the camera'}: ${Object.values(answer.errors).flat()[0] ?? answer.message ?? 'answered ' + answer.status}.`;
        return;
    }
    const camera = new BoxCamera(element, { x: box.x, y: box.y, w: box.w, h: box.h }, {
        quality: box.quality,
        detect: box.detect,
        listen: box.listen,
        audio: box.kind === 'screen' ? (from.stream.getAudioTracks()[0] ?? null) : null,
        strictness: box.strictness ?? DEFAULT_STRICTNESS,
    });
    camera.masks = hideRectsOf(box.client);
    camera.quiet = roleOf(box) === 'watch';
    camera.native = isNative(box.client);
    if (!camera.native) ensureRecorder(box.client ?? '', element);
    const run: TRun = { camera: markRaw(camera), id: started.camera.id, state: 'starting', error: null, hits: 0, kinds: {}, lastHit: null };
    camera.label = stampLabel(box);
    runs.set(box.key, run);
    camera.onHit = (hit) => void report(box.key, hit);
    camera.onLost = () => void reconnect(box.key);
    // Patch 62f: a watch area only watches (and keeps the last moments for a clip): nothing is streamed.
    if (roleOf(box) === 'watch') {
        camera.record();
        setState(box.key, 'live');
        return;
    }
    // Patch 62m: on demand: watch and record here; stream when a viewer asks (CameraWantedEvent).
    if (box.onDemand) {
        camera.standby();
        setState(box.key, 'standby');
        void jsonFetch(MapCameraController.update(run.id).url, 'PATCH', { status: 'standby' });
        return;
    }
    try {
        await camera.start(started.publish);
        setState(box.key, 'live');
    } catch (problem) {
        setState(box.key, 'failed', problem instanceof Error ? problem.message : 'Couldn’t reach the relay');
    }
}

function setState(key: string, state: TRun['state'], message: string | null = null): void {
    const run = runs.get(key);
    if (run) runs.set(key, { ...run, state, error: message });
}

async function reconnect(key: string): Promise<void> {
    const run = runs.get(key);
    if (!run) return;
    setState(key, 'reconnecting');
    for (let attempt = 0; attempt < 20 && runs.has(key); attempt++) {
        const answer = await jsonFetch<{ publish: TRelayPass | null }>(MapCameraController.update(run.id).url, 'PATCH', { reconnect: true, status: 'live' });
        if (answer?.publish) {
            try {
                await run.camera.start(answer.publish);
                setState(key, 'live');
                return;
            } catch {
                // Try again shortly.
            }
        }
        await new Promise((resolve) => setTimeout(resolve, Math.min(30_000, 2000 * (attempt + 1))));
    }
    setState(key, 'failed', 'Lost the relay');
}

async function stopBox(box: TBox): Promise<void> {
    const run = runs.get(box.key);
    if (!run) return;
    runs.delete(box.key);
    run.camera.stop();
    dropRecorder(box.client ?? '');
    closeDirect(run.id);
    await jsonFetch(MapCameraController.destroy(run.id).url, 'DELETE');
}

function stopAll(): void {
    for (const box of boxes.value) void stopBox(box);
}

/** Stop sharing one window: its boxes stop, the others go on. */
function closeSource(key: string): void {
    const item = sources.value.find((candidate) => candidate.key === key);
    if (!item) return;
    for (const box of boxes.value) {
        if (box.client === item.client) void stopBox(box);
    }
    item.stream.getTracks().forEach((track) => track.stop());
    appFeeds.get(key)?.stop();
    appFeeds.delete(key);
    videos.delete(key);
    sources.value = sources.value.filter((candidate) => candidate.key !== key);
    if (currentKey.value === key) currentKey.value = sources.value[0]?.key ?? null;
}
function closeByHand(item: TSource): void {
    closeSource(item.key);
    presence.settle(item.client);
}
const liveIn = (item: TSource) => boxes.value.filter((box) => box.client === item.client && runs.get(box.key)?.state === 'live').length;

function togglePause(box: TBox): void {
    const run = runs.get(box.key);
    if (!run) return;
    run.camera.paused = !run.camera.paused;
    setState(box.key, run.camera.paused ? 'paused' : 'live');
    void jsonFetch(MapCameraController.update(run.id).url, 'PATCH', { status: run.camera.paused ? 'paused' : 'live' });
}

/** Changes to a running box go to the mapper (name, pin, guests) and the camera (box, quality, watch). */
let saveTimer: ReturnType<typeof setTimeout> | null = null;
let boxesChangedAt = 0;
watch(
    boxes,
    () => {
        boxesChangedAt = Date.now();
        for (const box of boxes.value) {
            const run = runs.get(box.key);
            if (!run) continue;
            Object.assign(run.camera, { detect: box.detect, listen: box.listen, label: stampLabel(box) });
            run.camera.setStrictness(box.strictness ?? DEFAULT_STRICTNESS);
            if (run.camera.quality !== box.quality) {
                run.camera.quality = box.quality;
                run.camera.resize();
            }
        }
        if (saveTimer) clearTimeout(saveTimer);
        saveTimer = setTimeout(() => {
            for (const box of boxes.value) {
                const run = runs.get(box.key);
                if (run) void jsonFetch(MapCameraController.update(run.id).url, 'PATCH', details(box));
            }
        }, 1500);
    },
    { deep: true },
);

/** A jump: the map hears now; the clip and still follow a few seconds later. */
/**
 * Patch 62p: what one client's triggers see within a minute is one incident: the first event
 * gets a picture and one clip of the whole client (its recorder), the rest point at it.
 */
const INCIDENT_MS = 60_000;
/** Wait this long after an incident starts before cutting its clip, so it shows what followed. */
const CLIP_AFTER_MS = 8_000;
const incidents = new Map<string, { startedAt: number; waiting: Promise<number | null> }>();

// Patch 73: when each client was last in front (from the app), for "Not while I'm on it".
const FRONT_GRACE_MS = 3000;
const frontAt = new Map<string, number>();
watch(appActive, (active) => {
    if (active.character) frontAt.set(active.character, Date.now());
});
function onClientNow(client: string | undefined): boolean {
    if (!client) return false;
    const active = appActive.value;
    if (active.character === client && Date.now() - active.at < 2500) return true;
    return Date.now() - (frontAt.get(client) ?? 0) < FRONT_GRACE_MS;
}
const quietSkipped = ref<Record<string, number>>({});
/** 30 Dec: boxes whose hole isn't in the picture. */
const blindBoxes = reactive(new Set<string>());
/** Boxes left out of the watch for a moment, so it learns afresh what their hole looks like. */
const relearning = reactive(new Set<string>());
function learnAgain(key: string): void {
    relearning.add(key);
    setTimeout(() => relearning.delete(key), 1500);
}
async function holeIsThere(key: string): Promise<void> {
    learnAgain(key);
    const run = runs.get(key);
    if (!blindBoxes.delete(key) || !run) return;
    await jsonFetch(MapCameraEventController.store(run.id).url, 'POST', { kind: 'sighted', strength: 100, happened_at: new Date().toISOString() });
}
// Another hole looks different.
watch(
    () => boxes.value.map((box) => [box.key, box.pin] as const),
    (pins, before) => {
        const was = new Map(before);
        for (const [key, pin] of pins) {
            const old = was.get(key);
            // A hole somebody jumped for the first time gets its pipe: still the same hole.
            if (old === undefined || old === pin || !runs.has(key) || (old.startsWith('h:') && pin.startsWith('c:'))) continue;
            learnAgain(key);
        }
    },
);

async function report(key: string, hit: THit): Promise<void> {
    const run = runs.get(key);
    const box = boxes.value.find((item) => item.key === key);
    if (!run || !box) return;
    // 30 Dec: whether the hole is in the picture at all: the map hears, no clip.
    if (hit.kind === 'blind' || hit.kind === 'sighted') {
        if (hit.kind === 'blind') blindBoxes.add(key);
        else blindBoxes.delete(key);
        await jsonFetch(MapCameraEventController.store(run.id).url, 'POST', { kind: hit.kind, strength: hit.strength, happened_at: hit.at.toISOString() });
        return;
    }
    if (box.quietWhenFront && onClientNow(box.client)) {
        quietSkipped.value = { ...quietSkipped.value, [key]: (quietSkipped.value[key] ?? 0) + 1 };
        return;
    }
    // 30 Nov (Tsa: closing the Locations window, or a scan result going away, set off "Activation
    // · while playing"): a picture-only hit on the client you're clicking or typing in right now
    // is your own window changing, not a jump. Heard by sound too, it still counts.
    if (hit.kind !== 'shrunk' && hit.playing && hit.heardBy === 'picture' && appActive.value.character === box.client && appActive.value.idleMs < 4000) {
        quietSkipped.value = { ...quietSkipped.value, [key]: (quietSkipped.value[key] ?? 0) + 1 };
        return;
    }
    runs.set(key, { ...run, hits: run.hits + 1, kinds: { ...run.kinds, [hit.kind]: (run.kinds[hit.kind] ?? 0) + 1 }, lastHit: `${hit.kind} · ${hit.heardBy}${hit.playing ? ' · while playing' : ''} · ${hit.at.toLocaleTimeString()}` });
    const client = box.client ?? '';
    // 29 Dec: one of your own characters jumped: noted as friendly, no alarm and no clip.
    if (hit.ours) {
        if (client) appSignal(`camera-hit?name=${encodeURIComponent(client)}&kind=${encodeURIComponent('own jump')}`);
        await jsonFetch(MapCameraEventController.store(run.id).url, 'POST', {
            kind: hit.kind,
            strength: hit.strength,
            heard_by: hit.heardBy,
            happened_at: hit.at.toISOString(),
            ours: true,
        });
        return;
    }
    const open = incidents.get(client);
    const joins = open && Date.now() - open.startedAt < INCIDENT_MS;
    // 19 Dec: a new incident goes to the app too: the client's watch session logs it and its
    // instant replay is kept.
    if (!joins && client) appSignal(`camera-hit?name=${encodeURIComponent(client)}&kind=${encodeURIComponent(hit.kind)}`);
    const send = (incidentId: number | null) =>
        jsonFetch<{ id: number }>(MapCameraEventController.store(run.id).url, 'POST', {
            kind: hit.kind,
            strength: hit.strength,
            heard_by: hit.heardBy,
            while_playing: Boolean(hit.playing),
            happened_at: hit.at.toISOString(),
            incident_id: incidentId,
        });
    if (joins && open) {
        await send(await open.waiting);
        return;
    }
    const recorder = recorders.get(client);
    const native = isNative(client);
    const still = native ? appStill(client, hideRectsOf(client)) : recorder ? recorder.still() : Promise.resolve(hit.still);
    const waiting = send(null).then((created) => created?.id ?? null);
    incidents.set(client, { startedAt: Date.now(), waiting });
    const id = await waiting;
    if (id === null) return;
    const picture = await still;
    if (picture) {
        const files = new FormData();
        files.append('still', picture, 'still.jpg');
        await formFetch(MapCameraEventController.attach(id).url, files);
    }
    if (!recorder && !native) return;
    await new Promise((resolve) => setTimeout(resolve, CLIP_AFTER_MS));
    const clip = native ? await appClip(client, Date.now() - hit.at.getTime()) : await recorder?.clip();
    if (clip) {
        const files = new FormData();
        files.append('clip', clip, native ? 'clip.mp4' : 'clip.webm');
        await formFetch(MapCameraEventController.attach(id).url, files);
    }
}

/** Patch 62p: each client's whole-picture recorder, on while any of its boxes is on. */
const recorders = new Map<string, ClientRecorder>();
function ensureRecorder(client: string, element: HTMLVideoElement): void {
    if (recorders.has(client)) return;
    const recorder = new ClientRecorder(element);
    recorder.masks = hideRectsOf(client);
    recorder.label = client;
    recorders.set(client, markRaw(recorder));
}
function dropRecorder(client: string): void {
    if (boxes.value.some((box) => box.client === client && runs.has(box.key))) return;
    recorders.get(client)?.stop();
    recorders.delete(client);
}

// ---- 28 Dec: the app watches by itself ------------------------------------------------------
// The triggers and the clips run in Peepshow (or the app) on the graphics card; this page tells it
// which boxes are on, sends what it saw to the mapper, and only pulls a client's picture while
// somebody looks: this window is on screen, or a camera streams.
const nativeWatch = appWatches();
/** Clients the app couldn't watch (it said so): this page does it for them, as before. */
const notNative = reactive(new Set<string>());
function isNative(client: string | undefined): boolean {
    return nativeWatch && client !== undefined && !notNative.has(client) && sources.value.some((item) => item.client === client && appFeeds.has(item.key));
}
const watchList = computed<TWatchList>(() => {
    const list: TWatchList = {};
    if (!nativeWatch) return list;
    for (const { client } of sources.value) {
        if (!isNative(client)) continue;
        const on = boxes.value.filter((box) => box.client === client && box.detect !== 'off' && roleOf(box) !== 'hide' && !relearning.has(box.key) && runs.has(box.key) && runs.get(box.key)?.state !== 'paused');
        if (on.length) list[client] = watchEntry(on.map((box) => ({ ...box, strictness: box.strictness ?? DEFAULT_STRICTNESS })), hideRectsOf(client));
    }
    return list;
});
// A box that's no longer watched starts afresh when it is again: the app forgot it too.
watch(watchList, (list) => {
    const watched = new Set(Object.values(list).flatMap((entry) => entry.t.map((trigger) => trigger[0])));
    for (const key of [...blindBoxes]) if (!watched.has(key)) blindBoxes.delete(key);
});
let toldWatch = false;
let watchTimer: ReturnType<typeof setTimeout> | null = null;
function tellWatch(): void {
    if (!nativeWatch || (!toldWatch && !Object.keys(watchList.value).length)) return;
    toldWatch = Object.keys(watchList.value).length > 0;
    appWatch(watchList.value);
}
watch(
    () => JSON.stringify(watchList.value),
    () => {
        if (watchTimer) clearTimeout(watchTimer);
        watchTimer = setTimeout(tellWatch, 300);
    },
);
function onWatchHit(event: Event): void {
    const hit = (event as CustomEvent<{ client?: string; key?: string; kind?: THitKind; strength?: number; playing?: boolean; ours?: boolean }>).detail;
    const box = boxes.value.find((item) => item.key.replace(/[^a-z0-9]/gi, '') === hit?.key && item.client === hit?.client);
    if (box && hit?.kind) runs.get(box.key)?.camera.nativeHit(hit.kind, Number(hit.strength) || 50, Boolean(hit.playing), Boolean(hit.ours));
}
function onWatchFailed(event: Event): void {
    const client = (event as CustomEvent<{ client?: string }>).detail?.client;
    if (!client || notNative.has(client)) return;
    notNative.add(client);
    const from = sources.value.find((item) => item.client === client);
    const element = from ? videos.get(from.key) : undefined;
    for (const box of boxes.value) {
        const run = box.client === client ? runs.get(box.key) : undefined;
        if (!run) continue;
        run.camera.native = false;
        if (element) ensureRecorder(client, element);
    }
}
/** Whether this window is on screen (the app says so; it mostly runs without being shown). */
const windowShown = ref(true);
function onWindowShown(event: Event): void {
    windowShown.value = Boolean((event as CustomEvent<{ shown?: boolean }>).detail?.shown);
}
/** A client's picture is needed at first (its size), on screen, and while a camera of it streams. */
const FEED_START_MS = 8000;
const feedSince = new Map<string, number>();
function restFeeds(now: number): void {
    for (const item of sources.value) {
        const feed = appFeeds.get(item.key);
        if (!feed) continue;
        if (!feedSince.has(item.key)) feedSince.set(item.key, now);
        const streaming = workingBoxes(item.client).some((box) => {
            const run = runs.get(box.key);
            return run && !run.camera.quiet && (['starting', 'live', 'reconnecting'].includes(run.state) || [...directs.values()].some((link) => link.cameraId === run.id));
        });
        feed.rest(isNative(item.client) && !windowShown.value && !streaming && now - (feedSince.get(item.key) ?? now) > FEED_START_MS);
    }
}
if (nativeWatch) {
    useOnClient(() => {
        window.addEventListener('devils-rage-app:watch-hit', onWatchHit);
        window.addEventListener('devils-rage-app:watch-failed', onWatchFailed);
        window.addEventListener('devils-rage-app:watch-window', onWindowShown);
    });
    onBeforeUnmount(() => {
        window.removeEventListener('devils-rage-app:watch-hit', onWatchHit);
        window.removeEventListener('devils-rage-app:watch-failed', onWatchFailed);
        window.removeEventListener('devils-rage-app:watch-window', onWindowShown);
        if (watchTimer) clearTimeout(watchTimer);
        if (toldWatch) appWatch({});
    });
}

// ---- Patch 62k: clients, run from the map ---------------------------------------------------
// Each shared window is a client. The map's pilot tabs and hole watcher turn a client's cameras
// on / off and pick the hole it watches; the asks come over your own channel, and this page
// reports how its clients stand.
const ON_KEY = `camera-clients-on-${props.map.id}`;
function rememberedOn(): Record<string, boolean> {
    try {
        const stored = JSON.parse(window.localStorage.getItem(ON_KEY) ?? '{}');
        return stored && typeof stored === 'object' ? (stored as Record<string, boolean>) : {};
    } catch {
        return {};
    }
}
const ALIVE_KEY = `camera-alive-${props.map.id}`;
/** When this page last ran (0: never, or before it kept that). */
function lastAlive(): number {
    try {
        return Number(window.localStorage.getItem(ALIVE_KEY)) || 0;
    } catch {
        return 0;
    }
}
function keepAlive(): void {
    try {
        window.localStorage.setItem(ALIVE_KEY, String(Date.now()));
    } catch {
        // Then clients left on don't come back on by themselves.
    }
}
function rememberOn(client: string, on: boolean): void {
    try {
        window.localStorage.setItem(ON_KEY, JSON.stringify({ ...rememberedOn(), [client]: on }));
    } catch {
        // Remembered for this visit only.
    }
}
const workingBoxes = (client: string): TBox[] => boxes.value.filter((box) => box.client === client && roleOf(box) !== 'hide');
const clientOn = (client: string): boolean => workingBoxes(client).some((box) => runs.has(box.key));
const clientPin = (client: string): string => workingBoxes(client).find((box) => box.pin)?.pin ?? '';

/** The picture has its size (a camera made before that would get the wrong shape). */
async function whenReady(element: HTMLVideoElement): Promise<void> {
    if (element.videoWidth > 0) return;
    await new Promise<void>((resolve) => {
        const done = () => resolve();
        element.addEventListener('loadedmetadata', done, { once: true });
        setTimeout(done, 4000);
    });
}

async function setClientOn(client: string, on: boolean): Promise<void> {
    rememberOn(client, on);
    if (!on) {
        await Promise.all(workingBoxes(client).map((box) => stopBox(box)));
        return;
    }
    const from = sources.value.find((item) => item.client === client);
    if (!from) return;
    await nextTick();
    const element = videos.get(from.key);
    if (element) await whenReady(element);
    for (const box of workingBoxes(client).filter((item) => item.auto !== false)) await startBox(box);
}

/** Every camera and watch area of the client watches this hole ('' = not pinned). */
function setClientPin(client: string, pin: string): void {
    for (const box of workingBoxes(client)) box.pin = pin;
}

const clientReport = computed(() =>
    sources.value.map((item) => ({
        name: item.client,
        on: clientOn(item.client),
        pin: clientPin(item.client),
        boxes: workingBoxes(item.client).length,
        live: workingBoxes(item.client).filter((box) => runs.get(box.key)?.state === 'live').length,
    })),
);
let reportTimer: ReturnType<typeof setTimeout> | null = null;
function reportClients(soon = true): void {
    if (reportTimer) clearTimeout(reportTimer);
    reportTimer = setTimeout(
        () => {
            void jsonFetch(MapCameraClientController.report(props.map.slug).url, 'PUT', { clients: clientReport.value });
            // 30 Nov: the client bars' 👁 shows which clients' cameras are on.
            appSignal('camera-state?' + clientReport.value.filter((client) => client.on).map((client) => 'c=' + encodeURIComponent(client.name)).join('&'));
        },
        soon ? 400 : 0,
    );
}
watch(() => JSON.stringify(clientReport.value), () => reportClients());

const shareUser = useUser();
useOnClient(() => {
    const me = shareUser.value?.id;
    if (!me) return;
    useEcho<{ camera_id: number; key: string; step: 'offer' | 'answer' | 'bye'; sdp: string }>(getUserChannelName(me), CameraDirectEvent, (event) => {
        if (event.step === 'offer') {
            // 30 Nov: the offer waits on the mapper (the event only says it's there).
            void (async () => {
                const sdp = event.sdp || (await jsonFetch<{ sdp: string | null }>(MapCameraController.directSdp(event.camera_id, { query: { key: event.key, step: 'offer' } }).url))?.sdp;
                if (sdp) void answerDirect(event.camera_id, event.key, sdp.replace(/\s*$/, '\r\n'));
            })();
        }
        if (event.step === 'bye') {
            directs.get(event.key)?.pc.close();
            directs.delete(event.key);
        }
    });
    // Patch 62m: someone wants to watch a camera on standby: stream it for a while.
    useEcho<{ map_id: number; camera_id: number }>(getUserChannelName(me), CameraWantedEvent, (event) => {
        if (event.map_id !== props.map.id) return;
        for (const [key, run] of runs.entries()) {
            if (run.id === event.camera_id) void wake(key);
        }
    });
    useEcho<{ map_id: number; client: string; on: boolean | null; pin: string | null; watch?: string | null; label?: string | null }>(
        getUserChannelName(me),
        CameraControlEvent,
        (event) => {
            if (event.map_id !== props.map.id) return;
            void controlClient(event.client, event.on, event.pin, event.watch ?? null);
        },
    );
});
/**
 * The map (or the client bar's 👁 Watch) asks for one client: on / off, where to point it.
 * 30 Nov: from Watch, a client this window doesn't share yet is added from the app's own
 * picture, and its cameras stream right away (not waiting for a viewer).
 */
async function controlClient(client: string, on: boolean | null, pin: string | null, watchKind: string | null): Promise<void> {
    if (!sources.value.some((item) => item.client === client)) {
        if (!watchKind || !appCaptures() || on === false) return;
        shareAppClient(client);
        await nextTick();
    }
    if (pin !== null) setClientPin(client, pin);
    // 30 Nov (Tsa: camera off, but "Watching" stayed on the pilot tab): off also stops watching.
    if (on === false) setClientPin(client, '');
    if (on !== null) await setClientOn(client, on);
    if (watchKind && on) {
        const keys = new Set(workingBoxes(client).map((box) => box.key));
        for (const key of runs.keys()) if (keys.has(key)) void wake(key);
    }
    reportClients();
}
// Patch 74 (app): the client bar's 📹 Camera on / off for one EVE client, same as the map's control.
function cameraFromApp(event: Event): void {
    const detail = (event as CustomEvent<{ client?: unknown; on?: unknown; pin?: unknown; watch?: unknown }>).detail;
    if (!detail || typeof detail.client !== 'string') return;
    const on = typeof detail.on === 'boolean' ? detail.on : null;
    const pin = typeof detail.pin === 'string' ? detail.pin : null;
    if (on === null && pin === null) return;
    // 30 Nov: the client bar's 📹 / 👁 and the map's asks, through the app: a client not shared
    // yet is added from the app's own picture when it's turned on.
    void controlClient(detail.client, on, pin, typeof detail.watch === 'string' ? detail.watch : on ? 'app' : null);
}

// 28 Dec (Tsa: no Share a camera screen): the boxes are drawn on the client itself. The app asks
// for a client's boxes, lays them over it, and sends each change back.
function boxesAsked(event: Event): void {
    const client = (event as CustomEvent<{ client?: unknown }>).detail?.client;
    if (typeof client !== 'string' || !client) return;
    if (!boxes.value.some((box) => box.client === client)) applyDefaultSetup(client);
    appSignal(`camera-boxes?client=${encodeURIComponent(client)}&list=${encodeURIComponent(JSON.stringify(boxesOf(boxes.value, client)))}`);
}
function boxesFromApp(event: Event): void {
    const detail = (event as CustomEvent<{ client?: unknown; boxes?: unknown }>).detail;
    const client = detail?.client;
    if (typeof client !== 'string' || !client || !Array.isArray(detail?.boxes)) return;
    const wanted = readBoxes(detail.boxes);
    const on = clientOn(client);
    for (const box of boxes.value.filter((item) => item.client === client && !wanted.some((want) => want.key === item.key))) removeBox(box);
    for (const want of wanted) {
        const { key, role, quiet, ...rest } = want;
        const known = boxes.value.find((item) => item.key === key);
        // A key of another client's, or a box that changed what it is: not from this list.
        if (known && (known.client !== client || roleOf(known) !== role)) continue;
        if (known) {
            Object.assign(known, rest, { quietWhenFront: quiet });
            if (roleOf(known) === 'camera' && known.kind === 'screen' && (known.w < 1 || known.h < 1)) known.kind = 'other';
            const run = runs.get(key);
            if (run) {
                run.camera.rect = { x: known.x, y: known.y, w: known.w, h: known.h };
                run.camera.resize();
            }
            continue;
        }
        boxes.value.push({
            ...rest,
            key,
            role,
            quietWhenFront: quiet,
            kind: role === 'watch' ? 'watch' : 'other',
            quality: '480p2',
            onDemand: true,
            pin: clientPin(client),
            guests: [],
            listen: role === 'watch' && want.detect === 'flash',
            client,
        });
        const added = boxes.value[boxes.value.length - 1];
        if (on && added.auto !== false) void startBox(added);
    }
}
useOnClient(() => {
    window.addEventListener('devils-rage-app:camera', cameraFromApp);
    window.addEventListener('devils-rage-app:boxes-ask', boxesAsked);
    window.addEventListener('devils-rage-app:boxes-set', boxesFromApp);
    // What was asked while this page was still loading comes now.
    appSignal('camera-ready');
});

onBeforeUnmount(() => {
    window.removeEventListener('devils-rage-app:camera', cameraFromApp);
    window.removeEventListener('devils-rage-app:boxes-ask', boxesAsked);
    window.removeEventListener('devils-rage-app:boxes-set', boxesFromApp);
    if (reportTimer) clearTimeout(reportTimer);
    void jsonFetch(MapCameraClientController.report(props.map.slug).url, 'PUT', { clients: [] });
});

// ---- Patch 62o: the mapper moved a camera ----------------------------------------------------
// A pipe deleted and its hole mapped again is a new pipe: the mapper moves the camera onto it
// (it remembers the hole); the box follows, so its next change doesn't send the old pipe.
type TServerPin = { id: number; map_connection_id: number | null; signature_id: number | null };
function adoptPin(cameraId: number, camera: TServerPin | undefined): void {
    // A change you just made wins (the mapper hears about it a moment later).
    if (!camera || Date.now() - boxesChangedAt < 5000) return;
    for (const [key, run] of runs.entries()) {
        if (run.id !== cameraId) continue;
        const box = boxes.value.find((item) => item.key === key);
        if (!box || !(box.pin.startsWith('c:') || box.pin.startsWith('h:'))) continue;
        const server = camera.map_connection_id !== null ? `c:${camera.map_connection_id}` : camera.signature_id !== null ? `h:${camera.signature_id}` : '';
        if (server && server !== box.pin) box.pin = server;
    }
}

// ---- Patch 62q: your own camera, straight to your own viewers -------------------------------
// Your map (or wall) asks for your camera directly: the mapper passes the WebRTC offer and
// answer along your own channel, and the picture goes window to window on this PC (or your
// home network), not through the relay. If it doesn't connect, the viewer uses the relay.
const directs = new Map<string, { pc: RTCPeerConnection; cameraId: number }>();
function closeDirect(cameraId: number): void {
    for (const [key, link] of directs.entries()) {
        if (link.cameraId !== cameraId) continue;
        link.pc.close();
        directs.delete(key);
    }
}
async function answerDirect(cameraId: number, key: string, offer: string): Promise<void> {
    const run = [...runs.values()].find((candidate) => candidate.id === cameraId);
    if (!run || run.camera.quiet) return;
    directs.get(key)?.pc.close();
    const pc = new RTCPeerConnection();
    directs.set(key, { pc, cameraId });
    // Patch 62r: the answer follows the viewer's offer (VP8 only), so it stays small enough to pass along.
    pc.addEventListener('connectionstatechange', () => {
        if (pc.connectionState === 'failed' || pc.connectionState === 'closed') {
            pc.close();
            if (directs.get(key)?.pc === pc) directs.delete(key);
        }
    });
    for (const track of run.camera.stream.getVideoTracks()) pc.addTrack(track, run.camera.stream);
    try {
        await pc.setRemoteDescription({ type: 'offer', sdp: offer });
        await pc.setLocalDescription(await pc.createAnswer());
        await gathered(pc);
        await jsonFetch(MapCameraController.direct(cameraId).url, 'POST', { key, step: 'answer', sdp: pc.localDescription?.sdp ?? '' });
    } catch {
        pc.close();
        directs.delete(key);
    }
}
/** Wait for this PC's own addresses (no outside servers: it's for this PC / home network). */
function gathered(pc: RTCPeerConnection): Promise<void> {
    if (pc.iceGatheringState === 'complete') return Promise.resolve();
    return new Promise((resolve) => {
        const done = () => {
            if (pc.iceGatheringState === 'complete') resolve();
        };
        pc.addEventListener('icegatheringstatechange', done);
        setTimeout(resolve, 2000);
    });
}

// ---- Patch 62m: on demand ------------------------------------------------------------------
/** How long a camera keeps streaming after the last viewer asked (viewers ask every minute). */
const WANTED_MS = 150_000;
const wantedAt = new Map<string, number>();
async function wake(key: string): Promise<void> {
    wantedAt.set(key, Date.now());
    const run = runs.get(key);
    if (!run || run.state !== 'standby') return;
    setState(key, 'starting');
    const answer = await jsonFetch<{ publish: TRelayPass | null }>(MapCameraController.update(run.id).url, 'PATCH', { reconnect: true, status: 'live' });
    try {
        if (!answer?.publish) throw new Error('no pass');
        await run.camera.start(answer.publish);
        setState(key, 'live');
    } catch {
        run.camera.standby();
        setState(key, 'standby');
    }
}
function restIdle(now: number): void {
    for (const [key, run] of runs.entries()) {
        const box = boxes.value.find((item) => item.key === key);
        if (!box?.onDemand || run.state !== 'live' || now - (wantedAt.get(key) ?? 0) < WANTED_MS) continue;
        run.camera.standby();
        setState(key, 'standby');
        void jsonFetch(MapCameraController.update(run.id).url, 'PATCH', { status: 'standby' });
    }
}

// ---- The beat ----------------------------------------------------------------------------
const levels = ref<Record<string, number>>({});
let lastLevels = 0;
let lastHeartbeat = 0;
/** Patch 62i: how long a beat takes (ms, smoothed): over ~35 the PC can't keep up. */
const beatCost = ref(0);
const struggling = computed(() => beatCost.value > 35);
let cost = 0;
let costShown = 0;
const stopBeat = startBeat((now) => {
    const began = performance.now();
    try {
        beatOnce(now);
    } finally {
        cost = cost * 0.95 + (performance.now() - began) * 0.05;
        if (now - costShown > 1000) {
            costShown = now;
            beatCost.value = Math.round(cost);
        }
    }
});
function beatOnce(now: number): void {
    const heard = ear.value?.listen(now) ?? false;
    // Patch 62h: the client you're playing wants stronger proof (it still watches).
    if (clientAudio) {
        for (const box of boxes.value) runs.get(box.key)?.camera.setPlaying(playingClient(box.client));
    }
    const listening = [...runs.values()].filter((run) => run.camera.listen).length;
    for (const run of runs.values()) run.camera.beat(now, heard, listening <= 1);
    for (const recorder of recorders.values()) recorder.beat(now);
    if (now - lastLevels > 250) {
        lastLevels = now;
        restFeeds(now);
        levels.value = Object.fromEntries([...runs.entries()].map(([key, run]) => [key, run.camera.level]));
    }
    if (now - lastHeartbeat > 30_000) {
        lastHeartbeat = now;
        if (sources.value.length) reportClients(false);
        keepAlive();
        restIdle(Date.now());
        tellWatch();
        for (const [key, run] of runs) {
            if (run.state === 'live' || run.state === 'paused' || run.state === 'standby') {
                void jsonFetch<{ camera: TServerPin }>(MapCameraController.update(run.id).url, 'PATCH', { status: run.state, blind: blindBoxes.has(key) }).then((answer) => adoptPin(run.id, answer?.camera));
            }
        }
    }
}

onBeforeUnmount(() => {
    stopBeat();
    stopAll();
    for (const recorder of recorders.values()) recorder.stop();
    recorders.clear();
    for (const link of directs.values()) link.pc.close();
    ear.value?.close();
    for (const item of sources.value) item.stream.getTracks().forEach((track) => track.stop());
    for (const feed of appFeeds.values()) feed.stop();
});

const selectedBox = computed(() => boxes.value.find((box) => box.key === selected.value) ?? null);
const liveCount = computed(() => [...runs.values()].filter((run) => run.state === 'live').length);
/** Patch 62m: what's on, in words: streaming cameras, cameras on standby, watch areas. */
const onSummary = computed(() => {
    let streaming = 0;
    let standby = 0;
    let watching = 0;
    for (const [key, run] of runs.entries()) {
        const box = boxes.value.find((item) => item.key === key);
        if (!box || run.state === 'failed') continue;
        if (roleOf(box) === 'watch') watching++;
        else if (run.state === 'standby') standby++;
        else if (run.state === 'live') streaming++;
    }
    return [streaming && `${streaming} streaming`, standby && `${standby} on standby`, watching && `${watching} trigger${watching === 1 ? '' : 's'}`].filter(Boolean).join(' · ');
});

function boxStyle(box: TBox): Record<string, string> {
    return { left: `${box.x * 100}%`, top: `${box.y * 100}%`, width: `${box.w * 100}%`, height: `${box.h * 100}%` };
}

const STATE_LABEL: Record<TRun['state'], string> = { starting: 'Starting…', live: 'Live', paused: 'Paused', reconnecting: 'Reconnecting…', failed: 'Stopped', standby: 'Standby' };
/** Patch 62f: what a box's hits were, in words. */
const HIT_LABEL: Record<string, string> = { activation: '⚡ activations', appeared: '＋ ships in', vanished: '－ ships out', scan_new: '＋ new results', scan_gone: '－ results gone', local_in: '＋ in local', local_out: '－ left local', shrunk: '◔ smaller' };
function hitSummary(run: { kinds: Record<string, number> }): string {
    return Object.entries(run.kinds)
        .map(([kind, count]) => `${count} ${HIT_LABEL[kind] ?? kind}`)
        .join(' · ');
}
const ROLE_STYLE: Record<TRole, { idle: string; selected: string; tag: string }> = {
    camera: { idle: 'border-2 border-purple-500/80', selected: 'border-2 border-fuchsia-400 bg-fuchsia-500/10', tag: 'bg-purple-900/90 text-purple-100' },
    watch: { idle: 'border-2 border-dashed border-sky-400/80', selected: 'border-2 border-dashed border-sky-300 bg-sky-500/10', tag: 'bg-sky-900/90 text-sky-100' },
    hide: { idle: 'border border-neutral-500 bg-black', selected: 'border-2 border-neutral-300 bg-black', tag: 'bg-neutral-800 text-neutral-200' },
};
</script>

<template>
    <AppLayout>
        <SeoHead :title="`Share a camera · ${map.name}`" description="Stream part of an EVE window to the map" />
        <div class="mx-auto flex w-full max-w-[1500px] flex-col gap-3 p-3 lg:flex-row">
            <section class="flex min-w-0 flex-1 flex-col gap-2">
                <div class="flex flex-wrap items-center gap-2">
                    <h1 class="mr-2 text-lg font-semibold">Share a camera <span class="text-sm font-normal text-muted-foreground">· {{ map.name }}</span></h1>
                    <!-- Patch 62s: in the app, pick a client by name (the app takes its picture; no window picker) -->
                    <select
                        v-if="appCapture"
                        class="h-8 rounded-md border border-border bg-background px-2 text-sm"
                        title="The app shares the client's window itself"
                        :value="''"
                        @mousedown="refreshAppWindows"
                        @focus="refreshAppWindows"
                        @change="pickAppClient"
                    >
                        <option value="" disabled>📹 Share an EVE client…</option>
                        <option v-for="item in appOpen" :key="item.name" :value="item.name" :disabled="sources.some((source) => source.client === item.name)">
                            {{ item.name }}{{ item.minimized ? ' (minimized)' : '' }}{{ sources.some((source) => source.client === item.name) ? ' · shared' : '' }}
                        </option>
                    </select>
                    <Button size="sm" variant="outline" :title="appCapture ? 'The browser\'s window picker (if a client isn\'t listed)' : undefined" @click="pick('window')"><Video class="mr-1 size-4" /> {{ appCapture ? 'Pick a window…' : 'An EVE window' }}</Button>
                    <Button size="sm" variant="outline" @click="pick('screen')"><Monitor class="mr-1 size-4" /> Whole screen</Button>
                    <select v-if="characters.length && !sources.length" v-model.number="characterId" class="h-8 rounded-md border border-border bg-background px-2 text-xs" title="Whose client, when the window title doesn't say">
                        <option v-for="character in characters" :key="character.id" :value="character.id">{{ character.online ? '● ' : '' }}{{ character.name }}{{ character.online ? ' (online)' : '' }}</option>
                    </select>
                    <span v-if="onSummary" class="ml-auto flex items-center gap-1 text-xs text-red-400" title="Streaming: sent to the relay now · standby: watching and recording here, streams when someone watches · triggers: areas that only watch for a change and report it (never streamed)"><span class="size-2 rounded-full bg-red-500" :class="liveCount ? 'animate-pulse' : 'opacity-40'" /> {{ onSummary }}</span>
                    <Button v-if="canCloseWindow" size="sm" variant="outline" :class="onSummary ? '' : 'ml-auto'" title="Stop every camera and close this window" @click="closeWindow">Close window</Button>
                </div>
                <p v-if="error" class="rounded border border-red-800 bg-red-950/40 px-2 py-1 text-xs text-red-200">
                    {{ error }}
                    <button v-if="inDesktopApp()" type="button" class="ml-2 underline" @click="openInBrowser">Open in browser</button>
                </p>

                <p v-if="struggling" class="rounded border border-amber-700 bg-amber-950/40 px-2 py-1 text-xs text-amber-200">
                    This PC is struggling to keep up ({{ beatCost }} ms a beat). Fewer boxes, smaller boxes or a lower quality will help; each live camera is its own video encoder.
                </p>

                <!-- Patch 62g: one tab per shared window (client); add as many as you run -->
                <div v-if="sources.length" class="flex flex-wrap items-center gap-1 text-xs">
                    <div
                        v-for="item in sources"
                        :key="item.key"
                        class="flex items-center gap-1 rounded-md border px-2 py-1"
                        :class="item.key === currentSource?.key ? 'border-fuchsia-600 bg-fuchsia-950/30 font-semibold' : 'border-border text-muted-foreground'"
                    >
                        <button type="button" class="flex items-center gap-1" @click="currentKey = item.key">
                            <span v-if="liveIn(item)" class="size-1.5 rounded-full bg-red-500" />{{ item.client }}<span v-if="liveIn(item)" class="font-normal text-red-400">· {{ liveIn(item) }} on</span>
                            <span v-if="appActive.character === item.client && appActive.idleMs < 3000" class="font-normal text-amber-300" title="You're playing this client: its watch areas still watch, but want stronger proof (your mouse and D-scan come and go; a ship that lands stays)">· you're playing</span>
                        </button>
                        <select
                            v-if="item.key === currentSource?.key && item.kind === 'window' && clientChoices.length"
                            class="rounded border border-border bg-background px-1 py-0 text-[11px] font-normal"
                            title="Which client this window is (its boxes, sound and camera names follow)"
                            :value="item.client"
                            @change="(event) => renameSource(item, (event.target as HTMLSelectElement).value)"
                        >
                            <option v-if="!clientChoices.includes(item.client)" :value="item.client">{{ item.client }}</option>
                            <option v-for="name in clientChoices" :key="name" :value="name" :disabled="name !== item.client && sources.some((other) => other.client === name)">{{ name }}</option>
                        </select>
                        <button type="button" class="rounded px-0.5 text-muted-foreground hover:text-red-400" title="Stop sharing this window" @click="closeByHand(item)">✕</button>
                    </div>
                    <button v-if="!appCapture" type="button" class="rounded-md border border-dashed border-border px-2 py-1 text-muted-foreground hover:text-foreground" title="Share another client's window too" @click="pick('window')">+ Another EVE window</button>
                    <span v-for="(status, name) in feedStatus" v-show="FEED_TEXT[status]" :key="name" class="text-amber-300">{{ name }}: {{ FEED_TEXT[status] }}</span>
                </div>

                <!-- Patch 62k: the whole client at once (the map's pilot tab and hole watcher do the same) -->
                <div v-if="currentSource" class="flex flex-wrap items-center gap-2 rounded-md border border-border px-2 py-1.5 text-xs">
                    <span class="font-semibold">{{ currentSource.client }}</span>
                    <button
                        type="button"
                        class="rounded px-2 py-0.5 font-semibold text-white disabled:opacity-40"
                        :class="clientOn(currentSource.client) ? 'bg-neutral-700 hover:bg-neutral-600' : 'bg-red-700 hover:bg-red-600'"
                        :disabled="!workingBoxes(currentSource.client).length"
                        :title="clientOn(currentSource.client) ? 'Stop every camera and watch area of this window' : 'Start every camera and watch area of this window'"
                        @click="setClientOn(currentSource.client, !clientOn(currentSource.client))"
                    >
                        {{ clientOn(currentSource.client) ? 'Turn off' : 'Turn on' }}
                    </button>
                    <label class="flex items-center gap-1">
                        Watching
                        <select
                            :value="clientPin(currentSource.client)"
                            class="h-7 max-w-64 rounded border border-border bg-background px-1"
                            title="Every camera and watch area of this window follows this hole (and the hole goes on Watching)"
                            @change="(event) => setClientPin(currentSource?.client ?? '', (event.target as HTMLSelectElement).value)"
                        >
                            <option value="">Nothing pinned</option>
                            <optgroup v-if="places.holes?.length" label="Holes not jumped yet (dotted)">
                                <option v-for="hole in places.holes" :key="hole.id" :value="`h:${hole.id}`">{{ hole.name }}</option>
                            </optgroup>
                            <optgroup label="Holes (pipes)">
                                <option v-for="pipe in places.connections" :key="pipe.id" :value="`c:${pipe.id}`">{{ pipe.name }}</option>
                            </optgroup>
                            <optgroup label="Systems">
                                <option v-for="system in places.systems" :key="system.id" :value="`s:${system.id}`">{{ system.name }}</option>
                            </optgroup>
                        </select>
                    </label>
                    <span class="text-muted-foreground">The map's pilot tab and hole watcher can do this too.</span>
                    <button type="button" class="ml-auto rounded border border-border px-2 py-0.5 text-muted-foreground hover:text-red-400" title="Remove every box of this window and start again" @click="startOver">
                        {{ startingOver ? 'Sure? Click again' : 'Start over' }}
                    </button>
                </div>
                <p v-if="currentSource?.guessed" class="flex flex-wrap items-center gap-2 rounded border border-amber-600 bg-amber-950/40 px-2 py-1 text-xs text-amber-100">
                    Couldn't tell which client this window is, so it's called {{ currentSource.client }} for now. Pick the right one in the tab's menu (each client keeps its own boxes).
                </p>
                <p v-if="currentSource && homelessBoxes.length" class="flex flex-wrap items-center gap-2 rounded border border-amber-800 bg-amber-950/30 px-2 py-1 text-xs text-amber-100">
                    {{ homelessBoxes.length }} box{{ homelessBoxes.length === 1 ? '' : 'es' }} from before windows had their own (not tied to any client).
                    <button type="button" class="underline" @click="adoptHomeless">Give them to {{ currentSource.client }}</button>
                    <button type="button" class="underline" @click="dropHomeless">Delete them</button>
                </p>

                <div v-show="source" ref="stage" class="relative w-full touch-none overflow-hidden rounded-md border border-border bg-black select-none" @pointerdown.self="(event) => down(event)" @pointermove="move" @pointerup="up">
                    <video
                        v-for="item in sources"
                        v-show="item.key === currentSource?.key"
                        :key="item.key"
                        :ref="(element) => setVideo(item, element)"
                        class="pointer-events-none block h-auto w-full"
                        autoplay
                        playsinline
                        muted
                    />
                    <div
                        v-for="box in visibleBoxes"
                        :key="box.key"
                        class="absolute cursor-move"
                        :class="[selected === box.key ? ROLE_STYLE[roleOf(box)].selected : ROLE_STYLE[roleOf(box)].idle, runs.get(box.key)?.state === 'live' && roleOf(box) === 'camera' ? 'shadow-[0_0_0_1px_var(--color-red-500)]' : '']"
                        :style="boxStyle(box)"
                        @pointerdown.stop="(event) => down(event, box)"
                    >
                        <span class="absolute -top-5 left-0 rounded px-1 text-[10px] whitespace-nowrap" :class="ROLE_STYLE[roleOf(box)].tag">
                            <span v-if="runs.get(box.key)?.state === 'live'" class="mr-1 inline-block size-1.5 rounded-full" :class="roleOf(box) === 'watch' ? 'bg-sky-400' : 'bg-red-500'" />{{ roleOf(box) === 'watch' ? '👁 ' : roleOf(box) === 'hide' ? '⬛ ' : '📹 ' }}{{ box.name }}
                        </span>
                        <span class="absolute right-0 bottom-0 size-3 cursor-se-resize bg-fuchsia-400" @pointerdown.stop="(event) => down(event, box, 'size')" />
                    </div>
                </div>
                <!-- Patch 62n: what was shared last time, a click each (each client's boxes and on / off come back with it) -->
                <div v-if="toShareAgain.length" class="flex flex-wrap items-center gap-2 rounded-md border border-purple-800 bg-purple-950/30 px-3 py-2 text-xs">
                    <span class="font-semibold text-purple-100">Last time:</span>
                    <Button v-for="client in toShareAgain" :key="client" size="sm" variant="outline" class="h-7" :title="appCapture ? `Shares ${client}'s client` : `Opens the window picker: pick EVE - ${client}`" @click="appCapture ? shareAppClient(client) : pick('window', client)">
                        <Video class="mr-1 size-3.5" /> {{ client }}
                    </Button>
                    <span class="text-muted-foreground">{{ appCapture ? 'A click each (they come back by themselves when their client is open)' : 'Pick that client\'s EVE window in the picker' }}; its boxes, and its camera if it was on, come back.</span>
                </div>
                <div v-if="!source" class="flex flex-col gap-2 rounded-md border border-dashed border-border p-6 text-sm text-muted-foreground">
                    <p class="font-medium text-foreground">Pick what to share, then draw boxes on it.</p>
                    <p>· <b>An EVE window</b>: one client. Then draw boxes on it:</p>
                    <p class="pl-3">📹 <b>Camera</b>: streamed to the map and recorded (the hole, a structure, the whole client).</p>
                    <p class="pl-3">👁 <b>Trigger</b>: not streamed, it only watches for a change and reports it: a small box tight on the hole (wobble), one on the overview (ships in / out), on the probe scanner (results change) or on local (pilots in / out).</p>
                    <p class="pl-3">⬛ <b>Hide area</b>: blacked out of every camera, still and clip.</p>
                    <p>· <b>Several clients</b>: “+ Another EVE window” for each one. Every window keeps its own boxes, and in the app its boxes hear only that client.</p>
                    <p>· <b>Sound</b>: tick “Share with system audio” in Chrome's picker. It's the whole computer's sound, every client mixed: mute the other EVE clients in Windows' Volume mixer (each client is listed there) so only the watching client is heard. With several boxes listening, the sound only backs up a jump a box's picture saw.</p>
                    <p>· Keep this tab open in its own window. Behind EVE is fine; minimised isn't. Nothing is sent to the game.</p>
                    <p v-if="boxes.length" class="text-xs">Your {{ boxes.length }} box{{ boxes.length === 1 ? '' : 'es' }} from last time come back when you share.</p>
                </div>
            </section>

            <aside class="flex w-full shrink-0 flex-col gap-2 lg:w-96">
                <div class="flex items-center gap-2">
                    <h2 class="text-sm font-semibold">Boxes</h2>
                    <Button size="sm" variant="ghost" class="ml-auto h-7" :disabled="!source" @click="addBox(true)">Whole picture</Button>
                </div>
                <div class="flex flex-col gap-1 rounded-md border border-border p-2 text-xs">
                    <span class="text-muted-foreground">Drag on the picture to draw a…</span>
                    <div class="flex overflow-hidden rounded border border-border">
                        <button
                            v-for="choice in ROLE_CHOICES"
                            :key="choice.role"
                            type="button"
                            class="flex-1 px-2 py-1"
                            :class="drawRole === choice.role ? 'bg-muted font-semibold' : 'text-muted-foreground'"
                            :title="choice.hint"
                            @click="drawRole = choice.role"
                        >
                            {{ choice.label }}
                        </button>
                    </div>
                    <Button size="sm" variant="ghost" class="h-6 self-start px-1" :disabled="!source" @click="addBox(false, drawRole)"><Plus class="mr-1 size-3.5" /> Add one in the middle</Button>
                </div>
                <div
                    v-for="box in visibleBoxes"
                    :key="box.key"
                    class="flex flex-col gap-2 rounded-md border p-2 text-xs"
                    :class="selected === box.key ? 'border-fuchsia-600 bg-fuchsia-950/20' : 'border-border'"
                    @click="selected = box.key"
                >
                    <div class="flex items-center gap-2">
                        <input v-model="box.name" class="h-7 min-w-0 flex-1 rounded border border-border bg-background px-2 text-xs" maxlength="80" placeholder="Name on the map" />
                        <span class="shrink-0 text-[11px]" :class="runs.get(box.key)?.state === 'live' ? 'text-red-400' : 'text-muted-foreground'">{{ runs.get(box.key) ? STATE_LABEL[runs.get(box.key)!.state] : 'Off' }}</span>
                        <template v-if="runs.get(box.key)">
                            <button type="button" class="rounded p-1 hover:bg-muted" :title="runs.get(box.key)!.state === 'paused' ? 'Resume' : 'Pause'" @click.stop="togglePause(box)">
                                <Play v-if="runs.get(box.key)!.state === 'paused'" class="size-3.5" /><Pause v-else class="size-3.5" />
                            </button>
                            <button type="button" class="rounded p-1 text-red-400 hover:bg-muted" title="Stop" @click.stop="stopBox(box)"><Square class="size-3.5" /></button>
                        </template>
                        <span v-else-if="roleOf(box) === 'hide'" class="text-[11px] text-muted-foreground">hidden from all</span>
                        <button v-else-if="roleOf(box) === 'watch'" type="button" class="rounded bg-sky-700 px-2 py-1 font-semibold text-white hover:bg-sky-600 disabled:opacity-40" :disabled="!source" @click.stop="startBox(box)">Watch</button>
                        <button v-else type="button" class="rounded bg-red-700 px-2 py-1 font-semibold text-white hover:bg-red-600 disabled:opacity-40" :disabled="!source" @click.stop="startBox(box)">Go live</button>
                        <button type="button" class="rounded p-1 text-muted-foreground hover:bg-muted hover:text-red-400" title="Remove the box" @click.stop="removeBox(box)"><Trash2 class="size-3.5" /></button>
                    </div>
                    <p v-if="runs.get(box.key)?.error" class="text-red-300">{{ runs.get(box.key)!.error }}</p>
                    <p v-if="selected === box.key && roleOf(box) === 'hide'" class="text-muted-foreground">Blacked out of every camera, still and clip (drag it over what nobody should see).</p>
                    <div v-if="selected === box.key && roleOf(box) !== 'hide'" class="grid grid-cols-[5.5rem_1fr] items-center gap-x-2 gap-y-1.5">
                        <template v-if="roleOf(box) === 'watch'">
                            <label>Watch for</label>
                            <select v-model="box.detect" class="h-7 rounded border border-border bg-background px-1">
                                <option v-for="item in WATCHES" :key="item.value" :value="item.value">{{ item.label }}</option>
                            </select>
                            <span />
                            <p class="text-[11px] text-muted-foreground">{{ WATCHES.find((item) => item.value === box.detect)?.hint }}</p>
                            <label>Strictness</label>
                            <div class="flex items-center gap-2">
                                <input
                                    :value="box.strictness ?? DEFAULT_STRICTNESS"
                                    type="range"
                                    min="1"
                                    max="10"
                                    step="1"
                                    class="flex-1"
                                    title="1: the slightest change counts · 10: only a clear one (fewer false alarms)"
                                    @input="(event) => (box.strictness = Number((event.target as HTMLInputElement).value))"
                                />
                                <span class="w-5 text-right">{{ box.strictness ?? DEFAULT_STRICTNESS }}</span>
                            </div>
                        </template>
                        <template v-else>
                            <label>What it shows</label>
                            <select :value="box.kind" class="h-7 rounded border border-border bg-background px-1" @change="setKind(box, ($event.target as HTMLSelectElement).value as TKind)">
                                <option v-for="kind in KINDS" :key="kind.value" :value="kind.value">{{ kind.label }}</option>
                            </select>
                        </template>
                        <label>On the map</label>
                        <select v-model="box.pin" class="h-7 rounded border border-border bg-background px-1">
                            <option value="">Not pinned</option>
                            <optgroup v-if="places.holes?.length" label="Holes not jumped yet (dotted)">
                                <option v-for="hole in places.holes" :key="hole.id" :value="`h:${hole.id}`">{{ hole.name }}</option>
                            </optgroup>
                            <optgroup label="Holes (pipes)">
                                <option v-for="pipe in places.connections" :key="pipe.id" :value="`c:${pipe.id}`">{{ pipe.name }}</option>
                            </optgroup>
                            <optgroup label="Systems">
                                <option v-for="system in places.systems" :key="system.id" :value="`s:${system.id}`">{{ system.name }}</option>
                            </optgroup>
                        </select>
                        <label>With camera</label>
                        <label class="flex items-center gap-2" title="Turning this client's camera on (here, a pilot tab or the hole watcher) starts this box too">
                            <input :checked="box.auto !== false" type="checkbox" @change="(event) => (box.auto = (event.target as HTMLInputElement).checked)" />
                            <span>Starts when the camera turns on</span>
                        </label>
                        <template v-if="roleOf(box) === 'camera'">
                            <label>Stream</label>
                            <label class="flex items-center gap-2" title="On: it watches and records here, and only sends the picture while someone has it open (clips still go up when something happens)">
                                <input :checked="Boolean(box.onDemand)" type="checkbox" @change="(event) => (box.onDemand = (event.target as HTMLInputElement).checked)" />
                                <span>Only while someone watches</span>
                            </label>
                            <label>Quality</label>
                            <select v-model="box.quality" class="h-7 rounded border border-border bg-background px-1">
                                <option v-for="(quality, key) in QUALITY" :key="key" :value="key">{{ quality.label }}</option>
                            </select>
                            <label>Also watch</label>
                            <select v-model="box.detect" class="h-7 rounded border border-border bg-background px-1" title="Triggers do this better: draw a 👁 trigger over just the part to watch">
                                <option value="off">Off (use triggers)</option>
                                <option v-for="item in WATCHES" :key="item.value" :value="item.value">{{ item.label }}</option>
                            </select>
                        </template>
                        <template v-if="box.client">
                            <label>While on it</label>
                            <label class="flex items-center gap-2" title="No alerts from this box while this client is the window in front (and for 3 s after you leave it): your own clicking, D-scan and camera moves won't set it off">
                                <input :checked="Boolean(box.quietWhenFront)" type="checkbox" @change="(event) => (box.quietWhenFront = (event.target as HTMLInputElement).checked)" />
                                <span>
                                    No alerts while I'm on {{ box.client }}
                                    <span v-if="quietSkipped[box.key]" class="text-muted-foreground">({{ quietSkipped[box.key] }} skipped)</span>
                                </span>
                            </label>
                        </template>
                        <label>Listen</label>
                        <label v-if="clientAudio" class="flex items-center gap-2" title="This window's client only: the app records that client's sound by itself">
                            <input v-model="box.listen" type="checkbox" :disabled="!box.client" @change="refreshAppClients()" />
                            <span>{{ box.client ? `${box.client}'s client sound` : 'Share a window first' }}<span v-if="box.client && appClients.length && !appClients.includes(box.client)" class="text-amber-300"> (no “EVE - {{ box.client }}” window found)</span></span>
                        </label>
                        <label v-else class="flex items-center gap-2" :class="audioTrack ? '' : 'opacity-50'">
                            <input v-model="box.listen" type="checkbox" :disabled="!audioTrack" />
                            <span>{{ audioTrack ? 'Activation sound counts for this box' : 'Share again with “Share with system audio” on' }}</span>
                        </label>
                        <template v-if="clientAudio && box.listen && box.client">
                            <span />
                            <div class="flex items-center gap-2">
                                <span class="h-1.5 flex-1 overflow-hidden rounded bg-muted" :title="`${box.client}'s client sound`"><span class="block h-full bg-sky-500 transition-all" :style="{ width: `${appLevels[box.client ?? ''] ?? 0}%` }" /></span>
                                <button type="button" class="rounded border border-border px-1.5 text-[11px] hover:bg-muted disabled:opacity-50" :disabled="appLearning !== null || !runs.get(box.key)" :title="runs.get(box.key) ? 'The next loud moment in this client is the activation sound' : 'Go live first'" @click="learnFromApp(box.client ?? '')">
                                    {{ appLearning === box.client ? 'Listening… (30 s)' : 'Learn' }}
                                </button>
                            </div>
                            <span v-if="appAudioErrors[box.client ?? '']" />
                            <p v-if="appAudioErrors[box.client ?? '']" class="text-red-300">{{ appAudioErrors[box.client ?? ''] }}</p>
                        </template>
                        <template v-if="share_links.length && roleOf(box) === 'camera'">
                            <label class="self-start">Guests</label>
                            <div class="flex flex-col gap-0.5">
                                <label v-for="link in share_links" :key="link.id" class="flex items-center gap-2">
                                    <input v-model="box.guests" type="checkbox" :value="link.id" />
                                    <span class="truncate">{{ link.label || `Link #${link.id}` }} <span class="text-muted-foreground">{{ link.permanent ? '· permanent' : '' }}</span></span>
                                </label>
                            </div>
                        </template>
                    </div>
                    <div v-if="runs.get(box.key) && box.detect === 'flash'" class="flex items-center gap-2" title="How much it's changing right now; a jump should stand far above the usual">
                        <span class="text-muted-foreground">Movement</span>
                        <span class="h-1.5 flex-1 overflow-hidden rounded bg-muted"><span class="block h-full bg-fuchsia-500 transition-all" :style="{ width: `${levels[box.key] ?? 0}%` }" /></span>
                    </div>
                    <p v-if="blindBoxes.has(box.key)" class="flex items-center gap-2 text-amber-300">
                        <span>🚫 The hole isn't in this box any more</span>
                        <button type="button" class="rounded border border-amber-400/60 px-1.5 hover:bg-amber-500/20" title="It is, it only looks different (another angle or zoom): learn it again" @click="holeIsThere(box.key)">It's there</button>
                    </p>
                    <p v-if="runs.get(box.key)?.hits" class="text-purple-300">
                        {{ hitSummary(runs.get(box.key)!) }} · last {{ runs.get(box.key)!.lastHit }}
                    </p>
                </div>
                <div v-if="clientAudio" class="flex flex-col gap-1 rounded-md border border-border p-2 text-xs">
                    <p class="font-semibold">Activation sound (app)</p>
                    <p class="text-muted-foreground">
                        Each box listens to its own client only, so Discord and the other clients can't set it off. {{ learned ? 'Learned.' : 'Teach it once: Go live, press Learn on a listening box, then let a ship jump (or play the sound) within 30 s.' }}
                    </p>
                </div>
                <div v-else-if="audioTrack" class="flex flex-col gap-1 rounded-md border border-border p-2 text-xs">
                    <p class="font-semibold">Activation sound</p>
                    <p class="text-muted-foreground">
                        {{ learned ? 'Learned. Teach it again if it misses jumps or hears other things.' : 'Not learned yet: press Learn, then let a ship jump (or play the sound) within 30 s.' }}
                        Discord and other clients are in the same sound: mute what you can in Windows' Volume mixer (each EVE client has its own slider there).
                    </p>
                    <Button size="sm" variant="outline" class="h-7 self-start" :disabled="learning" @click="learn">{{ learning ? 'Listening… (30 s)' : 'Learn' }}</Button>
                </div>
                <p v-if="selectedBox" class="text-[11px] text-muted-foreground">Drag on the picture to draw a box, drag a box to move it, its pink corner to size it.</p>
            </aside>
        </div>
    </AppLayout>
</template>
