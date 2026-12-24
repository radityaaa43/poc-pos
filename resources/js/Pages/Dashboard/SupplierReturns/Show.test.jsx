import { describe, it, expect, vi, beforeEach } from "vitest";
import { render, screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { router } from "@inertiajs/react";
import "@/i18n";
import Show from "./Show";

vi.mock("@inertiajs/react", () => ({
    Head: () => null,
    Link: ({ children }) => <a>{children}</a>,
    router: { post: vi.fn() },
    useForm: () => ({}),
}));
vi.mock("@/Layouts/DashboardLayout", () => ({ default: ({ children }) => children }));
vi.mock("@/Utils/authorization", () => ({ useAuthorization: () => ({ can: () => true }) }));

const mount = () => render(<Show return={{ id: 9, document_number: "RS-0001", status: "draft", items: [] }} />);
const open = async (button, title) => {
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull()); // the last one is still fading out
    await userEvent.click(screen.getByRole("button", { name: button }));
    return screen.findByRole("dialog", { name: title });
};

beforeEach(() => {
    vi.clearAllMocks();
    globalThis.route = (name) => `/${name}`;
});

describe("SupplierReturn actions", () => {
    it.each([
        ["Selesaikan Retur", "Selesaikan retur ini?", "Stok akan berkurang sesuai jumlah retur. Tindakan ini tidak bisa dibatalkan.", "Selesaikan Retur", "Batal", "supplier-returns.complete"],
        ["Batalkan", "Batalkan retur ini?", "RS-0001 tidak bisa dilanjutkan lagi. Stok tidak berubah.", "Batalkan Retur", "Kembali", "supplier-returns.cancel"],
    ])("%s asks first and posts once", async (button, title, text, yes, back, routeName) => {
        mount();
        let dialog = await open(button, title);
        expect(within(dialog).getByText(text)).toBeInTheDocument();
        expect(router.post).not.toHaveBeenCalled();

        await userEvent.click(within(dialog).getByRole("button", { name: back }));
        expect(router.post).not.toHaveBeenCalled();

        dialog = await open(button, title);
        await userEvent.click(within(dialog).getByRole("button", { name: yes }));
        expect(router.post).toHaveBeenCalledTimes(1);
        expect(router.post).toHaveBeenCalledWith(`/${routeName}`, {}, expect.any(Object));
    });
});
