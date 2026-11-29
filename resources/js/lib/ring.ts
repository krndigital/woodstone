// Loud, long ring for guest calls and QR orders. Plays through whatever speaker the device uses,
// including a paired Bluetooth speaker. Browsers allow sound only after one tap on the page.

let ctx: AudioContext | null = null;

const MELODY: Record<string, number[]> = {
    waiter: [880, 660, 880, 660],
    bill: [523, 659, 784, 1047],
    water: [700, 900, 700, 900],
    help: [600, 900, 600, 900],
    ping: [988, 1319, 988, 1319],
    order: [784, 988, 1175, 1568, 1175, 1568],
};

/** Call from a tap: unlocks sound for the rest of the visit. */
export function unlockSound(): void {
    try {
        ctx ??= new AudioContext();
        void ctx.resume();
    } catch {
        /* no audio on this device */
    }
}

/**
 * How a table and a cabin sound, so staff know where to go without looking:
 * table = quick sharp beeps; cabin = a slower "ding-dong" bell, lower and rounder.
 */
const PLACE = {
    table: {
        wave: 'square' as OscillatorType,
        step: 0.18,
        ring: 0.17,
        pitch: 1,
        intro: [] as number[],
    },
    cabin: {
        wave: 'sine' as OscillatorType,
        step: 0.32,
        ring: 0.6,
        pitch: 0.75,
        intro: [1319, 1047],
    },
};

/** Rings `repeats` times. A QR order rings longer and higher; a cabin sounds like a bell. */
export function ring(type: string, repeats = 3, place: string = 'table'): void {
    try {
        ctx ??= new AudioContext();
        if (ctx.state === 'suspended') void ctx.resume();
        const p = place === 'cabin' ? PLACE.cabin : PLACE.table;
        const notes = [
            ...p.intro,
            ...(MELODY[type] ?? MELODY.waiter).map((f) => f * p.pitch),
        ];
        const round = notes.length * p.step + 0.4;
        for (let r = 0; r < repeats; r++) {
            notes.forEach((f, i) => {
                const t = ctx!.currentTime + r * round + i * p.step;
                const o = ctx!.createOscillator();
                const g = ctx!.createGain();
                o.type = p.wave;
                o.frequency.value = f;
                g.gain.setValueAtTime(0.0001, t);
                g.gain.exponentialRampToValueAtTime(
                    place === 'cabin' ? 0.6 : 0.35,
                    t + 0.02,
                );
                g.gain.exponentialRampToValueAtTime(0.0001, t + p.ring);
                o.connect(g).connect(ctx!.destination);
                o.start(t);
                o.stop(t + p.ring + 0.02);
            });
        }
        navigator.vibrate?.([400, 150, 400, 150, 400]);
    } catch {
        /* sound blocked until someone taps the page */
    }
}

/** Phone / desktop notification, shown even when this tab is in the background. */
export function notify(title: string, body: string, tag: string): void {
    try {
        if ('Notification' in window && Notification.permission === 'granted') {
            new Notification(title, { body, tag, requireInteraction: true });
        }
    } catch {
        /* notifications not supported here */
    }
}

export async function askNotifications(): Promise<string> {
    if (!('Notification' in window)) return 'unsupported';
    if (Notification.permission === 'default') {
        return Notification.requestPermission();
    }
    return Notification.permission;
}
