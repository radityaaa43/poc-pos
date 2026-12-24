import { describe, it, expect, vi, beforeEach, beforeAll } from "vitest";
import { fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { router } from "@inertiajs/react";
import toast from "react-hot-toast";
import i18n from "@/i18n";
import Index from "./Index";

beforeAll(() => i18n.changeLanguage("id"));

const press = async (button, confirmButton) => {
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull()); // the last one is still fading out
    await userEvent.click(screen.getByRole("button", { name: button }));
    await userEvent.click(within(await screen.findByRole("dialog")).getByRole("button", { name: confirmButton }));
};

const granted = ["dine-orders-process", "dine-orders-prepare", "dine-orders-handover"];
let permissions = granted;

vi.mock("@inertiajs/react", () => ({
    Head: () => null,
    router: { post: vi.fn() },
    usePage: () => ({ props: { auth: { user: { permissions } } } }),
}));
vi.mock("@/Layouts/DashboardLayout", () => ({ default: ({ children }) => children }));
vi.mock("@/Utils/authorization", () => ({
    useAuthorization: () => ({ can: (permission) => permissions.includes(permission) }),
}));
vi.mock("@/Components/Dashboard/Button", () => ({
    default: ({ label, onClick }) => (
        <button type="button" onClick={onClick}>
            {label}
        </button>
    ),
}));
vi.mock("react-hot-toast", () => ({ default: { success: vi.fn(), error: vi.fn() } }));

const order = (id, table, status, paymentStatus) => ({
    id,
    table: { name: table },
    status,
    item_count: 1,
    subtotal: 10000,
    payment_option: "pay_at_counter",
    items: [],
    has_kitchen_items: true, // the kitchen display tracks it; the cases for an untracked order say so
    transaction: { payment_status: paymentStatus },
});
const untracked = (id, table, status, paymentStatus) => ({ ...order(id, table, status, paymentStatus), has_kitchen_items: false });

const orders = [
    order(1, "Meja Baru", "submitted", null),
    order(2, "Meja Tunggu", "accepted", "unpaid"),
    order(3, "Meja Transfer", "accepted", "pending"),
    order(4, "Meja Lunas", "accepted", "paid"),
    order(5, "Meja Masak", "preparing", "paid"),
    order(6, "Meja Siap", "ready", "paid"),
];

const shown = () => orders.filter((o) => screen.queryByText(o.table.name)).map((o) => o.table.name);

beforeAll(() => i18n.changeLanguage("id"));
beforeEach(() => {
    permissions = granted;
    globalThis.route = (name) => `/${name}`;
});

describe("dine orders queue", () => {
    it("keeps unpaid and pending-payment orders out of the kitchen view", async () => {
        const user = userEvent.setup();
        render(<Index orders={orders} />);

        await user.click(screen.getByRole("button", { name: "Dapur" }));
        expect(shown()).toEqual(["Meja Lunas", "Meja Masak"]);

        await user.click(screen.getByRole("button", { name: "Menunggu Pembayaran" }));
        expect(shown()).toEqual(["Meja Tunggu", "Meja Transfer"]);

        await user.click(screen.getByRole("button", { name: "Penyerahan" }));
        expect(shown()).toEqual(["Meja Siap"]);
    });

    it("has no Mulai Buat, Siap or Serahkan on orders the kitchen display tracks: it owns those steps", () => {
        render(<Index orders={orders} />);

        expect(screen.queryByRole("button", { name: "Mulai Buat" })).toBeNull();
        expect(screen.queryByRole("button", { name: "Siap" })).toBeNull();
        expect(screen.queryByRole("button", { name: "Serahkan" })).toBeNull();
        expect(screen.getAllByText("Menunggu Pembayaran").length).toBeGreaterThan(0);
    });

    it("gives an order without kitchen items its order-level steps, each posting to the legacy route", async () => {
        const user = userEvent.setup();
        const { unmount } = render(<Index orders={[untracked(4, "Meja Lunas", "accepted", "paid")]} />);
        await user.click(screen.getByRole("button", { name: "Mulai Buat" }));
        expect(router.post).toHaveBeenLastCalledWith("/dine-orders.prepare", {}, expect.any(Object));
        unmount();

        const second = render(<Index orders={[untracked(5, "Meja Masak", "preparing", "paid")]} />);
        await user.click(screen.getByRole("button", { name: "Siap" }));
        expect(router.post).toHaveBeenLastCalledWith("/dine-orders.ready", {}, expect.any(Object));
        second.unmount();

        render(<Index orders={[untracked(6, "Meja Siap", "ready", "paid")]} />);
        await user.click(screen.getByRole("button", { name: "Serahkan" }));
        expect(router.post).toHaveBeenLastCalledWith("/dine-orders.serve", {}, expect.any(Object));
    });

    it("keeps the pay-first gate: no Mulai Buat on an unpaid order without kitchen items", () => {
        render(<Index orders={[untracked(2, "Meja Tunggu", "accepted", "unpaid")]} />);

        expect(screen.queryByRole("button", { name: "Mulai Buat" })).toBeNull();
        expect(screen.getAllByText("Menunggu Pembayaran").length).toBeGreaterThan(0);
    });

    it("shows Mulai Buat and Siap only to the prepare permission", () => {
        permissions = ["dine-orders-process", "dine-orders-handover"];
        render(<Index orders={[untracked(4, "Meja Lunas", "accepted", "paid"), untracked(5, "Meja Masak", "preparing", "paid")]} />);

        expect(screen.queryByRole("button", { name: "Mulai Buat" })).toBeNull();
        expect(screen.queryByRole("button", { name: "Siap" })).toBeNull();
    });

    it("has no Serahkan button on a ready order the kitchen display tracks: it is handed over there", () => {
        render(<Index orders={[{ ...order(6, "Meja Siap", "ready", "paid"), has_kitchen_items: true }]} />);

        expect(screen.queryByRole("button", { name: "Serahkan" })).toBeNull();
        expect(screen.getByText("Meja Siap")).toBeTruthy();
    });

    it("keeps Serahkan on a ready order without kitchen items, its only exit, and posts to the legacy route", async () => {
        const user = userEvent.setup();
        render(<Index orders={[{ ...order(6, "Meja Siap", "ready", "paid"), has_kitchen_items: false }]} />);

        await user.click(screen.getByRole("button", { name: "Serahkan" }));

        expect(router.post).toHaveBeenLastCalledWith("/dine-orders.serve", {}, expect.any(Object));
    });

    it("shows that Serahkan only to the hand-over permission, and never on an order that is not ready", () => {
        permissions = ["dine-orders-process", "dine-orders-prepare"];
        const { unmount } = render(<Index orders={[{ ...order(6, "Meja Siap", "ready", "paid"), has_kitchen_items: false }]} />);
        expect(screen.queryByRole("button", { name: "Serahkan" })).toBeNull();
        unmount();

        permissions = granted;
        render(<Index orders={[{ ...order(5, "Meja Masak", "preparing", "paid"), has_kitchen_items: false }]} />);
        expect(screen.queryByRole("button", { name: "Serahkan" })).toBeNull();
    });

    it("says why an add-on to a cancelled order cannot be accepted", async () => {
        const refusal = "Pesanan asal sudah dibatalkan — buat pesanan baru";
        router.post.mockImplementationOnce((url, data, options) => options.onError({ add_on_to: refusal }));
        render(<Index orders={orders} />);

        await press("Terima", "Terima");

        expect(toast.error).toHaveBeenCalledWith(refusal);
    });

    it.each([
        ["modifiers", "Opsi Large untuk Kopi tidak tersedia lagi."],
        ["stock", "Stok Kopi tidak mencukupi (tersedia: 0)."],
    ])("shows the server's %s refusal when Terima is pressed", async (key, refusal) => {
        router.post.mockImplementationOnce((url, data, options) => options.onError({ [key]: refusal }));
        toast.error.mockClear();
        render(<Index orders={orders} />);

        await press("Terima", "Terima");

        expect(toast.error).toHaveBeenCalledWith(refusal);
    });

    it.each([["Terima", "Terima"], ["Tolak", "Tolak Pesanan"]])("says an order was already processed when %s is pressed on it", async (button, confirmButton) => {
        const refusal = "Pesanan ini sudah diproses.";
        router.post.mockImplementationOnce((url, data, options) => options.onError({ order: refusal }));
        toast.error.mockClear();
        render(<Index orders={orders} />);

        await press(button, confirmButton);

        expect(toast.error).toHaveBeenCalledWith(refusal);
    });
    it("still accepts a submitted order", async () => {
        router.post.mockClear();
        render(<Index orders={orders} />);

        await press("Terima", "Batal");
        expect(router.post).not.toHaveBeenCalled();

        await press("Terima", "Terima");
        expect(router.post).toHaveBeenCalledTimes(1);
        expect(router.post).toHaveBeenLastCalledWith("/dine-orders.accept", {}, expect.any(Object));
    });

    it("rejects with the typed reason, and sends nothing on Batal", async () => {
        router.post.mockClear();
        render(<Index orders={orders} />);

        await press("Tolak", "Batal");
        expect(router.post).not.toHaveBeenCalled();

        await userEvent.click(screen.getByRole("button", { name: "Tolak" }));
        const dialog = await screen.findByRole("dialog", { name: "Tolak pesanan ini?" });
        await userEvent.type(within(dialog).getByLabelText("Alasan penolakan (opsional)"), "Habis{Enter}");

        expect(router.post).toHaveBeenCalledTimes(1);
        expect(router.post).toHaveBeenLastCalledWith("/dine-orders.reject", { reason: "Habis" }, expect.any(Object));
    });

    it("sends nothing when the reject form is submitted while it closes", async () => {
        router.post.mockClear();
        render(<Index orders={orders} />);

        await userEvent.click(screen.getByRole("button", { name: "Tolak" }));
        const dialog = await screen.findByRole("dialog", { name: "Tolak pesanan ini?" });
        const form = within(dialog).getByLabelText("Alasan penolakan (opsional)").closest("form");
        await userEvent.click(within(dialog).getByRole("button", { name: "Batal" }));
        fireEvent.submit(form);

        expect(router.post).not.toHaveBeenCalled();
    });

    it("rejects with an empty reason", async () => {
        router.post.mockClear();
        render(<Index orders={orders} />);

        await press("Tolak", "Tolak Pesanan");

        expect(router.post).toHaveBeenLastCalledWith("/dine-orders.reject", { reason: "" }, expect.any(Object));
    });

    it("warns, but still allows, accepting a QR order on a reserved table", async () => {
        const reserved = { ...order(8, "Meja Pesan", "submitted", null), table: { name: "Meja Pesan", reservation: { id: 1, time: "19:00", name: "Budi" } } };
        render(<Index orders={[reserved]} />);

        await userEvent.click(screen.getByRole("button", { name: "Terima" }));
        const dialog = await screen.findByRole("dialog", { name: "Terima pesanan ini dan lanjutkan ke kasir?" });
        expect(within(dialog).getByText("Meja ini direservasi atas nama Budi pada 19:00. Pastikan meja kosong sebelum tamu reservasi datang.")).toBeInTheDocument();

        await userEvent.click(within(dialog).getByRole("button", { name: "Terima" }));
        expect(router.post).toHaveBeenLastCalledWith("/dine-orders.accept", {}, expect.any(Object));
    });
});

describe("dine orders queue, view-only user", () => {
    it("shows no Terima or Tolak button, and no tab name that contains them", () => {
        permissions = ["dine-orders-access"];
        render(<Index orders={orders} />);

        // Playwright matches button names as case-insensitive substrings, so mirror that here (a "Serah-terima" tab once matched "Terima").
        expect(screen.queryAllByRole("button", { name: /terima|tolak/i })).toHaveLength(0);
        expect(screen.queryAllByRole("button", { name: /mulai buat|siap|serahkan/i })).toHaveLength(0);
    });
});

describe("dine orders queue, pay later", () => {
    it("shows staff which payment option the guest chose", () => {
        render(<Index orders={[{ ...order(7, "Meja Nanti", "submitted", null), payment_option: "pay_later" }]} />);

        expect(screen.getByText("Bayar Belakangan")).toBeTruthy();
    });
});

describe("dine order card", () => {
    const at = (status, paymentStatus) => ({ ...order(9, "Meja 9", status, paymentStatus), table: { id: 9, name: "Meja 9" }, created_at: "2026-12-24T14:30:00" });

    it("reads the time as 24 Des 2026, 14.30", () => {
        render(<Index orders={[at("accepted", "unpaid")]} />);

        expect(screen.getByText("24 Des 2026, 14.30")).toBeInTheDocument();
    });

    it.each([
        ["paid", "Lihat Tagihan", "Bayar"],
        ["unpaid", "Bayar", "Lihat Tagihan"],
    ])("opens the table bill of a %s order with %s", async (paymentStatus, shownLabel, otherLabel) => {
        router.visit = vi.fn();
        render(<Index orders={[at("accepted", paymentStatus)]} />);

        expect(screen.queryByRole("button", { name: otherLabel })).toBeNull();
        await userEvent.click(screen.getByRole("button", { name: shownLabel }));
        expect(router.visit).toHaveBeenCalledWith("/dine.table-bill.show");
    });
});
