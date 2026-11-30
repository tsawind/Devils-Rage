<script setup lang="ts">
import MapCameraController from '@/actions/App/Http/Controllers/MapCameraController';
import { useCameras } from '@/composables/useCameras';
import useUser from '@/composables/useUser';
import { getUserChannelName } from '@/const/channels';
import { CameraDirectEvent } from '@/const/events';
import { jsonFetch } from '@/lib/jsonFetch';
import { watch as watchRelay, type TRelayPass, type TRtcSession } from '@/lib/cameras/rtc';
import { driverHeaders } from '@/lib/windowDriver';
import { useEcho } from '@laravel/echo-vue';
import { onBeforeUnmount, onMounted, ref, watch } from 'vue';

/**
 * Patch 62: one camera, live. Asks the mapper for a watch pass, then the relay for the
 * video; tries again on its own when the link drops. Muted unless asked.
 */
const { cameraId, muted = true } = defineProps<{ cameraId: number; muted?: boolean }>();
// Patch 62i: the picture's own size (for cropping windows).
const emit = defineEmits<{ size: [width: number, height: number] }>();
function reportSize(): void {
    if (video.value && video.value.videoWidth > 0) emit('size', video.value.videoWidth, video.value.videoHeight);
}

const video = ref<HTMLVideoElement | null>(null);
// Patch 62i: 'off' is the mapper saying no (the camera stopped, or not yours to watch);
// 'busy' is the mapper not answering (e.g. while it updates), which used to read as "not allowed".
const state = ref<'connecting' | 'live' | 'lost' | 'off' | 'busy'>('connecting');
let session: TRtcSession | null = null;
let retry: ReturnType<typeof setTimeout> | null = null;
let closed = false;

// ---- Patch 62q: your own camera straight from your share window -----------------------------
// No relay: your share window sends it window to window (this PC or your home network). The
// mapper only passes the offer and answer along your own channel. Falls back to the relay.
const { cameras } = useCameras();
const user = useUser();
const direct = ref(false);
/** Patch 62r: why it went through the relay instead (shown on the picture). */
const directWhy = ref<string | null>(null);
let directPc: RTCPeerConnection | null = null;
let directKey = '';
let answered: ((sdp: string) => void) | null = null;
const userId = user.value?.id;
if (userId) {
    useEcho<{ camera_id: number; key: string; step: string; sdp: string }>(getUserChannelName(userId), CameraDirectEvent, (event) => {
        if (event.step === 'answer' && event.key === directKey && answered) {
            const resolve = answered;
            if (event.sdp) resolve(event.sdp);
            else void fetchAnswer(directKey).then((sdp) => sdp && resolve(sdp));
        }
    });
}
const isMine = () => cameras.value.find((camera) => camera.id === cameraId)?.mine === true;

/** 30 Nov: the share window's answer, waiting on the mapper. */
async function fetchAnswer(key: string): Promise<string | null> {
    const answer = await jsonFetch<{ sdp: string | null }>(MapCameraController.directSdp(cameraId, { query: { key, step: 'answer' } }).url);
    // The mapper trims what it's sent: SDP lines end with CRLF.
    return answer?.sdp ? answer.sdp.replace(/\s*$/, '\r\n') : null;
}

async function connectDirect(): Promise<boolean> {
    if (!userId || !isMine() || typeof RTCPeerConnection === 'undefined') return false;
    directKey = Math.random().toString(36).slice(2, 12);
    const pc = new RTCPeerConnection();
    directPc = pc;
    const transceiver = pc.addTransceiver('video', { direction: 'recvonly' });
    // Patch 62r: VP8 only (what the share window sends): Chrome's full codec list made the
    // offer too big to pass along, so it always fell back to the relay.
    try {
        const codecs = (RTCRtpReceiver.getCapabilities('video')?.codecs ?? []).filter((codec) => /^video\/(vp8|rtx)$/i.test(codec.mimeType));
        if (codecs.length) transceiver.setCodecPreferences(codecs);
    } catch {
        // Older browsers: the full list.
    }
    pc.addEventListener('track', (event) => {
        const stream = event.streams[0] ?? new MediaStream([event.track]);
        if (video.value && video.value.srcObject !== stream) video.value.srcObject = stream;
    });
    try {
        await pc.setLocalDescription(await pc.createOffer());
        await gathered(pc);
        const key = directKey;
        const answer = new Promise<string | null>((resolve) => {
            answered = resolve;
            // 30 Nov: ask the mapper too, in case the "it's there" message never comes.
            const started = Date.now();
            const poll = async (): Promise<void> => {
                if (answered !== resolve || closed) return;
                const sdp = Date.now() - started > 1500 ? await fetchAnswer(key) : null;
                if (sdp) resolve(sdp);
                else if (Date.now() - started > 9000) resolve(null);
                else setTimeout(() => void poll(), 700);
            };
            setTimeout(() => void poll(), 700);
        });
        const sent = await jsonFetch<{ sent: boolean }>(MapCameraController.direct(cameraId).url, 'POST', { key: directKey, step: 'offer', sdp: pc.localDescription?.sdp ?? '' });
        if (!sent) throw new Error(`the mapper didn't pass the offer on (${(pc.localDescription?.sdp ?? '').length} bytes)`);
        const sdp = await answer;
        answered = null;
        if (!sdp || closed) throw new Error('your share window didn\'t answer (reload it?)');
        await pc.setRemoteDescription({ type: 'answer', sdp });
        const connected = await new Promise<boolean>((resolve) => {
            if (pc.connectionState === 'connected') resolve(true);
            pc.addEventListener('connectionstatechange', () => {
                if (pc.connectionState === 'connected') resolve(true);
                if (pc.connectionState === 'failed') resolve(false);
            });
            setTimeout(() => resolve(pc.connectionState === 'connected'), 6000);
        });
        if (!connected) throw new Error('the two windows couldn\'t connect');
        pc.addEventListener('connectionstatechange', () => {
            if (directPc !== pc || closed) return;
            if (pc.connectionState === 'failed' || pc.connectionState === 'closed' || pc.connectionState === 'disconnected') {
                dropDirect();
                state.value = 'lost';
                retry = setTimeout(connect, 2000);
            }
        });
        direct.value = true;
        directWhy.value = null;
        state.value = 'live';
        return true;
    } catch (problem) {
        directWhy.value = problem instanceof Error ? problem.message : 'failed';
        dropDirect();
        return false;
    }
}

function dropDirect(): void {
    if (directPc) {
        directPc.close();
        if (directKey) void jsonFetch(MapCameraController.direct(cameraId).url, 'POST', { key: directKey, step: 'bye' });
    }
    directPc = null;
    direct.value = false;
}

function gathered(pc: RTCPeerConnection): Promise<void> {
    if (pc.iceGatheringState === 'complete') return Promise.resolve();
    return new Promise((resolve) => {
        pc.addEventListener('icegatheringstatechange', () => {
            if (pc.iceGatheringState === 'complete') resolve();
        });
        setTimeout(resolve, 2000);
    });
}

async function connect(): Promise<void> {
    if (closed) return;
    state.value = 'connecting';
    if (await connectDirect()) return;
    if (closed) return;
    const asked = await askForPass();
    if (closed) return;
    if (!('url' in asked)) {
        state.value = asked.refused ? 'off' : 'busy';
        retry = setTimeout(connect, asked.refused ? 15_000 : 5000);
        return;
    }
    const relay = asked;
    try {
        session = await watchRelay(
            relay,
            (stream) => {
                if (video.value && video.value.srcObject !== stream) video.value.srcObject = stream;
                state.value = 'live';
            },
            () => {
                state.value = 'lost';
                session?.stop();
                session = null;
                retry = setTimeout(connect, 3000);
            },
        );
        if (closed) session.stop();
    } catch {
        state.value = 'lost';
        retry = setTimeout(connect, 5000);
    }
}

function xsrfToken(): string {
    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
    return match ? decodeURIComponent(match[1]) : '';
}

/** The watch pass, or why not: refused (403 / 404) or no answer (anything else). */
async function askForPass(): Promise<TRelayPass | { refused: boolean }> {
    try {
        const response = await fetch(MapCameraController.watch(cameraId).url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-XSRF-TOKEN': xsrfToken(), ...driverHeaders() },
        });
        if (response.ok) return (await response.json()) as TRelayPass;
        return { refused: response.status === 403 || response.status === 404 };
    } catch {
        return { refused: false };
    }
}

function disconnect(): void {
    if (retry) clearTimeout(retry);
    retry = null;
    session?.stop();
    session = null;
    dropDirect();
}

// Patch 62m: "still watching" every minute, so a camera that streams only while someone
// watches keeps streaming (it goes back to standby a couple of minutes after the last viewer).
let stillWatching: ReturnType<typeof setInterval> | null = null;
onMounted(() => {
    void connect();
    stillWatching = setInterval(() => {
        if (state.value === 'live' && !direct.value) void askForPass();
    }, 60_000);
});
onBeforeUnmount(() => {
    closed = true;
    if (stillWatching) clearInterval(stillWatching);
    disconnect();
});
watch(
    () => cameraId,
    () => {
        disconnect();
        void connect();
    },
);

/** Always on top (the browser's picture-in-picture), e.g. over EVE. */
async function pictureInPicture(): Promise<void> {
    try {
        if (document.pictureInPictureElement) await document.exitPictureInPicture();
        else await video.value?.requestPictureInPicture();
    } catch {
        // Not supported here.
    }
}

defineExpose({ pictureInPicture, video, direct });
</script>

<template>
    <div class="relative size-full bg-black">
        <video ref="video" class="size-full object-contain" autoplay playsinline :muted="muted" @loadedmetadata="reportSize" @resize="reportSize" />
        <span v-if="state === 'live' && direct" class="pointer-events-none absolute top-1 right-1 rounded bg-emerald-900/80 px-1 text-[10px] text-emerald-100" title="Straight from your share window: not through the server">direct</span>
        <span v-else-if="state === 'live' && directWhy" class="absolute top-1 right-1 rounded bg-neutral-900/80 px-1 text-[10px] text-neutral-300" :title="`Your own camera, through the server: ${directWhy}`">relay</span>
        <div v-if="state !== 'live'" class="absolute inset-0 flex items-center justify-center text-xs text-neutral-400">
            <span v-if="state === 'connecting'" class="animate-pulse">Connecting… (a camera on standby starts in a few seconds)</span>
            <span v-else-if="state === 'lost'" class="animate-pulse">Lost the picture, trying again…</span>
            <span v-else-if="state === 'busy'" class="animate-pulse">The mapper isn't answering (updating?), trying again…</span>
            <span v-else class="px-4 text-center">This camera is off: its share window closed or stopped sending. Trying again…</span>
        </div>
    </div>
</template>
