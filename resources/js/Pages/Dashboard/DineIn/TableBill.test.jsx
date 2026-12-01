import { beforeAll, beforeEach, describe, expect, it, vi } from "vitest";
import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { router } from "@inertiajs/react";
import axios from "axios";
import toast from "react-hot-toast";
import i18n from "@/i18n";
import TableBill from "./TableBill";

let roundingUnit = 0;
vi.mock("@inertiajs/react", () => ({
    usePage: () => ({ props: { activeCashierShift: { cash_rounding_unit: roundingUnit } } }),
    Head: () => null,
    Link: ({ children }) => <a>{children}</a>,
    router: { post: vi.fn(), delete: vi.fn(), get: vi.fn() },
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
