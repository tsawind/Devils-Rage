/**
 * Patch 35: the "target hit" sound, made in the browser (no audio file): an
 * original, devilish "down the pipe" drop. Three quick falling blips a tritone
 * apart (the devil's interval), a distorted growl sliding down an octave, and a
 * low tolling bell. Browsers only allow sound after someone has clicked the page,
 * so the audio is unlocked on the first click or key press.
 */

let context: AudioContext | null = null;

/** Patch 37: the speaker menu's volume (0–1), applied to every mapper sound and the spoken call-out. */
let soundVolume = 0.7;
export function setSoundVolume(volume: number): void {
    soundVolume = Math.min(Math.max(volume, 0), 1);
}

function audio(): AudioContext | null {
    if (typeof window === 'undefined') return null;
    const Ctor = window.AudioContext ?? (window as unknown as { webkitAudioContext?: typeof AudioContext }).webkitAudioContext;
    if (!Ctor) return null;
    context ??= new Ctor();
    return context;
}

/** Call once on the map page: the first click / key press unlocks audio for the hit sound. */
export function unlockRageSound(): () => void {
    if (typeof window === 'undefined') return () => undefined;
    const unlock = () => {
        audio()
            ?.resume()
            .catch(() => undefined);
    };
    window.addEventListener('pointerdown', unlock, { once: true, capture: true });
    window.addEventListener('keydown', unlock, { once: true, capture: true });
    return () => {
        window.removeEventListener('pointerdown', unlock, { capture: true });
        window.removeEventListener('keydown', unlock, { capture: true });
    };
}

/**
 * Patch 40: the audio output for a sound at `volume` (times the speaker menu's volume),
 * or null when the browser has no audio. `t` is when to start.
 */
export function soundOut(volume: number): { ctx: AudioContext; master: GainNode; t: number } | null {
    const ctx = audio();
    if (!ctx) return null;
    if (ctx.state === 'suspended') {
        ctx.resume().catch(() => undefined);
    }
    const master = ctx.createGain();
    master.gain.value = Math.min(Math.max(volume, 0), 1) * soundVolume;
    master.connect(ctx.destination);
    return { ctx, master, t: ctx.currentTime + 0.02 };
}

function distortionCurve(amount: number): Float32Array<ArrayBuffer> {
    const samples = 1024;
    const curve = new Float32Array(new ArrayBuffer(samples * 4));
    for (let index = 0; index < samples; index++) {
        const x = (index * 2) / samples - 1;
        curve[index] = ((3 + amount) * x * 20 * (Math.PI / 180)) / (Math.PI + amount * Math.abs(x));
    }
    return curve;
}

/**
 * Patch 57: the roll timer's SCAN tone: press Scan now. Short, high and hard to miss over comms:
 * two bright square-wave stabs and a ringing ping a fifth above.
 */
export function playScanTone(volume = 0.8): void {
    const out = soundOut(volume);
    if (!out) return;
    const { ctx, master, t } = out;
    const stab = (start: number, frequency: number, length: number, type: OscillatorType, peak: number) => {
        const oscillator = ctx.createOscillator();
        const gain = ctx.createGain();
        oscillator.type = type;
        oscillator.frequency.setValueAtTime(frequency, start);
        gain.gain.setValueAtTime(0.0001, start);
        gain.gain.exponentialRampToValueAtTime(peak, start + 0.008);
        gain.gain.exponentialRampToValueAtTime(0.0001, start + length);
        oscillator.connect(gain).connect(master);
        oscillator.start(start);
        oscillator.stop(start + length + 0.02);
    };
    stab(t, 1318.5, 0.09, 'square', 0.22);
    stab(t + 0.12, 1318.5, 0.09, 'square', 0.22);
    stab(t + 0.24, 1975.5, 0.55, 'sine', 0.5);
}

/** Play the hit sound now (does nothing if the browser has no audio or it is still locked). */
export function playRageHitSound(volume = 1): void {
    const ctx = audio();
    if (!ctx) return;
    if (ctx.state === 'suspended') {
        ctx.resume().catch(() => undefined);
    }

    const t = ctx.currentTime + 0.02;
    const master = ctx.createGain();
    master.gain.value = Math.min(Math.max(volume, 0), 1) * soundVolume;
    // Patch 37: louder: squeezed by a compressor, then turned up (no clipping).
    const compressor = ctx.createDynamicsCompressor();
    compressor.threshold.value = -28;
    compressor.knee.value = 6;
    compressor.ratio.value = 12;
    compressor.attack.value = 0.003;
    compressor.release.value = 0.25;
    const makeup = ctx.createGain();
    makeup.gain.value = 2.2;
    master.connect(compressor).connect(makeup).connect(ctx.destination);

    // 1. Three falling blips, each a tritone below the last, each bending down as it plays.
    const blips = [622.25, 440, 311.13];
    blips.forEach((frequency, index) => {
        const start = t + index * 0.11;
        const oscillator = ctx.createOscillator();
        const gain = ctx.createGain();
        oscillator.type = 'square';
        oscillator.frequency.setValueAtTime(frequency, start);
        oscillator.frequency.exponentialRampToValueAtTime(frequency * 0.7, start + 0.1);
        gain.gain.setValueAtTime(0.0001, start);
        gain.gain.exponentialRampToValueAtTime(0.18, start + 0.01);
        gain.gain.exponentialRampToValueAtTime(0.0001, start + 0.1);
        oscillator.connect(gain).connect(master);
        oscillator.start(start);
        oscillator.stop(start + 0.12);
    });

    // 2. The drop: a distorted sawtooth growl sliding down an octave into the pipe.
    const dropStart = t + 0.36;
    const growl = ctx.createOscillator();
    const growlLow = ctx.createOscillator();
    const shaper = ctx.createWaveShaper();
    const filter = ctx.createBiquadFilter();
    const growlGain = ctx.createGain();
    growl.type = 'sawtooth';
    growlLow.type = 'sawtooth';
    growl.frequency.setValueAtTime(220, dropStart);
    growl.frequency.exponentialRampToValueAtTime(55, dropStart + 0.9);
    growlLow.frequency.setValueAtTime(155.56, dropStart);
    growlLow.frequency.exponentialRampToValueAtTime(38.89, dropStart + 0.9);
    shaper.curve = distortionCurve(60);
    filter.type = 'lowpass';
    filter.frequency.setValueAtTime(2400, dropStart);
    filter.frequency.exponentialRampToValueAtTime(260, dropStart + 0.9);
    growlGain.gain.setValueAtTime(0.0001, dropStart);
    growlGain.gain.exponentialRampToValueAtTime(0.22, dropStart + 0.05);
    growlGain.gain.exponentialRampToValueAtTime(0.0001, dropStart + 1.0);
    growl.connect(shaper);
    growlLow.connect(shaper);
    shaper.connect(filter).connect(growlGain).connect(master);
    growl.start(dropStart);
    growlLow.start(dropStart);
    growl.stop(dropStart + 1.05);
    growlLow.stop(dropStart + 1.05);

    // 3. A low bell tolling a tritone (A2 and D#3), fading out.
    const bellStart = dropStart + 0.85;
    [110, 155.56, 220.5].forEach((frequency, index) => {
        const oscillator = ctx.createOscillator();
        const gain = ctx.createGain();
        oscillator.type = 'sine';
        oscillator.frequency.value = frequency;
        gain.gain.setValueAtTime(0.0001, bellStart);
        gain.gain.exponentialRampToValueAtTime(index === 0 ? 0.3 : 0.12, bellStart + 0.02);
        gain.gain.exponentialRampToValueAtTime(0.0001, bellStart + 2.2);
        oscillator.connect(gain).connect(master);
        oscillator.start(bellStart);
        oscillator.stop(bellStart + 2.3);
    });
}

/**
 * Patch 37: a kill on a map system: a sharp crack, a burst of noise like debris, and a
 * short low boom; a capital adds a deep, longer rumble under it. Made in the browser.
 */
export function playKillSound(heavy = false, volume = 0.45): void {
    const ctx = audio();
    if (!ctx) return;
    if (ctx.state === 'suspended') {
        ctx.resume().catch(() => undefined);
    }
    const t = ctx.currentTime + 0.02;
    const master = ctx.createGain();
    master.gain.value = Math.min(Math.max(volume, 0), 1) * soundVolume;
    master.connect(ctx.destination);

    // 1. The crack and debris: a short burst of filtered noise.
    const seconds = heavy ? 1.6 : 0.9;
    const buffer = ctx.createBuffer(1, Math.floor(ctx.sampleRate * seconds), ctx.sampleRate);
    const samples = buffer.getChannelData(0);
    for (let i = 0; i < samples.length; i++) samples[i] = (Math.random() * 2 - 1) * Math.pow(1 - i / samples.length, heavy ? 2 : 3);
    const noise = ctx.createBufferSource();
    noise.buffer = buffer;
    const filter = ctx.createBiquadFilter();
    filter.type = 'lowpass';
    filter.frequency.setValueAtTime(heavy ? 2400 : 3600, t);
    filter.frequency.exponentialRampToValueAtTime(heavy ? 120 : 300, t + seconds);
    const noiseGain = ctx.createGain();
    noiseGain.gain.setValueAtTime(0.9, t);
    noiseGain.gain.exponentialRampToValueAtTime(0.001, t + seconds);
    noise.connect(filter).connect(noiseGain).connect(master);
    noise.start(t);
    noise.stop(t + seconds);

    // 2. The boom: a sine dropping fast (lower and longer for a capital).
    const boom = ctx.createOscillator();
    boom.type = 'sine';
    boom.frequency.setValueAtTime(heavy ? 90 : 140, t);
    boom.frequency.exponentialRampToValueAtTime(heavy ? 28 : 45, t + (heavy ? 1.4 : 0.5));
    const boomGain = ctx.createGain();
    boomGain.gain.setValueAtTime(heavy ? 1 : 0.8, t);
    boomGain.gain.exponentialRampToValueAtTime(0.001, t + (heavy ? 1.8 : 0.7));
    boom.connect(boomGain).connect(master);
    boom.start(t);
    boom.stop(t + (heavy ? 1.9 : 0.8));

    // 3. Capitals: a second, later rumble a tritone below, through distortion.
    if (heavy) {
        const rumble = ctx.createOscillator();
        rumble.type = 'sawtooth';
        rumble.frequency.setValueAtTime(55, t + 0.25);
        rumble.frequency.exponentialRampToValueAtTime(38.9, t + 2.2);
        const shaper = ctx.createWaveShaper();
        shaper.curve = distortionCurve(40);
        const rumbleFilter = ctx.createBiquadFilter();
        rumbleFilter.type = 'lowpass';
        rumbleFilter.frequency.value = 220;
        const rumbleGain = ctx.createGain();
        rumbleGain.gain.setValueAtTime(0.0001, t + 0.25);
        rumbleGain.gain.exponentialRampToValueAtTime(0.5, t + 0.45);
        rumbleGain.gain.exponentialRampToValueAtTime(0.001, t + 2.4);
        rumble.connect(shaper).connect(rumbleFilter).connect(rumbleGain).connect(master);
        rumble.start(t + 0.25);
        rumble.stop(t + 2.5);
    }
}

/**
 * Patch 37: the Rage Roll call-out, spoken by the browser's own voice (no audio file):
 * "Target acquired. Target acquired." The voice depends on the computer; an English
 * male-sounding voice is picked when there is one, low and a little slow.
 */
export const TARGET_CALLOUT = 'Target acquired. Target acquired.';

type TVoiceLike = { name: string; lang: string; default?: boolean };

/** The voice for call-outs: English, preferring a male-sounding one, else the default English, else any. */
export function pickCalloutVoice<T extends TVoiceLike>(voices: readonly T[]): T | null {
    const english = voices.filter((voice) => voice.lang.toLowerCase().startsWith('en'));
    const male = /\b(male|david|daniel|guy|alex|fred|george|mark|james|ryan)\b/i;
    return english.find((voice) => male.test(voice.name)) ?? english.find((voice) => voice.default) ?? english[0] ?? voices[0] ?? null;
}

if (typeof window !== 'undefined' && 'speechSynthesis' in window) {
    // Some browsers load their voices late; asking once early has them ready for the call-out.
    window.speechSynthesis.getVoices();
}

export function speakTargetAcquired(delayMs = 350): void {
    speakCallout(TARGET_CALLOUT, { delayMs, rate: 0.92, pitch: 0.6 });
}

/** Say a line out loud, in the call-out voice; a new line replaces the one being said. */
function speakCallout(text: string, { delayMs, rate, pitch }: { delayMs: number; rate: number; pitch: number }): void {
    if (typeof window === 'undefined' || !('speechSynthesis' in window)) return;
    const speak = () => {
        const synth = window.speechSynthesis;
        synth.cancel();
        const utterance = new SpeechSynthesisUtterance(text);
        const voice = pickCalloutVoice(synth.getVoices());
        if (voice) {
            utterance.voice = voice;
            utterance.lang = voice.lang;
        }
        utterance.volume = soundVolume;
        utterance.rate = rate;
        utterance.pitch = pitch;
        synth.speak(utterance);
    };
    window.setTimeout(speak, delayMs);
}

/** Patch 37: a Rage Roll target hit: the loud drop and bell, with the spoken call-out over it. */
export function playTargetAcquired(): void {
    playRageHitSound();
    speakTargetAcquired();
}

/**
 * 31 Dec (Tsa: "That thing scared me! Said target acquired. It really needs to say like 60 minutes
 * till timer"): a notice that isn't a target: two soft notes, then what it is, in a calm voice.
 */
export function playNotice(text: string): void {
    const out = soundOut(0.35);
    if (out) {
        const { ctx, master, t } = out;
        [523.25, 659.25].forEach((pitch, i) => {
            const at = t + i * 0.22;
            const note = ctx.createOscillator();
            const gain = ctx.createGain();
            note.type = 'sine';
            note.frequency.value = pitch;
            gain.gain.setValueAtTime(0.0001, at);
            gain.gain.exponentialRampToValueAtTime(0.6, at + 0.03);
            gain.gain.exponentialRampToValueAtTime(0.001, at + 0.7);
            note.connect(gain).connect(master);
            note.start(at);
            note.stop(at + 0.75);
        });
    }
    speakCallout(text, { delayMs: 800, rate: 1, pitch: 1 });
}

/**
 * Patch 62: a camera saw a hole activate. A soft falling "whoomp" with a short shimmer on top,
 * different from the kill and scan sounds so it's known without looking.
 */
export function playActivationTone(volume = 0.6): void {
    const out = soundOut(volume);
    if (!out) return;
    const { ctx, master, t } = out;
    const sweep = ctx.createOscillator();
    const sweepGain = ctx.createGain();
    sweep.type = 'sine';
    sweep.frequency.setValueAtTime(220, t);
    sweep.frequency.exponentialRampToValueAtTime(70, t + 0.6);
    sweepGain.gain.setValueAtTime(0.0001, t);
    sweepGain.gain.exponentialRampToValueAtTime(0.7, t + 0.03);
    sweepGain.gain.exponentialRampToValueAtTime(0.0001, t + 0.7);
    sweep.connect(sweepGain).connect(master);
    sweep.start(t);
    sweep.stop(t + 0.75);
    const shimmer = ctx.createOscillator();
    const shimmerGain = ctx.createGain();
    shimmer.type = 'triangle';
    shimmer.frequency.setValueAtTime(1046.5, t + 0.05);
    shimmer.frequency.linearRampToValueAtTime(1396.9, t + 0.35);
    shimmerGain.gain.setValueAtTime(0.0001, t + 0.05);
    shimmerGain.gain.exponentialRampToValueAtTime(0.12, t + 0.08);
    shimmerGain.gain.exponentialRampToValueAtTime(0.0001, t + 0.45);
    shimmer.connect(shimmerGain).connect(master);
    shimmer.start(t + 0.05);
    shimmer.stop(t + 0.5);
}
