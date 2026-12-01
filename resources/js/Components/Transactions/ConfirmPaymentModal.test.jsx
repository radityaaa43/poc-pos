import { afterEach, beforeAll, describe, expect, it, vi } from "vitest";
import { render, screen } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import i18n from "@/i18n";
import ConfirmPaymentModal from "./ConfirmPaymentModal";

const { pageProps } = vi.hoisted(() => ({ pageProps: { errors: {} } }));
vi.mock("@inertiajs/react", () => ({ router: { patch: vi.fn() }, usePage: () => ({ props: pageProps }) }));
import { router } from "@inertiajs/react";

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
        const message = "Jumlah diterima kurang dari tagihan transfer (Rp 10.000). Biarkan menunggu sampai kekurangannya masuk.";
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
