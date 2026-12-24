import { readFileSync } from "node:fs";
import { resolve } from "node:path";
import process from "node:process";
import { describe, expect, it } from "vitest";

// WCAG 2.2 AA for text (#816): read the token file, so a colour change that breaks it fails here.
const css = readFileSync(resolve(process.cwd(), "resources/css/design-tokens.css"), "utf8");

const luminance = (channels) => {
    const [r, g, b] = channels.map((value) => {
        const s = value / 255;
        return s <= 0.04045 ? s / 12.92 : ((s + 0.055) / 1.055) ** 2.4;
    });
    return 0.2126 * r + 0.7152 * g + 0.0722 * b;
};

const token = (name) => css.match(new RegExp(`--color-${name}: (\\d+) (\\d+) (\\d+);`)).slice(1).map(Number);
const ratio = (text, background) => {
    const [light, dark] = [text, background].map(luminance).sort((a, b) => b - a);
    return (light + 0.05) / (dark + 0.05);
};
const white = [255, 255, 255];

describe("text contrast", () => {
    it.each([
        ["white", "primary-500", "the primary button"],
        ["warning-700", "white", "Edit on the user cards"],
        ["slate-500", "white", "muted text on a card"],
        ["slate-500", "slate-50", "muted text on the page"],
        ["warning-800", "warning-200", "Edit on the customer cards, hovered"],
        ["danger-800", "danger-200", "Hapus on the customer cards, hovered"],
    ])("%s on %s reaches 4.5:1 (%s)", (text, background) => {
        const colour = (name) => (name === "white" ? white : token(name));
        expect(ratio(colour(text), colour(background))).toBeGreaterThanOrEqual(4.5);
    });
});
