<script setup lang="ts">
import MapCameraController from '@/actions/App/Http/Controllers/MapCameraController';
import { Popover, PopoverContent, PopoverTrigger } from '@/components/ui/popover';
import { useCameras } from '@/composables/useCameras';
import { openCameraPreview } from '@/lib/cameras/preview';
import { cameraClientFor, cameraPlaceName, controlCameraClient, startWatching, useCameraClients } from '@/composables/useCameraClients';
import { appDrawsBoxes, appHasCameras, appRunsCamerasHidden, editClientBoxes, openAppCameraWindow } from '@/lib/cameras/appAudio';
import { appEveWindows, type TAppWindow } from '@/lib/cameras/appCapture';
import { appSignal, inDesktopApp } from '@/lib/desktopApp';
import { Video } from 'lucide-vue-next';
import { computed, ref } from 'vue';

/**
 * Patch 62: the bar's 📹. How many cameras are on (purple dot while a hole just activated);
 * opens the list (click one: its live picture), the camera wall and "Share a camera".
 */
const { mapSlug, canShare = false } = defineProps<{ mapSlug: string; canShare?: boolean }>();
const { enabled, cameras, pipeActivity } = useCameras();
const busy = computed(() => pipeActivity.value.size > 0);
// Patch 62f: watch areas have no picture to show.
const videoCameras = computed(() => cameras.value.filter((camera) => camera.kind !== 'watch'));

/**
 * Patch 62c: the desktop app shows our pages itself and can't pick a window to share yet, so
 * there "Share a camera" (and the wall, so the map stays) open in the normal browser (the app's open-in-browser signal).
 */
// Patch 62d: an app with its own cameras window (and per-client sound) opens them there; an
// older app sends them to the browser.
const appWindow = appHasCameras();
const inApp = inDesktopApp() && !appWindow;
function inBrowser(event: MouseEvent, path: string): void {
    if (appWindow) {
        event.preventDefault();
        openAppCameraWindow(path);
        return;
    }
    if (!inApp) return;
    event.preventDefault();
    appSignal(`open?url=${encodeURIComponent(new URL(path, window.location.origin).href)}`);
}

/**
 * 28 Dec (Tsa: no screen pulled up for this): in the app, pick a client and what it watches right
 * here; the watching runs in the app without a window. "Boxes and settings" still opens it.
 */
const hidden = appRunsCamerasHidden();
const drawsBoxes = appDrawsBoxes();
const eveClients = ref<TAppWindow[] | null>(null);
const { places } = useCameraClients();
const starting = ref<string | null>(null);
const problem = ref<string | null>(null);
async function onOpen(open: boolean): Promise<void> {
    if (!open || !hidden || !canShare) return;
    problem.value = null;
    eveClients.value = await appEveWindows();
}
async function choose(name: string, event: Event): Promise<void> {
    const pin = (event.target as HTMLSelectElement).value;
    problem.value = null;
    if (!pin) {
        await controlCameraClient(name, { on: false, pin: '' });
        return;
    }
    starting.value = name;
    openAppCameraWindow(MapCameraController.share(mapSlug).url, true);
    const ok = await startWatching(name, pin, cameraPlaceName(pin));
    starting.value = null;
    if (!ok) problem.value = `${name} didn't start. Is that client minimized?`;
}
const pinOf = (name: string): string => {
    const client = cameraClientFor(name);
    return client?.on ? client.pin : '';
};

const KIND_LABEL: Record<string, string> = { hole: 'Hole', structure: 'Structure', other: 'Local / other', pi: 'PI scan', screen: 'Whole screen' };
</script>

<template>
    <Popover v-if="enabled" @update:open="onOpen">
        <PopoverTrigger as-child>
            <button
                type="button"
                class="relative flex items-center gap-1 rounded border border-border/50 bg-background p-1.5 text-muted-foreground hover:border-border hover:text-foreground"
                :aria-label="`Cameras (${videoCameras.length} on)`"
                :title="`Cameras (${videoCameras.length} on)`"
            >
                <Video class="size-4" :class="videoCameras.length ? 'text-purple-400' : ''" />
                <span v-if="videoCameras.length" class="text-[11px] leading-none font-semibold text-purple-300">{{ videoCameras.length }}</span>
                <span v-if="busy" class="absolute -top-0.5 -right-0.5 size-2 animate-ping rounded-full bg-fuchsia-500" />
            </button>
        </PopoverTrigger>
        <PopoverContent class="w-80 max-w-[95vw] p-3" align="start">
            <p class="mb-2 text-sm font-semibold">Cameras</p>
            <div v-if="videoCameras.length" class="mb-3 flex max-h-64 flex-col gap-1 overflow-auto">
                <button
                    v-for="camera in videoCameras"
                    :key="camera.id"
                    type="button"
                    class="flex items-center gap-2 rounded px-2 py-1 text-left text-xs hover:bg-muted"
                    @click="(event: MouseEvent) => openCameraPreview(camera.id, event.clientX, event.clientY)"
                >
                    <span class="size-2 shrink-0 rounded-full" :class="camera.status === 'live' ? 'bg-red-500' : 'bg-neutral-500'" />
                    <span class="truncate font-medium">{{ camera.name }}</span>
                    <span class="ml-auto shrink-0 text-muted-foreground">{{ KIND_LABEL[camera.kind] ?? camera.kind }} · {{ (camera.character ? camera.character + ' (' + (camera.owner ?? '?') + ')' : (camera.owner ?? '?')) }}</span>
                </button>
            </div>
            <p v-else class="mb-3 text-xs text-muted-foreground">No cameras on right now.</p>
            <div v-if="hidden && canShare" class="mb-3 flex flex-col gap-1.5 text-xs">
                <p class="font-semibold">Watch with</p>
                <p v-if="eveClients && !eveClients.length" class="text-muted-foreground">No EVE client is open.</p>
                <label v-for="client in eveClients ?? []" :key="client.name" class="flex items-center gap-2">
                    <span class="w-28 shrink-0 truncate" :class="pinOf(client.name) ? 'text-purple-300' : ''">{{ client.name }}</span>
                    <select :value="pinOf(client.name)" :disabled="starting !== null || client.minimized" class="min-w-0 flex-1 rounded border border-border bg-background px-1 py-1" @change="(event) => choose(client.name, event)">
                        <option value="">{{ client.minimized ? 'Minimized: restore it first' : starting === client.name ? 'Starting…' : 'Not watching' }}</option>
                        <optgroup label="Holes">
                            <option v-for="place in places.connections" :key="`c${place.id}`" :value="`c:${place.id}`">{{ place.name }}</option>
                        </optgroup>
                        <optgroup label="Not jumped yet">
                            <option v-for="place in places.holes" :key="`h${place.id}`" :value="`h:${place.id}`">{{ place.name }}</option>
                        </optgroup>
                        <optgroup label="Whole system">
                            <option v-for="place in places.systems" :key="`s${place.id}`" :value="`s:${place.id}`">{{ place.name }}</option>
                        </optgroup>
                    </select>
                    <button
                        v-if="drawsBoxes"
                        type="button"
                        class="shrink-0 rounded border border-border px-1.5 py-1 hover:bg-muted disabled:opacity-40"
                        :disabled="client.minimized"
                        title="Where it watches the hole, overview, probe scanner and local: drawn on the client itself"
                        @click.prevent="editClientBoxes(client.name)"
                    >
                        Boxes
                    </button>
                </label>
                <p v-if="problem" class="text-red-300">{{ problem }}</p>
            </div>
            <div class="flex gap-2">
                <a
                    :href="MapCameraController.wall(mapSlug).url"
                    target="_blank"
                    rel="noopener"
                    class="flex-1 rounded border border-border px-2 py-1 text-center text-xs hover:bg-muted"
                    @click="(event: MouseEvent) => inBrowser(event, MapCameraController.wall(mapSlug).url)"
                    >Camera wall{{ inApp ? ' ↗' : '' }}</a
                >
                <a
                    v-if="canShare"
                    :href="MapCameraController.share(mapSlug).url"
                    target="_blank"
                    rel="noopener"
                    class="flex-1 rounded border border-purple-700 bg-purple-900/40 px-2 py-1 text-center text-xs text-purple-100 hover:bg-purple-800/60"
                    :title="inApp ? 'Opens in your browser (Chrome / Edge): the app can\'t share a window yet' : drawsBoxes ? 'Guests, quality and sound: the only thing left in a window of its own' : undefined"
                    @click="(event: MouseEvent) => inBrowser(event, MapCameraController.share(mapSlug).url)"
                    >{{ drawsBoxes ? 'More settings' : hidden ? 'Boxes and settings' : 'Share a camera' }}{{ inApp ? ' ↗' : '' }}</a
                >
            </div>
        </PopoverContent>
    </Popover>
</template>
