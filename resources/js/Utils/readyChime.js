const TONES = [
    [880, 0],
    [1320, 0.18],
];
const SECONDS = 0.15;

/** The order-ready screen's chime (REQ-012 AC-23): two short Web Audio tones, so there is no sound file to ship. */
export default function playChime(context) {
    for (const [frequency, delay] of TONES) {
        const start = context.currentTime + delay;
        const tone = context.createOscillator();
        const volume = context.createGain();
        tone.frequency.value = frequency;
        volume.gain.setValueAtTime(0.4, start);
        volume.gain.exponentialRampToValueAtTime(0.001, start + SECONDS);
        tone.connect(volume);
        volume.connect(context.destination);
        tone.start(start);
        tone.stop(start + SECONDS);
    }
}
