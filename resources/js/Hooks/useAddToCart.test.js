import { describe, it, expect, vi, beforeAll, beforeEach } from "vitest";
import { renderHook, act } from "@testing-library/react";
import { router } from "@inertiajs/react";
import i18n from "@/i18n";
import useAddToCart from "./useAddToCart";
import { modifierLines } from "@/Components/Modifiers/LineModifiers";
import { cacheModifierGroups, getCachedModifierGroups } from "@/Utils/offlineDb";

vi.mock("@inertiajs/react", () => ({ router: { post: vi.fn() } }));
vi.mock("react-hot-toast", () => ({ default: { success: vi.fn(), error: vi.fn() } }));
vi.mock("@/Utils/offlineDb", () => ({
    cacheModifierGroups: vi.fn(() => Promise.resolve()),
    getCachedModifierGroups: vi.fn(() => Promise.resolve([])),
}));

const option = (id, is_default, available = true) => ({ id, is_default, available });
const groups = {
    7: [
        { id: 1, min_select: 1, max_select: 1, options: [option(11, true), option(12, false)] },
        { id: 2, min_select: 0, max_select: 1, options: [option(21, true, false)] },
    ],
};
const menu = { id: 7, title: "Kopi", menu_price: 20000 };
// Stable identity, as the Inertia prop is between renders: a new {} each render would re-run the cache effect forever.
const noGroups = {};

beforeAll(() => i18n.changeLanguage("id"));
beforeEach(() => {
    vi.clearAllMocks();
    vi.stubGlobal("route", (name) => name);
});

describe("useAddToCart", () => {
    it("sends a menu without groups straight to the cart", () => {
        const { result } = renderHook(() => useAddToCart(groups));

        act(() => expect(result.current.addToCart({ id: 8, title: "Air" })).toBe(true));

        expect(router.post).toHaveBeenCalledWith("transactions.addToCart", { product_id: 8, qty: 1, unit_id: undefined }, expect.anything());
        expect(result.current.panel).toBeNull();
    });

    it("opens the panel with the available defaults, then posts the choice", () => {
        const { result } = renderHook(() => useAddToCart(groups));

        act(() => expect(result.current.addToCart(menu)).toBe(false));

        expect(router.post).not.toHaveBeenCalled();
        expect(result.current.panel).toMatchObject({ title: "Kopi", basePrice: 20000, selected: [11] });

        act(() => result.current.panel.onAdd({ optionIds: [12], note: "less ice" }));

        expect(router.post.mock.calls[0][1]).toMatchObject({ product_id: 7, modifier_option_ids: [12], note: "less ice" });
    });

    it("keeps the panel open when a scan adds a plain product meanwhile", () => {
        const { result } = renderHook(() => useAddToCart(groups));

        act(() => void result.current.addToCart(menu));
        act(() => void result.current.addToCart({ id: 8, title: "Air" }));
        act(() => router.post.mock.calls[0][2].onSuccess());
        expect(result.current.panel).toMatchObject({ title: "Kopi" });
    });

    it("never adds a sold out menu", () => {
        const { result } = renderHook(() => useAddToCart(groups));

        act(() => expect(result.current.addToCart({ ...menu, modifiers_sold_out: true })).toBe(false));

        expect(router.post).not.toHaveBeenCalled();
        expect(result.current.panel).toBeNull();
    });

    it("caches the groups with their product while online", () => {
        renderHook(() => useAddToCart(groups));

        expect(cacheModifierGroups).toHaveBeenCalledWith([
            expect.objectContaining({ id: 1, product_id: 7 }),
            expect.objectContaining({ id: 2, product_id: 7 }),
        ]);
    });

    it("reads the cached groups, with their last availability, when offline", async () => {
        vi.spyOn(navigator, "onLine", "get").mockReturnValue(false);
        getCachedModifierGroups.mockResolvedValueOnce([
            { id: 1, product_id: 7, name: "Size", is_required: true, min_select: 1, max_select: 1, options: [option(11, true, false), option(12, false, true)] },
        ]);
        const { result } = renderHook(() => useAddToCart(noGroups));
        await act(async () => {});

        act(() => expect(result.current.addToCart(menu)).toBe(false));

        expect(result.current.panel).toMatchObject({ title: "Kopi", selected: [] });
        expect(result.current.panel.groups[0].options[0]).toMatchObject({ id: 11, available: false });
    });

    it("refreshes the groups when the props change while online", () => {
        vi.spyOn(navigator, "onLine", "get").mockReturnValue(true);
        const { result, rerender } = renderHook(({ g }) => useAddToCart(g), { initialProps: { g: groups } });

        // The same menu with its Size default sold out since the page loaded: the panel must show it at once.
        rerender({
            g: {
                7: [
                    { id: 1, min_select: 1, max_select: 1, options: [option(11, true, false), option(12, false)] },
                    { id: 2, min_select: 0, max_select: 1, options: [option(21, true, false)] },
                ],
            },
        });

        act(() => expect(result.current.addToCart(menu)).toBe(false));

        expect(result.current.panel.groups[0].options[0]).toMatchObject({ id: 11, available: false });
    });

    it("forwards the pinned add-on order so the new line joins it", () => {
        window.history.replaceState({}, "", "/app/transactions?add_on_to=42");
        const { result } = renderHook(() => useAddToCart(groups));

        act(() => result.current.addToCart({ id: 8, title: "Air" }));

        expect(router.post.mock.calls[0][1]).toMatchObject({ product_id: 8, add_on_to: "42" });
        window.history.replaceState({}, "", "/");
    });
});

describe("modifierLines", () => {
    it("lists a sale line's options with their extra price, then the note", () => {
        const item = { modifiers: [{ option_name: "Large", price_delta: 5000 }, { option_name: "Less sugar", price_delta: 0 }], note: "dingin" };

        expect(modifierLines(item)).toEqual(["+ Large 5.000", "+ Less sugar", "Catatan: dingin"]);
        expect(modifierLines({ options: [{ name: "Boba", price_delta: 3000 }] })).toEqual(["+ Boba 3.000"]);
        expect(modifierLines({})).toEqual([]);
    });
});
