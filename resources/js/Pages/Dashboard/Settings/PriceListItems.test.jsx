import { describe, it, expect, vi, beforeEach } from "vitest";
import { act, render, screen, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { router } from "@inertiajs/react";
import PriceListItems from "./PriceListItems";

vi.mock("@inertiajs/react", () => ({
    Head: () => null,
    Link: ({ children }) => <a>{children}</a>,
    router: { post: vi.fn(), delete: vi.fn() },
    usePage: () => ({ props: { flash: {} } }),
}));
vi.mock("@/Layouts/DashboardLayout", () => ({ default: ({ children }) => children }));

const open = async () => {
    render(<PriceListItems priceList={{ id: 2, name: "Grosir", items: [] }} products={[{ id: 5, title: "Gula", sku: "G1", sell_price: 9000 }]} />);
    await userEvent.type(screen.getByPlaceholderText("Cari produk..."), "Gula");
    await userEvent.click(screen.getByRole("button", { name: /Gula/ }));
    return screen.findByRole("dialog", { name: "Tambah harga Gula" });
};

beforeEach(() => {
    vi.clearAllMocks();
    globalThis.route = (name) => `/${name}`;
});

describe("PriceListItems price dialog", () => {
    it("sends nothing on Batal or Escape", async () => {
        let dialog = await open();
        expect(within(dialog).getByLabelText("Harga")).toHaveValue("9000");
        await userEvent.click(within(dialog).getByRole("button", { name: "Batal" }));

        await userEvent.click(screen.getByRole("button", { name: /Gula/ }));
        await screen.findByRole("dialog", { name: "Tambah harga Gula" });
        await userEvent.keyboard("{Escape}");

        expect(router.post).not.toHaveBeenCalled();
    });

    it("sends the price on Enter and shows a server error at the field", async () => {
        const dialog = await open();
        const field = within(dialog).getByLabelText("Harga");
        await userEvent.clear(field);
        await userEvent.type(field, "7500{Enter}");

        expect(router.post).toHaveBeenCalledTimes(1);
        expect(router.post).toHaveBeenCalledWith("/price-lists.items.update", { product_id: 5, price: 7500 }, expect.any(Object));

        act(() => router.post.mock.calls[0][2].onError({ price: "Harga minimal 0." }));
        expect(within(dialog).getByText("Harga minimal 0.")).toBeInTheDocument();
    });
});
