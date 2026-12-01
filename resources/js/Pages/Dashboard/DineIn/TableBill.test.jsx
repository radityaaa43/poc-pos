import { beforeAll, beforeEach, describe, expect, it, vi } from "vitest";
import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { router } from "@inertiajs/react";
import axios from "axios";
import toast from "react-hot-toast";
import i18n from "@/i18n";
import TableBill from "./TableBill";

let roundingUnit = 0;
let auth = {};
const poll = vi.hoisted(() => ({ start: vi.fn(), stop: vi.fn() }));
vi.mock("@inertiajs/react", () => ({
    usePage: () => ({ props: { auth, activeCashierShift: { cash_rounding_unit: roundingUnit } } }),
    Head: () => null,
    Link: ({ children }) => <a>{children}</a>,
    router: { post: vi.fn(), delete: vi.fn(), get: vi.fn() },
    usePoll: () => poll,
}));
vi.mock("@/Layouts/DashboardLayout", () => ({ default: ({ children }) => children }));
vi.mock("@/Components/POS/OpenBillPayModal", () => ({ default: () => null }));
vi.mock("axios", () => ({ default: { get: vi.fn() } }));
vi.mock("react-hot-toast", () => ({ default: { success: vi.fn(), error: vi.fn() } }));
const onlineState = vi.hoisted(() => ({ online: true }));
vi.mock("@/Context/OnlineStatusContext", () => ({ useOnlineStatus: () => onlineState.online }));

const table = { id: 7, name: "Meja 7" };

const splitWith = (parts) => ({ id: 5, parts_count: parts.length, parts });

beforeAll(() => i18n.changeLanguage("id"));
beforeEach(() => {
    vi.clearAllMocks();
    onlineState.online = true;
    roundingUnit = 0;
    auth = {};
    axios.get.mockResolvedValue({ data: { total: 100000, parts: [50000, 50000] } });
});

describe("TableBill split preview", () => {
    it("shows the server's parts and puts the remainder on the last one", async () => {
        axios.get.mockImplementation((url, config) =>
            Promise.resolve({
                data: config.params.parts === 3
                    ? { total: 100000, parts: [33333, 33333, 33334] }
                    : { total: 100000, parts: [50000, 50000] },
            }),
        );

        render(
            <TableBill
                table={table}
                bills={[{ id: 1, order_id: 9, invoice: "INV-1", source: "qr", owed: 100000 }]}
                total={100000}
            />,
        );

        // The preview is server math: the page asks for N and shows what comes back.
        await waitFor(() => expect(axios.get).toHaveBeenCalledWith("/dine.table-bill.preview", { params: { parts: 2 } }));

        fireEvent.change(screen.getByLabelText("Jumlah bagian"), { target: { value: "3" } });

        await waitFor(() => expect(screen.getByText(/33\.334/)).toBeInTheDocument());
        expect(axios.get).toHaveBeenLastCalledWith("/dine.table-bill.preview", { params: { parts: 3 } });
        expect(screen.getAllByText(/^Bagian \d$/)).toHaveLength(3);
    });
});

describe("TableBill part receipt", () => {
    it("shows the part receipt the redirect carried", () => {
        render(<TableBill table={table} total={0} flash={{ partReceipt: "Meja: Meja 7\nBagian 1 dari 2" }} />);

        expect(screen.getByTestId("part-receipt")).toHaveTextContent("Bagian 1 dari 2");
    });

    it("shows the receipt after paying several tables together", () => {
        render(<TableBill table={table} total={0} flash={{ togetherReceipt: "Bayar bersama\nMeja 7 · INV-1" }} />);

        expect(screen.getByTestId("part-receipt")).toHaveTextContent("Bayar bersama");
    });
});

describe("TableBill parts", () => {
    it("shows each part's state and only offers Bayar on an unpaid part", () => {
        render(
            <TableBill
                table={table}
                total={30000}
                split={splitWith([
                    { id: 11, position: 1, amount: 10000, status: "paid" },
                    { id: 12, position: 2, amount: 10000, status: "unpaid" },
                    { id: 13, position: 3, amount: 10000, status: "cancelled" },
                ])}
            />,
        );

        expect(screen.getByText("Lunas")).toBeInTheDocument();
        expect(screen.getByText("Belum lunas")).toBeInTheDocument();
        expect(screen.getByText("Dibatalkan")).toBeInTheDocument();
        expect(screen.getByTestId("pay-part-open-2")).toBeInTheDocument();
        expect(screen.queryByTestId("pay-part-open-1")).toBeNull();
        expect(screen.queryByTestId("pay-part-open-3")).toBeNull();
    });

    it("disables the part's Bayar while its request runs, so a double tap pays once", async () => {
        router.post.mockImplementation(() => {}); // in flight, never finishes

        render(
            <TableBill table={table} total={10000} split={splitWith([{ id: 12, position: 2, amount: 10000, status: "unpaid" }])} />,
        );

        const user = userEvent.setup();
        await user.click(screen.getByTestId("pay-part-open-2"));
        await user.click(screen.getByTestId("pay-part-submit-2"));

        expect(router.post).toHaveBeenCalledTimes(1);
        expect(screen.getByTestId("pay-part-submit-2")).toBeDisabled();
    });

    it("shows the server's refusal as a toast", async () => {
        router.post.mockImplementation((url, data, options) => {
            options.onError({ tenders: "Bagian ini sudah dibayar." });
            options.onFinish?.();
        });

        render(
            <TableBill table={table} total={10000} split={splitWith([{ id: 12, position: 2, amount: 10000, status: "unpaid" }])} />,
        );

        const user = userEvent.setup();
        await user.click(screen.getByTestId("pay-part-open-2"));
        await user.click(screen.getByTestId("pay-part-submit-2"));

        expect(toast.error).toHaveBeenCalledWith("Bagian ini sudah dibayar.");
    });
});

describe("TableBill part gateway and transfer", () => {
    it("shows a live charge's QR and hides Bayar while it waits", () => {
        render(
            <TableBill
                table={table}
                total={10000}
                split={splitWith([
                    { id: 12, position: 2, amount: 10000, status: "unpaid", charge: { state: "pending", method: "qris", qr: "data:image/svg+xml;base64,AAA", payment_url: null, transfer: false } },
                ])}
            />,
        );

        expect(screen.getByText(/Menunggu pembayaran/)).toBeInTheDocument();
        expect(screen.getByTestId("part-qr-2")).toBeInTheDocument();
        expect(screen.queryByTestId("pay-part-open-2")).toBeNull();
    });

    it("confirms a waiting transfer and shows its receipt", async () => {
        router.post.mockImplementation((url, data, options) => options.onSuccess({ props: { flash: { partReceipt: "Transfer Bank 10.000" } } }));
        render(
            <TableBill
                table={table}
                total={10000}
                split={splitWith([
                    { id: 12, position: 2, amount: 10000, status: "unpaid", charge: { state: "pending", method: "bank_transfer", transfer: true } },
                ])}
            />,
        );

        expect(screen.getByText(/^Konfirmasi hanya jika transfer masuk penuh \(Rp\s10\.000\)\./)).toBeInTheDocument();

        const user = userEvent.setup();
        await user.click(screen.getByTestId("confirm-transfer-2"));

        expect(router.post).toHaveBeenCalledTimes(1);
        expect(router.post.mock.calls[0][0]).toContain("confirm-transfer");
        expect(screen.getByTestId("part-receipt")).toHaveTextContent("Transfer Bank 10.000");
    });

    it("offers the gateway methods the outlet has ready", async () => {
        render(
            <TableBill
                table={table}
                total={10000}
                gateways={{ qris: true, midtrans: false, xendit: false }}
                bankAccounts={[{ id: 3, bank_name: "BCA", account_number: "123" }]}
                split={splitWith([{ id: 12, position: 2, amount: 10000, status: "unpaid" }])}
            />,
        );

        const user = userEvent.setup();
        await user.click(screen.getByTestId("pay-part-open-2"));

        expect(screen.getByRole("option", { name: "QRIS" })).toBeInTheDocument();
        expect(screen.getByRole("option", { name: "Transfer bank" })).toBeInTheDocument();
        expect(screen.queryByRole("option", { name: "Midtrans" })).toBeNull();
    });

    const pending = { id: 12, position: 2, amount: 10000, status: "unpaid", charge: { state: "pending", method: "qris", qr: null, payment_url: "https://pay.test/x", transfer: false, expires_at: new Date(Date.now() + 15 * 60000).toISOString() } };

    it("counts down a live charge, polls while it waits and says why the split cannot be cancelled", () => {
        const { rerender } = render(<TableBill table={table} total={10000} split={splitWith([pending])} />);

        expect(screen.getByText(/Kedaluwarsa dalam 1[45]:\d\d/)).toBeInTheDocument();
        expect(screen.getByRole("link", { name: "Buka halaman pembayaran" })).toHaveAttribute("href", "https://pay.test/x");
        expect(screen.getByTestId("cancel-split")).toBeDisabled();
        expect(screen.getByText(/Ada pembayaran yang menunggu/)).toBeInTheDocument();
        expect(poll.start).toHaveBeenCalled();

        // The webhook arrived: the poll brings the paid part, the page says so and stops polling.
        rerender(<TableBill table={table} total={0} split={splitWith([{ id: 12, position: 2, amount: 10000, status: "paid", charge: null, receipt: "Meja: Meja 7" }])} />);

        expect(toast.success).toHaveBeenCalledWith("Pembayaran bagian diterima");
        expect(poll.stop).toHaveBeenCalled();
        expect(screen.getByTestId("print-receipt-2")).toBeInTheDocument();
    });

    it.each([
        ["expired", "Kedaluwarsa"],
        ["failed", "Gagal"],
    ])("shows a %s charge and offers Bayar again", (state, label) => {
        render(<TableBill table={table} total={10000} split={splitWith([{ id: 12, position: 2, amount: 10000, status: "unpaid", charge: { state } }])} />);

        expect(screen.getByText(label)).toBeInTheDocument();
        expect(screen.getByTestId("pay-part-open-2")).toBeEnabled();
    });

    it("marks a part with a payment to refund", () => {
        render(<TableBill table={table} total={0} split={splitWith([{ id: 12, position: 2, amount: 10000, status: "paid", refund_flagged_at: "2026-12-01T10:00:00+07:00" }])} />);

        expect(screen.getByText("Bayar ganda — refund manual")).toBeInTheDocument();
    });

    it("offers no cancel on a completed split but keeps its receipts", async () => {
        render(<TableBill table={table} total={0} split={{ ...splitWith([{ id: 12, position: 2, amount: 10000, status: "paid", receipt: "Bagian 2 dari 2" }]), status: "completed" }} />);

        expect(screen.queryByTestId("cancel-split")).toBeNull();
        await userEvent.click(screen.getByTestId("print-receipt-2"));
        expect(screen.getByTestId("part-receipt")).toHaveTextContent("Bagian 2 dari 2");
    });

    it("asks for the destination account before a transfer", async () => {
        render(<TableBill table={table} total={10000} bankAccounts={[{ id: 3, bank_name: "BCA", account_number: "123" }]} split={splitWith([{ id: 12, position: 2, amount: 10000, status: "unpaid" }])} />);

        const user = userEvent.setup();
        await user.click(screen.getByTestId("pay-part-open-2"));
        await user.selectOptions(screen.getByLabelText("Metode pembayaran"), "bank_transfer");
        await user.click(screen.getByTestId("pay-part-submit-2"));

        expect(toast.error).toHaveBeenCalledWith("Pilih rekening tujuan dulu.");
        expect(router.post).not.toHaveBeenCalled();
    });
});

// REQ-010: a part paid in cash shows the rounded due and the change from it.
describe("TableBill part rounding", () => {
    it("shows Pembulatan and Total tunai for a part at a rounding outlet", async () => {
        roundingUnit = 100;
        render(<TableBill table={table} bills={[]} split={splitWith([{ id: 11, position: 1, amount: 12565, status: "unpaid" }])} />);

        await userEvent.click(screen.getByTestId("pay-part-open-1"));

        expect(screen.getByRole("status")).toHaveTextContent(/Pembulatan/);
        expect(screen.getByRole("status")).toHaveTextContent(/Rp\s*12\.600/);
    });
});

describe("TableBill pay together", () => {
    const togetherTables = [
        { id: 7, name: "Meja 7", subtotal: 25000 },
        { id: 8, name: "Meja 8", subtotal: 10000 },
    ];
    const togetherBills = [
        { id: 1, order_id: 9, invoice: "INV-1", source: "qr", table_id: 7, owed: 25000 },
        { id: 2, order_id: 10, invoice: "INV-2", source: "qr", table_id: 8, owed: 10000 },
    ];

    const renderTogether = (total = 35000) =>
        render(
            <TableBill
                table={table}
                tables={togetherTables}
                selected={[8]}
                otherTables={[{ id: 8, name: "Meja 8", area_name: "Teras", open_bills: 1 }]}
                bills={togetherBills}
                total={total}
            />,
        );

    it("shows the subtotal per table and the together form", () => {
        renderTogether();

        expect(screen.getByText("Per meja")).toBeInTheDocument();
        expect(screen.getAllByText("Bayar bersama").length).toBeGreaterThan(0);
        expect(screen.getByTestId("pay-together")).toBeInTheDocument();
        expect(screen.getAllByText("Meja 8").length).toBeGreaterThan(0);
    });

    it("sends expected_total and with when paying together", () => {
        router.post.mockImplementation(() => {});
        renderTogether();

        fireEvent.change(screen.getByLabelText("Uang diterima"), { target: { value: "35000" } });
        fireEvent.click(screen.getByTestId("pay-together"));

        expect(router.post).toHaveBeenCalledWith(
            "/dine.table-bill.pay-together",
            {
                with: [8],
                expected_total: 35000,
                tenders: [{ method: "cash", amount: 35000, cash_received: 35000 }],
            },
            expect.any(Object),
        );
    });

    it("refuses offline and pays nothing", () => {
        onlineState.online = false;
        renderTogether();

        fireEvent.click(screen.getByTestId("pay-together"));

        expect(toast.error).toHaveBeenCalledWith("Tidak ada koneksi. Tidak ada yang dibayar.");
        expect(router.post).not.toHaveBeenCalled();
    });

    // #663: a bank transfer names the destination account and sends no cash.
    it("pays together by bank transfer to the chosen account", async () => {
        router.post.mockImplementation(() => {});
        render(
            <TableBill
                table={table}
                tables={togetherTables}
                selected={[8]}
                bills={togetherBills}
                total={35000}
                bankAccounts={[{ id: 3, bank_name: "BCA", account_number: "123" }]}
            />,
        );
        const user = userEvent.setup();

        await user.selectOptions(screen.getByLabelText("Metode pembayaran"), "bank_transfer");
        expect(screen.queryByLabelText("Uang diterima")).not.toBeInTheDocument();
        await user.selectOptions(screen.getByLabelText("Rekening tujuan"), "3");
        await user.click(screen.getByTestId("pay-together"));

        expect(router.post.mock.calls[0][1].tenders).toEqual([{ method: "bank_transfer", amount: 35000, bank_account_id: "3" }]);
    });

    const waiting = { id: 21, amount: 35000, bill_ids: [1, 2], tables: ["Meja 7", "Meja 8"] };
    const renderWaiting = () =>
        render(<TableBill table={table} tables={togetherTables} selected={[8]} bills={togetherBills} total={35000} togetherTransfers={[waiting]} />);

    it("shows a waiting together transfer and offers no other way to pay its bills", () => {
        auth = { permissions: { "transactions-confirm-payment": true } };
        renderWaiting();

        expect(screen.getByTestId("together-transfer")).toHaveTextContent(/Meja 7, Meja 8 · Rp\s35\.000/);
        expect(screen.getByText("Menunggu transfer, lalu konfirmasi")).toBeInTheDocument();
        expect(screen.getByText(/^Konfirmasi hanya jika transfer masuk penuh \(Rp\s35\.000\)\./)).toBeInTheDocument();
        expect(screen.queryByTestId("pay-together")).not.toBeInTheDocument();
        expect(screen.queryByTestId("pay-full-1")).not.toBeInTheDocument();
        expect(screen.queryByTestId("create-split")).not.toBeInTheDocument();
    });

    it.each([
        ["confirm-together", "dine.table-bill.confirm-together"],
        ["cancel-together", "dine.table-bill.cancel-together"],
    ])("posts %s for the waiting transfer and shows the receipt it returns", async (testId, name) => {
        auth = { permissions: { "transactions-confirm-payment": true } };
        router.post.mockImplementation((url, data, options) => options.onSuccess({ props: { flash: { togetherReceipt: "Transfer Bank 35.000" } } }));
        renderWaiting();

        await userEvent.click(screen.getByTestId(testId));

        expect(router.post.mock.calls[0][0]).toContain(name);
        expect(screen.getByTestId("part-receipt")).toHaveTextContent("Transfer Bank 35.000");
    });

    it("shows the waiting transfer without its buttons to a user who cannot confirm", () => {
        renderWaiting();

        expect(screen.getByTestId("together-transfer")).toBeInTheDocument();
        expect(screen.queryByTestId("confirm-together")).not.toBeInTheDocument();
        expect(screen.queryByTestId("cancel-together")).not.toBeInTheDocument();
    });

    // REQ-010: 35.065 is 35.100 in cash, so 40.000 gives 4.900 change.
    it("shows the rounded cash due and the change from it at a rounding outlet", () => {
        roundingUnit = 100;
        renderTogether(35065);

        fireEvent.change(screen.getByLabelText("Uang diterima"), { target: { value: "40000" } });

        expect(screen.getByRole("status")).toHaveTextContent(/Pembulatan.*Total tunai Rp\s*35\.100/);
        expect(screen.getByText(/Rp\s*4\.900/)).toBeInTheDocument();
    });
});

// REQ-010: a part paid in cash shows the rounded due and the change from it.
describe("TableBill part rounding", () => {
    it("shows Pembulatan and Total tunai for a part at a rounding outlet", async () => {
        roundingUnit = 100;
        render(<TableBill table={table} bills={[]} split={splitWith([{ id: 11, position: 1, amount: 12565, status: "unpaid" }])} />);

        await userEvent.click(screen.getByTestId("pay-part-open-1"));

        expect(screen.getByRole("status")).toHaveTextContent(/Pembulatan/);
        expect(screen.getByRole("status")).toHaveTextContent(/Rp\s*12\.600/);
    });
});
