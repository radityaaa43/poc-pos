import { describe, it, expect, vi, beforeAll, beforeEach } from "vitest";
import { render, screen } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import toast from "react-hot-toast";
import { router } from "@inertiajs/react";
import i18n from "@/i18n";
import OpenBillPayModal from "./OpenBillPayModal";

let online = true;
vi.mock("@/Context/OnlineStatusContext", () => ({ useOnlineStatus: () => online }));
vi.mock("@inertiajs/react", () => ({ router: { post: vi.fn() } }));
vi.mock("react-hot-toast", () => ({ default: { success: vi.fn(), error: vi.fn() } }));
vi.mock("@/Components/Dashboard/Modal", () => ({
    default: ({ children, title }) => (
        <div>
            <h2>{title}</h2>
            {children}
        </div>
    ),
}));

const dineBill = { id: 1, order_id: 7, invoice: "TRX-ABC", label: "Meja 3", grand_total: 20000, amount: 20000 };
const posBill = { id: 9, order_id: null, invoice: "TRX-POS", label: "Budi", grand_total: 50000, amount: 30000 };

const payCash = async (user, cash) => {
    await user.type(screen.getByLabelText("Uang diterima"), String(cash));
    await user.click(screen.getByRole("button", { name: "Bayar" }));
};

beforeAll(() => i18n.changeLanguage("id"));
beforeEach(() => {
    vi.clearAllMocks();
    online = true;
    globalThis.route = (name, id) => `/${name}/${id}`;
});

describe("OpenBillPayModal", () => {
    it("settles a POS bill through transactions.settle for the remaining amount", async () => {
        const user = userEvent.setup();
        render(<OpenBillPayModal bill={posBill} onClose={() => {}} />);

        expect(screen.getByText("Bayar Budi · TRX-POS")).toBeInTheDocument();
        expect(screen.getByText(/30\.000/)).toBeInTheDocument();
        await payCash(user, 30000);

        expect(router.post).toHaveBeenCalledWith(
            "/transactions.settle/9",
            { tenders: [{ method: "cash", amount: 30000, cash_received: 30000, bank_account_id: null }] },
            expect.any(Object)
        );
    });

    it("pays a dine-in bill through dine-orders.pay", async () => {
        const user = userEvent.setup();
        render(<OpenBillPayModal bill={dineBill} onClose={() => {}} />);

        await payCash(user, 20000);

        expect(router.post).toHaveBeenCalledWith("/dine-orders.pay/7", expect.any(Object), expect.any(Object));
    });

    it("shows the server message keyed bill", async () => {
        const user = userEvent.setup();
        render(<OpenBillPayModal bill={posBill} onClose={() => {}} />);

        await payCash(user, 30000);
        router.post.mock.calls[0][2].onError({ tenders: "Jumlah salah.", bill: "Tagihan ini sudah dilunasi." });

        expect(toast.error).toHaveBeenCalledWith("Tagihan ini sudah dilunasi.");
    });

    it("disables Bayar offline and never posts", async () => {
        online = false;
        render(<OpenBillPayModal bill={posBill} onClose={() => {}} />);

        expect(screen.getByRole("button", { name: "Bayar" })).toBeDisabled();
    });

    // REQ-010: the open bill collects the rounded cash due; the tender amount stays the bill total.
    it("asks the rounded cash due and keeps the bill total as the tender amount", async () => {
        const user = userEvent.setup();
        render(<OpenBillPayModal bill={{ ...posBill, amount: 47250, grand_total: 47250 }} cashRoundingUnit={500} onClose={() => {}} />);

        expect(screen.getByText("Total tagihan").nextElementSibling).toHaveTextContent(/47\.500/);
        await payCash(user, 47500);

        expect(router.post).toHaveBeenCalledWith(
            "/transactions.settle/9",
            { tenders: [{ method: "cash", amount: 47250, cash_received: 47500, bank_account_id: null }] },
            expect.any(Object)
        );
    });

    it("refuses cash below the rounded due", async () => {
        const user = userEvent.setup();
        render(<OpenBillPayModal bill={{ ...posBill, amount: 47250, grand_total: 47250 }} cashRoundingUnit={500} onClose={() => {}} />);

        await payCash(user, 47250);

        expect(toast.error).toHaveBeenCalledWith("Uang tunai kurang dari total tagihan");
        expect(router.post).not.toHaveBeenCalled();
    });

    // REQ-010 AC-05/AC-06/AC-07: the cashier sees what the bill total already includes.
    it("names the service charge and PPN the total already includes", () => {
        render(<OpenBillPayModal bill={{ ...dineBill, service_charge: 1000, tax_kind: "ppn", tax_total: 2310, amount: 23310 }} onClose={() => {}} />);

        expect(screen.getByText(/Sudah termasuk Service charge Rp\s*1\.000 · PPN Rp\s*2\.310/)).toBeInTheDocument();
    });

    it("names PB1 and drops the service charge when it is zero", () => {
        render(<OpenBillPayModal bill={{ ...dineBill, service_charge: 0, tax_kind: "pb1", tax_total: 2000, amount: 22000 }} onClose={() => {}} />);

        expect(screen.getByText(/Sudah termasuk PB1 Rp\s*2\.000$/)).toBeInTheDocument();
    });

    it("shows no included line when the bill has neither", () => {
        render(<OpenBillPayModal bill={posBill} onClose={() => {}} />);

        expect(screen.queryByText(/Sudah termasuk/)).toBeNull();
    });

    // BR-3 / TC-11 (#576): a tax-inclusive bill reports the PPN inside the price and adds nothing.
    it("reports the PPN inside a tax-inclusive bill instead of adding it", () => {
        render(<OpenBillPayModal bill={{ ...dineBill, service_charge: 0, tax_kind: "ppn", tax_total: 11000, tax_included: 11000, tax_included_rate: 11, amount: 111000 }} onClose={() => {}} />);

        expect(screen.getByText(/Termasuk PPN 11%:\s*Rp\s*11\.000/)).toBeInTheDocument();
        expect(screen.queryByText(/Sudah termasuk/)).toBeNull();
    });
});
