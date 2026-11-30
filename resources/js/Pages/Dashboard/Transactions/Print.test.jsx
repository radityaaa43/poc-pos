import { describe, it, expect, vi, afterEach, beforeAll } from "vitest";
import { render, screen } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import i18n from "@/i18n";
import Print from "./Print";
import { printReceipt } from "@/Utils/escpos";

vi.mock("@inertiajs/react", () => ({
    Head: () => null,
    Link: ({ children, ...props }) => <a {...props}>{children}</a>,
    router: { reload: vi.fn() },
    usePage: () => ({ props: { storeProfile: {}, printerSettings: {}, auth: { super: true } } }),
}));
vi.mock("@/Utils/escpos", () => ({
    hasCachedPrinter: () => false,
    kickDrawer: vi.fn(),
    printReceipt: vi.fn(),
}));

const transaction = {
    id: 1,
    invoice: "INV-1",
    payment_method: "cash",
    payment_status: "paid",
    grand_total: 10000,
    created_at: "2026-11-25T10:00:00Z",
    details: [{ id: 1, qty: 1, price: 10000, product: { title: "Kopi" } }],
};

beforeAll(() => i18n.changeLanguage("id"));
afterEach(() => vi.restoreAllMocks());

describe("Print page", () => {
    it("asks what a pending returned transfer still owes, on the invoice and in the confirm dialog", async () => {
        const pending = { ...transaction, payment_method: "bank_transfer", payment_status: "pending", grand_total: 25000, amount_due: 20000 };
        render(<Print transaction={pending} />);

        expect(screen.getByText("Sisa tagihan").nextElementSibling).toHaveTextContent(/Rp\s*20\.000/);

        await userEvent.click(screen.getByRole("button", { name: "Konfirmasi Bayar" }));

        const asked = screen.getAllByText("Sisa tagihan");
        expect(asked).toHaveLength(2);
        asked.forEach((label) => expect(label.nextElementSibling).toHaveTextContent(/Rp\s*20\.000/));
    });

    // #507 review: the server's can_confirm_transfer decides; an unpaid transfer it says no to hides the confirm.
    it("offers no confirm for an unpaid transfer the server says cannot be confirmed", () => {
        const sale = { ...transaction, payment_method: "bank_transfer", payment_status: "unpaid", can_confirm_transfer: false };
        render(<Print transaction={sale} />);

        expect(screen.queryByRole("button", { name: "Konfirmasi Bayar" })).not.toBeInTheDocument();
    });

    it("offers the confirm for a denied single-method transfer the server says can be confirmed", () => {
        const sale = { ...transaction, payment_method: "bank_transfer", payment_status: "unpaid", can_confirm_transfer: true, transfer_due: 25000 };
        render(<Print transaction={sale} />);

        expect(screen.getByRole("button", { name: "Konfirmasi Bayar" })).toBeInTheDocument();
    });

    // #441 BR-1: the server sends the due date as an ISO timestamp.
    it("shows a credit sale's due date as dd/mm/yyyy, never the raw ISO value", () => {
        const credit = (due_date) => ({ ...transaction, payment_method: "pay_later", payment_status: "unpaid", receivable: { id: 1, due_date } });
        const { rerender } = render(<Print transaction={credit("2026-12-05T00:00:00.000000Z")} />);

        expect(screen.getByText(/Jatuh tempo:/)).toHaveTextContent(/^Jatuh tempo: 05\/12\/2026$/);

        rerender(<Print transaction={credit(null)} />);
        expect(screen.getByText(/Jatuh tempo:/)).toHaveTextContent(/^Jatuh tempo: -$/);
    });

    // REQ-009 AC-20 (#445): the invoice view, both thermal previews and the printer bytes.
    it("shows the order name on every receipt, and no line without one", async () => {
        printReceipt.mockResolvedValue();
        vi.spyOn(window, "open").mockReturnValue(null);
        window.matchMedia = () => ({ matches: false });
        const { unmount } = render(<Print transaction={{ ...transaction, order_name: "Budi 7" }} />);

        expect(screen.getByText("Nama pesanan: Budi 7")).toBeInTheDocument();
        await userEvent.click(screen.getByRole("button", { name: "Struk 80mm" }));
        expect(screen.getByText("Nama pesanan: Budi 7")).toBeInTheDocument();
        await userEvent.click(screen.getByRole("button", { name: "Struk 58mm" }));
        expect(screen.getByText("Nama pesanan: Budi 7")).toBeInTheDocument();
        await userEvent.click(screen.getByRole("button", { name: "Thermal" }));
        expect(printReceipt.mock.calls.at(-1)[0].order_name_line).toBe("Nama pesanan: Budi 7");

        unmount();
        render(<Print transaction={transaction} />);
        expect(screen.queryByText(/Nama pesanan/)).not.toBeInTheDocument();
    });

    // REQ-010: the rounding line in both languages, with the cash due.
    it("shows the rounding line and the cash due on a rounded cash receipt, in both languages", async () => {
        const rounded = { ...transaction, grand_total: 47250, cash: 47500, change: 250, cash_rounding: 250 };
        const { unmount } = render(<Print transaction={rounded} />);

        expect(screen.getByText("Pembulatan").nextElementSibling).toHaveTextContent(/\+Rp\s*250/);
        expect(screen.getByText("Total tunai").nextElementSibling).toHaveTextContent(/47\.500/);
        unmount();

        await i18n.changeLanguage("en");
        try {
            render(<Print transaction={rounded} />);
            expect(screen.getByText("Rounding").nextElementSibling).toHaveTextContent(/\+Rp\s*250/);
            expect(screen.getByText("Cash total").nextElementSibling).toHaveTextContent(/47\.500/);
        } finally {
            await i18n.changeLanguage("id");
        }
    });

    // REQ-010 AC-09: each split tender on its own row, a cash tender with its own rounding.
    it("shows each split tender, with a cash tender's rounding", () => {
        const split = {
            ...transaction,
            payment_method: "split",
            grand_total: 47250,
            cash: 0,
            change: 0,
            cash_rounding: -30,
            tenders: [
                { id: 1, method: "cash", amount: 25130, rounding: -30 },
                { id: 2, method: "bank_transfer", amount: 22120, rounding: 0 },
            ],
        };
        render(<Print transaction={split} />);

        expect(screen.getByText("Tunai").nextElementSibling).toHaveTextContent(/25\.130/);
        expect(screen.getByText("Tunai").nextElementSibling).toHaveTextContent(/-Rp\s*30/);
        expect(screen.getByText("Transfer Bank").nextElementSibling).toHaveTextContent(/22\.120/);
    });

    // #130: the page has no layout, so it has to render its own Toaster.
    it("shows the toast when thermal printing fails", async () => {
        printReceipt.mockRejectedValue(new Error("Printer belum terhubung."));
        vi.spyOn(window, "open").mockReturnValue(null);
        // jsdom has no matchMedia, which the Toaster reads.
        window.matchMedia = () => ({ matches: false });

        render(<Print transaction={transaction} />);
        await userEvent.click(screen.getByRole("button", { name: /Thermal/ }));

        expect(await screen.findByText(/Printer belum terhubung\./)).toBeInTheDocument();
    });
});
