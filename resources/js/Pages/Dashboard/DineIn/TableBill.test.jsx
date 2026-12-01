import { beforeAll, beforeEach, describe, expect, it, vi } from "vitest";
import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { router } from "@inertiajs/react";
import axios from "axios";
import toast from "react-hot-toast";
import i18n from "@/i18n";
import TableBill from "./TableBill";

vi.mock("@inertiajs/react", () => ({
    Head: () => null,
    Link: ({ children }) => <a>{children}</a>,
    router: { post: vi.fn(), delete: vi.fn() },
    usePoll: vi.fn(),
}));
vi.mock("@/Layouts/DashboardLayout", () => ({ default: ({ children }) => children }));
vi.mock("@/Components/POS/OpenBillPayModal", () => ({ default: () => null }));
vi.mock("axios", () => ({ default: { get: vi.fn() } }));
vi.mock("react-hot-toast", () => ({ default: { success: vi.fn(), error: vi.fn() } }));

const table = { id: 7, name: "Meja 7" };

const splitWith = (parts) => ({ id: 5, parts_count: parts.length, parts });

beforeAll(() => i18n.changeLanguage("id"));
beforeEach(() => {
    vi.clearAllMocks();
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

    it("confirms a waiting transfer", async () => {
        render(
            <TableBill
                table={table}
                total={10000}
                split={splitWith([
                    { id: 12, position: 2, amount: 10000, status: "unpaid", charge: { state: "pending", method: "bank_transfer", transfer: true } },
                ])}
            />,
        );

        const user = userEvent.setup();
        await user.click(screen.getByTestId("confirm-transfer-2"));

        expect(router.post).toHaveBeenCalledTimes(1);
        expect(router.post.mock.calls[0][0]).toContain("confirm-transfer");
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
});
