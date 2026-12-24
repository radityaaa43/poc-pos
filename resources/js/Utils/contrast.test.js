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
const onWhite = (name) => 1.05 / (luminance(token(name)) + 0.05);

describe("text contrast on white", () => {
    it.each([
        ["primary-500", "the primary button, white text"],
        ["warning-700", "Edit on the user cards"],
        ["slate-500", "muted text"],
    ])("%s reaches 4.5:1 (%s)", (name) => {
        expect(onWhite(name)).toBeGreaterThanOrEqual(4.5);
    });
});
