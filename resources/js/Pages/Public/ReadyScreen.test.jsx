import React from "react";
import { cleanup, render, screen, within } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import i18n from "@/i18n";
import useReadyScreenState from "@/Hooks/useReadyScreenState";
import ReadyScreen from "./ReadyScreen";

vi.mock("@inertiajs/react", () => ({ Head: () => null }));
vi.mock("@/Hooks/useReadyScreenState", () => ({ default: vi.fn((url, initial) => initial) }));

const page = (props) => render(<ReadyScreen state="active" language="id" outlet="Malabar" screenName="TV depan" stateUrl="/s" {...props} />);

describe("order-ready screen", () => {
    beforeEach(async () => {
        await i18n.changeLanguage("id");
    });
    afterEach(() => {
        cleanup();
        vi.clearAllMocks();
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
        expect(screen.getByRole("main").textContent).not.toContain("3");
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

    it("says the screen is off, with no columns", () => {
        page({ state: "disabled" });

        expect(screen.getByText("Layar pesanan siap dimatikan untuk outlet ini")).toBeTruthy();
        expect(screen.queryByRole("heading", { level: 2 })).toBeNull();
    });
});
