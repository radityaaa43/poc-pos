import { afterEach, beforeAll, describe, expect, it, vi } from "vitest";
import { render, screen } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import i18n from "@/i18n";
import ConfirmPaymentModal from "./ConfirmPaymentModal";

const { pageProps } = vi.hoisted(() => ({ pageProps: { errors: {} } }));
vi.mock("@inertiajs/react", () => ({ router: { patch: vi.fn() }, usePage: () => ({ props: pageProps }) }));
vi.mock("react-hot-toast", () => ({ default: { success: vi.fn(), error: vi.fn() } }));
import { router } from "@inertiajs/react";
import toast from "react-hot-toast";

const originalRoute = globalThis.route;
const transaction = { id: 2, invoice: "TRX-TF", customer: null, grand_total: 25000, amount_due: 20000 };

beforeAll(async () => {
    await i18n.changeLanguage("id");
    globalThis.route = (name, params) => `/route/${name}/${params}`;
});

afterEach(async () => {
    globalThis.route = originalRoute;
    vi.clearAllMocks();
    await i18n.changeLanguage("id");
});

describe("ConfirmPaymentModal (#507)", () => {
    it("asks for the amount received, prefilled with what the sale still owes", () => {
        render(<ConfirmPaymentModal transaction={transaction} onClose={vi.fn()} />);

        expect(screen.getByLabelText("Jumlah diterima")).toHaveValue(20000);
    });

    it("reads the field in English too", async () => {
        await i18n.changeLanguage("en");
        render(<ConfirmPaymentModal transaction={transaction} onClose={vi.fn()} />);

        expect(screen.getByLabelText("Amount received")).toHaveValue(20000);
    });

    it("confirms with the amount the cashier typed", async () => {
        const user = userEvent.setup();
        render(<ConfirmPaymentModal transaction={transaction} onClose={vi.fn()} />);

        await user.clear(screen.getByLabelText("Jumlah diterima"));
        await user.type(screen.getByLabelText("Jumlah diterima"), "18000");
        await user.click(screen.getByRole("button", { name: /Konfirmasi Lunas/ }));

        expect(router.patch).toHaveBeenCalledWith(
            expect.stringContaining("transactions.confirm-payment"),
            { received_amount: 18000 },
            expect.any(Object)
        );
    });

    it("prefills the transfer's ask, not the sale total", () => {
        render(<ConfirmPaymentModal transaction={{ ...transaction, transfer_due: 10000 }} onClose={vi.fn()} />);

        expect(screen.getByLabelText("Jumlah diterima")).toHaveValue(10000);
    });

    it("shows the server's BR-6 wording under the field when it refuses the amount", () => {
        const message = "Jumlah diterima kurang dari tagihan transfer (Rp 10.000). Biarkan menunggu sampai kekurangannya masuk, atau tolak transfernya dan terima pembayaran dengan metode lain.";
        pageProps.errors = { received_amount: [message] };
        try {
            render(<ConfirmPaymentModal transaction={{ ...transaction, transfer_due: 10000 }} onClose={vi.fn()} />);

            const alert = screen.getByRole("alert");
            expect(alert).toHaveTextContent(message);
            expect(screen.getByLabelText("Jumlah diterima")).toHaveAttribute("aria-invalid", "true");
        } finally {
            pageProps.errors = {};
        }
    });
})

describe("ConfirmPaymentModal: a short receipt (#646)", () => {
    const single = { ...transaction, amount_due: null, grand_total: 10000, transfer_due: 10000, payment_method: "bank_transfer", payment_status: "pending" };
    const type = async (user, amount) => {
        await user.clear(screen.getByLabelText("Jumlah diterima"));
        await user.type(screen.getByLabelText("Jumlah diterima"), amount);
    };

    it("says how much is short and where the rest is collected", async () => {
        const user = userEvent.setup();
        render(<ConfirmPaymentModal transaction={single} onClose={vi.fn()} />);
        expect(screen.queryByRole("status")).not.toBeInTheDocument();

        await type(user, "6000");

        expect(screen.getByRole("status")).toHaveTextContent("Jumlah diterima kurang Rp 4.000. Sisanya ditagih lewat Bayar selisih.");
        expect(screen.getByLabelText("Jumlah diterima")).toHaveAccessibleDescription(/kurang Rp 4\.000/);
    });

    it("says it in English too", async () => {
        await i18n.changeLanguage("en");
        const user = userEvent.setup();
        render(<ConfirmPaymentModal transaction={single} onClose={vi.fn()} />);

        await user.clear(screen.getByLabelText("Amount received"));
        await user.type(screen.getByLabelText("Amount received"), "6000");

        expect(screen.getByRole("status")).toHaveTextContent("The amount received is Rp 4.000 short. The rest is collected with Pay the difference.");
    });

    it.each([
        ["zero", single, "0"],
        ["the full amount", single, "10000"],
        ["a pay-later bill", { ...single, is_pay_later: true }, "6000"],
        ["a dine-in bill", { ...single, dine_order: { id: 1 } }, "6000"],
        ["a returned sale that receives what it still owes", { ...single, transfer_short_below: 8000 }, "9000"],
        ["a split whose return the receipt covers", { ...single, payment_method: "split", transfer_due: 15000, transfer_short_below: 9000 }, "10000"],
        ["a sale awaiting approval", { ...single, payment_status: "pending_approval" }, "6000"],
    ])("promises nothing for %s", async (_name, sale, amount) => {
        const user = userEvent.setup();
        render(<ConfirmPaymentModal transaction={sale} onClose={vi.fn()} />);

        await type(user, amount);

        expect(screen.queryByRole("status")).not.toBeInTheDocument();
    });

    // #647: a split's transfer part, and a sale that already has a return.
    it.each([
        ["a split sale's transfer part", { ...single, payment_method: "split", grand_total: 20000, transfer_due: 15000 }, "10000", "5.000"],
        ["a returned sale", { ...single, transfer_short_below: 7000 }, "5000", "2.000"],
    ])("says how much is short on %s", async (_name, sale, amount, short) => {
        const user = userEvent.setup();
        render(<ConfirmPaymentModal transaction={sale} onClose={vi.fn()} />);

        await type(user, amount);

        expect(screen.getByRole("status")).toHaveTextContent(`Jumlah diterima kurang Rp ${short}.`);
    });

    it("announces a part payment with the server's message", async () => {
        const user = userEvent.setup();
        router.patch.mockImplementationOnce((url, data, options) => options.onSuccess({ props: { flash: { success: "Sebagian." } } }));
        render(<ConfirmPaymentModal transaction={single} onClose={vi.fn()} />);

        await type(user, "6000");
        await user.click(screen.getByRole("button", { name: /Konfirmasi Lunas/ }));

        expect(toast.success).toHaveBeenCalledWith("Sebagian.", expect.any(Object));
    });

    it("announces nothing for a full receipt", async () => {
        const user = userEvent.setup();
        router.patch.mockImplementationOnce((url, data, options) => options.onSuccess({ props: { flash: { success: "Lunas." } } }));
        render(<ConfirmPaymentModal transaction={single} onClose={vi.fn()} />);

        await user.click(screen.getByRole("button", { name: /Konfirmasi Lunas/ }));

        expect(toast.success).not.toHaveBeenCalled();
    });
});

describe("ConfirmPaymentModal: reject a transfer (#599)", () => {
    const open = async (user) => user.click(screen.getByRole("button", { name: "Tolak transfer" }));

    it("asks for a reason only after Tolak transfer, with the field focused", async () => {
        const user = userEvent.setup();
        render(<ConfirmPaymentModal transaction={transaction} onClose={vi.fn()} />);
        expect(screen.queryByLabelText("Alasan penolakan")).not.toBeInTheDocument();

        await open(user);

        expect(screen.getByLabelText("Alasan penolakan")).toHaveFocus();
        expect(screen.getByRole("button", { name: "Tolak transfer" })).toHaveAttribute("aria-expanded", "true");
    });

    it("sends the reason, then shows the server's message and closes", async () => {
        const user = userEvent.setup();
        const onClose = vi.fn();
        router.patch.mockImplementationOnce((url, data, options) => options.onSuccess({ props: { flash: { success: "Ditolak." } } }));
        render(<ConfirmPaymentModal transaction={transaction} onClose={onClose} />);

        await open(user);
        await user.type(screen.getByLabelText("Alasan penolakan"), "Pelanggan batal transfer");
        await user.click(screen.getByRole("button", { name: "Konfirmasi Tolak" }));

        expect(router.patch).toHaveBeenCalledWith(
            expect.stringContaining("transactions.reject-transfer"),
            { reason: "Pelanggan batal transfer" },
            expect.any(Object)
        );
        expect(toast.success).toHaveBeenCalledWith("Ditolak.", expect.any(Object));
        expect(onClose).toHaveBeenCalled();
    });

    it("claims no success when the answer carries none (a password step-up)", async () => {
        const user = userEvent.setup();
        router.patch.mockImplementationOnce((url, data, options) => options.onSuccess({ props: { flash: {} } }));
        render(<ConfirmPaymentModal transaction={transaction} onClose={vi.fn()} />);

        await open(user);
        await user.click(screen.getByRole("button", { name: "Konfirmasi Tolak" }));

        expect(router.patch).toHaveBeenCalled();
        expect(toast.success).not.toHaveBeenCalled();
    });

    it("disables both actions while the rejection is in flight", async () => {
        const user = userEvent.setup();
        render(<ConfirmPaymentModal transaction={transaction} onClose={vi.fn()} />);

        await open(user);
        await user.click(screen.getByRole("button", { name: "Konfirmasi Tolak" }));

        expect(screen.getByRole("button", { name: "Konfirmasi Tolak" })).toBeDisabled();
        expect(screen.getByRole("button", { name: /Memproses/ })).toBeDisabled();
    });

    it.each([
        ["reason", "Alasan penolakan wajib diisi (minimal 3 huruf)."],
        ["payment", "Status transaksi tidak dapat dikonfirmasi saat ini."],
    ])("shows a refusal under the reason field (%s)", async (key, message) => {
        const user = userEvent.setup();
        pageProps.errors = { [key]: message };
        try {
            render(<ConfirmPaymentModal transaction={transaction} onClose={vi.fn()} />);
            await open(user);

            expect(screen.getByRole("alert")).toHaveTextContent(message);
            expect(screen.getByLabelText("Alasan penolakan")).toHaveAttribute("aria-invalid", "true");
        } finally {
            pageProps.errors = {};
        }
    });
});
