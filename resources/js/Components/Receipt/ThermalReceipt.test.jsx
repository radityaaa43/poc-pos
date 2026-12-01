import { describe, it, expect } from "vitest";
import { render, screen } from "@testing-library/react";
import ThermalReceipt, { ThermalReceipt58mm } from "./ThermalReceipt";

// #482: a split-tender sale lists each tender by its payment label on both paper widths.
const sale = {
    invoice: "INV-1",
    created_at: "2026-11-28T10:00:00Z",
    payment_method: "split",
    payment_status: "paid",
    grand_total: 30000,
    details: [],
    tenders: [
        { id: 1, method: "cash", amount: 10000 },
        { id: 2, method: "bank_transfer", amount: 20000 },
    ],
};

describe("thermal receipts of a split-tender sale", () => {
    it.each([
        { paper: "58mm", receipt: (transaction) => <ThermalReceipt58mm transaction={transaction} /> },
        { paper: "80mm", receipt: (transaction) => <ThermalReceipt transaction={transaction} /> },
    ])("renders a split-tender sale at $paper", ({ receipt }) => {
        render(receipt(sale));

        expect(screen.getByText("TUNAI").nextElementSibling).toHaveTextContent(/10\.000/);
        expect(screen.getByText("TRANSFER BANK").nextElementSibling).toHaveTextContent(/20\.000/);
    });
});

// #497: the cash part of a split sale shows what was received and the change, as a cash sale does.
describe("thermal receipts of a split sale paid partly in cash", () => {
    it.each([
        { paper: "58mm", receipt: (transaction) => <ThermalReceipt58mm transaction={transaction} /> },
        { paper: "80mm", receipt: (transaction) => <ThermalReceipt transaction={transaction} /> },
    ])("prints cash received and change at $paper", ({ receipt }) => {
        const [cash, transfer] = sale.tenders;
        render(receipt({ ...sale, tenders: [{ ...cash, cash_received: 15000, change: 5000 }, transfer] }));

        expect(screen.getByText("Diterima").nextElementSibling).toHaveTextContent(/15\.000/);
        expect(screen.getByText("Kembali").nextElementSibling).toHaveTextContent(/5\.000/);
    });
});

// REQ-010: the till's rounding and the cash due print on both widths; a split's due is its cash tenders, not the sale.
describe("thermal receipts of a rounded cash sale", () => {
    it.each([
        { paper: "58mm", receipt: (transaction) => <ThermalReceipt58mm transaction={transaction} /> },
        { paper: "80mm", receipt: (transaction) => <ThermalReceipt transaction={transaction} /> },
    ])("prints Pembulatan +250 and Total tunai 47.500 at $paper", ({ receipt }) => {
        render(receipt({ ...sale, payment_method: "cash", grand_total: 47250, cash_rounding: 250, tenders: [] }));

        expect(screen.getByText("Pembulatan").nextElementSibling).toHaveTextContent(/\+Rp\s*250/);
        expect(screen.getByText("Total tunai").nextElementSibling).toHaveTextContent(/47\.500/);
    });

    it("uses the cash tenders plus their rounding as the due on a split", () => {
        render(<ThermalReceipt transaction={{ ...sale, cash_rounding: -30, tenders: [{ id: 1, method: "cash", amount: 25130, rounding: -30 }, { id: 2, method: "bank_transfer", amount: 22120, rounding: 0 }] }} />);

        expect(screen.getByText("Pembulatan").nextElementSibling).toHaveTextContent(/-Rp\s*30/);
        expect(screen.getByText("Total tunai").nextElementSibling).toHaveTextContent(/25\.100/);
    });
});

// REQ-012 AC-04: a numbered sale prints its queue number large on both widths.
describe("thermal receipts of a numbered sale", () => {
    it.each([
        { paper: "58mm", receipt: (transaction) => <ThermalReceipt58mm transaction={transaction} /> },
        { paper: "80mm", receipt: (transaction) => <ThermalReceipt transaction={transaction} /> },
    ])("prints the number at $paper, and nothing without one", ({ receipt }) => {
        const { unmount } = render(receipt({ ...sale, queue_number: "A012" }));

        expect(screen.getByText("A012")).toHaveClass("text-4xl");
        expect(screen.getByText(/Nomor antrean|Queue number/)).toBeInTheDocument();
        unmount();

        render(receipt({ ...sale, queue_number: null }));
        expect(screen.getAllByText(/INV-1/).length).toBeGreaterThan(0);
        expect(screen.queryByText(/Nomor antrean|Queue number/)).not.toBeInTheDocument();
    });
});
