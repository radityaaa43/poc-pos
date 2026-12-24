// @vitest-environment node
import { describe, expect, it } from "vitest";
import { ESLint } from "eslint";

// Runs the project's own ESLint config (the one `npm run lint` uses), without the suppressions baseline.
const eslint = new ESLint();
const lint = async (code) => {
    const [result] = await eslint.lintText(code, { filePath: "resources/js/Pages/Snippet.jsx" });
    return result.messages.filter((m) => m.ruleId === "no-restricted-syntax").map((m) => m.message);
};

describe("design system colour rule (DESIGN.md)", () => {
    it("reports a raw Tailwind palette class", async () => {
        const messages = await lint('export const A = () => <div className="p-2 hover:bg-red-500" />;');
        expect(messages).toHaveLength(1);
        expect(messages[0]).toMatch(/Raw Tailwind palette colour/);
    });

    it("reports a raw palette class inside a template literal", async () => {
        const messages = await lint("export const A = ({ on }) => <div className={`p-2 ${on ? 'x' : ''} text-gray-500`} />;");
        expect(messages).toHaveLength(1);
    });

    it("reports a hex colour literal", async () => {
        const messages = await lint('export const A = () => <svg fill="#4f46e5" />;');
        expect(messages).toHaveLength(1);
        expect(messages[0]).toMatch(/Hex colour/);
    });

    it("passes the semantic palettes, with opacity and dark pairs", async () => {
        const code = 'export const A = () => <div className="bg-primary-600/50 text-slate-700 dark:text-slate-200 border-danger-500 bg-white" />;';
        expect(await lint(code)).toEqual([]);
    });

    it("reports muted text that falls under 4.5:1 in either mode", async () => {
        const bad = [
            '<p className="text-slate-400">a</p>',
            '<p className="text-slate-400 dark:text-slate-400">a</p>',
            '<p className="text-slate-500">a</p>',
            '<span className={`text-sm text-slate-500`}>a</span>',
        ];
        for (const jsx of bad) expect(await lint(`export const A = () => ${jsx};`), jsx).toHaveLength(1);
    });

    it("passes the muted pair, icons and disabled controls", async () => {
        const good = [
            '<p className="dark:text-slate-400 text-slate-500">a</p>',
            '<svg className="text-slate-400" />',
            '<label className="cursor-not-allowed text-slate-400">a</label>',
        ];
        for (const jsx of good) expect(await lint(`export const A = () => ${jsx};`), jsx).toEqual([]);
    });
});
