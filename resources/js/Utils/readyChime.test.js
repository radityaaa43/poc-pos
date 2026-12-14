import { describe, expect, it, vi } from "vitest";
import playChime from "./readyChime";

describe("ready chime", () => {
    it("plays two tones, one after the other, and stops both", () => {
        const tones = [];
        const context = {
            currentTime: 10,
            destination: {},
            createOscillator: () => {
                const tone = { frequency: {}, connect: vi.fn(), start: vi.fn(), stop: vi.fn() };
                tones.push(tone);
                return tone;
            },
            createGain: () => ({ gain: { setValueAtTime: vi.fn(), exponentialRampToValueAtTime: vi.fn() }, connect: vi.fn() }),
        };

        playChime(context);

        expect(tones.map((tone) => tone.frequency.value)).toEqual([880, 1320]);
        expect(tones.map((tone) => tone.start.mock.calls[0][0])).toEqual([10, 10.18]);
        expect(tones.every((tone) => tone.stop.mock.calls.length === 1)).toBe(true);
    });
});
