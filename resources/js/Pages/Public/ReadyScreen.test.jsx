import React from "react";
import { cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import i18n from "@/i18n";
import useReadyScreenState from "@/Hooks/useReadyScreenState";
import playChime from "@/Utils/readyChime";
import ReadyScreen from "./ReadyScreen";

vi.mock("@inertiajs/react", () => ({ Head: () => null }));
vi.mock("@/Hooks/useReadyScreenState", () => ({ default: vi.fn((url, initial) => initial) }));
vi.mock("@/Utils/readyChime", () => ({ default: vi.fn() }));

const page = (props) => render(<ReadyScreen state="active" language="id" outlet="Malabar" screenName="TV depan" stateUrl="/s" {...props} />);

describe("order-ready screen", () => {
    beforeEach(async () => {
        await i18n.changeLanguage("id");
    });
    afterEach(() => {
        cleanup();
        vi.clearAllMocks();
        vi.unstubAllGlobals();
    });

    it("shows the outlet and the two columns", () => {
        page();

        expect(screen.getByRole("heading", { level: 1 }).textContent).toBe("Malabar");
        expect(screen.getAllByRole("heading", { level: 2 }).map((h) => h.textContent)).toEqual(["Sedang dibuat", "Siap diambil"]);
    });

    it("lists each column's numbers in the order sent, and nothing in an empty column", () => {
        useReadyScreenState.mockReturnValueOnce({ state: "active", outlet: "Malabar", preparing: ["A002", "A001"], ready: [], preparing_more: 3, ready_more: 0 });
        page();

        const items = (name) => within(screen.getByRole("list", { name })).queryAllByRole("listitem").map((item) => item.textContent);
        expect(items("Sedang dibuat")).toEqual(["A002", "A001"]);
        expect(items("Siap diambil")).toEqual([]);
        expect(screen.getByRole("list", { name: "Siap diambil" }).textContent).toBe("");
    });

    it("replaces the lists with the next answer", () => {
        useReadyScreenState.mockReturnValueOnce({ state: "active", outlet: "Malabar", preparing: ["A001"], ready: [] });
        const { rerender } = page();
        useReadyScreenState.mockReturnValueOnce({ state: "active", outlet: "Malabar", preparing: [], ready: ["A001"] });
        rerender(<ReadyScreen state="active" language="id" outlet="Malabar" screenName="TV depan" stateUrl="/s" />);

        expect(screen.getByRole("list", { name: "Sedang dibuat" }).textContent).toBe("");
        expect(screen.getByRole("list", { name: "Siap diambil" }).textContent).toBe("A001");
    });

    it("speaks the screen's language without changing the browser's", () => {
        const change = vi.spyOn(i18n, "changeLanguage");
        useReadyScreenState.mockReturnValueOnce({ state: "active", outlet: "Malabar", clock: "10:05" });
        page({ language: "en" });

        expect(screen.getByText("Updated 10:05")).toBeTruthy();
        expect(screen.getByRole("heading", { name: "Ready for pickup" })).toBeTruthy();
        expect(change).not.toHaveBeenCalled();
        expect(i18n.language).toBe("id");
    });

    it("says only that a dead link is not active, in both languages", () => {
        page({ state: "inactive", language: null, outlet: null, screenName: null });

        expect(screen.getByRole("main").textContent).toBe("Layar ini sudah tidak aktif / This screen is no longer active");
    });

    describe("sound", () => {
        const button = () => screen.queryByRole("button", { name: "Nyalakan suara" });
        const ready = (chime) => useReadyScreenState.mock.calls.at(-1)[2].onReady(["A001"], { chime });

        beforeEach(() => {
            vi.stubGlobal(
                "AudioContext",
                class {
                    resume = vi.fn();
                },
            );
        });

        it("offers the button only while the outlet's sound is on and the browser can play it", () => {
            page({ chime: false });
            expect(button()).toBeNull();
            cleanup();

            vi.stubGlobal("AudioContext", undefined);
            page({ chime: true });
            expect(button()).toBeNull();
        });

        it("chimes only after the tap, and only for an answer with sound on", () => {
            page({ chime: true });
            ready(true);
            expect(playChime).not.toHaveBeenCalled();

            fireEvent.click(button());
            expect(button()).toBeNull();

            ready(false);
            expect(playChime).not.toHaveBeenCalled();
            ready(true);
            expect(playChime).toHaveBeenCalledTimes(1);
        });

        it("stores nothing on the device", () => {
            const store = vi.spyOn(Storage.prototype, "setItem");
            page({ chime: true });
            fireEvent.click(button());

            expect(store).not.toHaveBeenCalled();
        });
    });

    it("marks a number that just turned ready with more than colour", () => {
        useReadyScreenState.mockReturnValueOnce({ state: "active", outlet: "Malabar", preparing: ["A001"], ready: ["A002", "A003"], fresh: new Set(["A002"]) });
        page();

        const [marked, plain] = within(screen.getByRole("list", { name: "Siap diambil" })).getAllByRole("listitem");
        expect(marked.getAttribute("data-new")).toBe("true");
        expect(marked.querySelector("svg")).not.toBeNull();
        expect(marked.className).toContain("ring-4");
        expect(marked.className).toContain("motion-reduce:animate-none");
        expect(plain.getAttribute("data-new")).toBeNull();
        expect(plain.querySelector("svg")).toBeNull();
        expect(within(screen.getByRole("list", { name: "Sedang dibuat" })).getByRole("listitem").getAttribute("data-new")).toBeNull();
    });

    it.each([
        ["id", "+2 lagi"],
        ["en", "+2 more"],
    ])("counts the numbers a column has no room for (%s)", (language, text) => {
        useReadyScreenState.mockReturnValueOnce({ state: "active", outlet: "Malabar", preparing: [], ready: ["A001"], preparing_more: 0, ready_more: 2 });
        page({ language });

        expect(screen.getAllByText(/^\+\d+/).map((line) => line.textContent)).toEqual([text]);
    });

    describe("a column with more numbers than fit", () => {
        // jsdom lays nothing out: a list 250 px high with a number every 100 px has room for two.
        const sizes = {
            offsetTop: function () {
                return [...this.parentElement.children].indexOf(this) * 100;
            },
            offsetHeight: () => 100,
            clientHeight: () => 250,
        };

        beforeEach(() => {
            for (const [name, get] of Object.entries(sizes)) Object.defineProperty(HTMLElement.prototype, name, { configurable: true, get });
        });
        afterEach(() => {
            for (const name of Object.keys(sizes)) delete HTMLElement.prototype[name];
        });

        it("hides what does not fit and counts it, with the server's own overflow, beside the title", () => {
            useReadyScreenState.mockReturnValueOnce({ state: "active", outlet: "Malabar", preparing: ["A001", "A002"], ready: ["B004", "B003", "B002", "B001"], ready_more: 5 });
            page();

            const items = [...screen.getByRole("list", { name: "Siap diambil" }).children];
            expect(items.map((item) => item.style.visibility)).toEqual(["", "", "hidden", "hidden"]);
            const marker = screen.getByText("+7 lagi");
            expect(marker.previousElementSibling.textContent).toBe("Siap diambil");
            expect(screen.getAllByText(/lagi$/)).toHaveLength(1);
        });
    });

    it.each([
        ["id", "Koneksi terputus, data mungkin tidak terbaru"],
        ["en", "Connection lost, data may be out of date"],
    ])("says the connection is lost and dims the columns (%s)", (language, text) => {
        useReadyScreenState.mockReturnValueOnce({ state: "active", outlet: "Malabar", ready: ["A001"], stale: true });
        page({ language });

        expect(screen.getByRole("alert").textContent).toBe(text);
        expect(screen.getAllByRole("region").map((column) => column.className.includes("opacity-50"))).toEqual([true, true]);
        expect(screen.getByText("A001")).toBeTruthy();
    });

    it("shows no banner while the answers arrive, or on a screen that is off", () => {
        page();
        expect(screen.queryByRole("alert")).toBeNull();
        expect(screen.getAllByRole("region").some((column) => column.className.includes("opacity-50"))).toBe(false);
        cleanup();

        useReadyScreenState.mockReturnValueOnce({ state: "disabled", outlet: "Malabar", stale: true });
        page();
        expect(screen.queryByRole("alert")).toBeNull();
    });

    it("says the screen is off, with no columns", () => {
        page({ state: "disabled" });

        expect(screen.getByText("Layar pesanan siap dimatikan untuk outlet ini")).toBeTruthy();
        expect(screen.queryByRole("heading", { level: 2 })).toBeNull();
    });
});
