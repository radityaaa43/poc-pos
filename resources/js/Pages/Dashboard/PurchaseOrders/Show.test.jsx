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

const mount = (status, received = 0) =>
    render(<Show order={{ id: 3, document_number: "PO-0001", status, items: [{ id: 1, qty_ordered: 10, qty_received: received, unit_price: 1000, product: { title: "Gula" } }] }} />);
const open = async (button, title) => {
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull()); // the last one is still fading out
    await userEvent.click(screen.getByRole("button", { name: button }));
    return screen.findByRole("dialog", { name: title });
};

beforeEach(() => {
    vi.clearAllMocks();
    globalThis.route = (name) => `/${name}`;
});

describe("PurchaseOrder actions", () => {
    it.each([
        ["draft", "Pesan ke Supplier", "Pesan PO ini ke supplier?", "PO-0001 akan berstatus Dipesan.", "Batal", "purchase-orders.place"],
        ["draft", "Batalkan PO", "Batalkan PO ini?", "PO-0001 tidak bisa dilanjutkan lagi.", "Kembali", "purchase-orders.cancel"],
    ])("%s: %s asks first and posts once", async (status, button, title, text, back, routeName) => {
        mount(status);
        let dialog = await open(button, title);
        expect(within(dialog).getByText(text)).toBeInTheDocument();
        expect(router.post).not.toHaveBeenCalled();

        await userEvent.click(within(dialog).getByRole("button", { name: back }));
        expect(router.post).not.toHaveBeenCalled();

        dialog = await open(button, title);
        await userEvent.click(within(dialog).getByRole("button", { name: button }));
        expect(router.post).toHaveBeenCalledTimes(1);
        expect(router.post).toHaveBeenCalledWith(`/${routeName}`, {}, expect.any(Object));
    });

    it("says received goods stay recorded when cancelling a partly received PO", async () => {
        mount("partial_received", 4);
        const dialog = await open("Batalkan PO", "Batalkan PO ini?");

        expect(within(dialog).getByText("PO-0001 tidak bisa dilanjutkan lagi. Barang yang sudah diterima tetap tercatat.")).toBeInTheDocument();
    });
});
