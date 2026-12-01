import { describe, it, expect, vi, beforeAll } from "vitest";
import { render, screen } from "@testing-library/react";
import i18n from "@/i18n";
import CheckoutPaymentPanel from "./CheckoutPaymentPanel";

vi.mock("@inertiajs/react", () => ({
    router: { post: vi.fn(), reload: vi.fn() },
    usePage: () => ({ props: {} }),
}));
vi.mock("react-hot-toast", () => ({ default: Object.assign(vi.fn(), { success: vi.fn(), error: vi.fn() }) }));
vi.mock("axios", () => ({ default: { get: vi.fn(() => Promise.resolve({ data: { tables: [] } })), post: vi.fn() } }));
vi.mock("@/Components/POS/TableOrderModal", () => ({ default: () => null }));

const emptyTender = { method: "", amount: "", cash_received: "", bank_account_id: null };

const props = {
    carts: [],
    payLaterEnabled: false,
    payLater: false,
    setPayLater: vi.fn(),
    setSelectedBankAccount: vi.fn(),
    setPaymentMethod: vi.fn(),
    selectedCustomer: null,
    dueDate: "",
    setDueDate: vi.fn(),
    orderNote: "",
    setOrderNote: vi.fn(),
    orderType: "in_store",
    handleOrderTypeChange: vi.fn(),
    orderName: "",
    setOrderName: vi.fn(),
    isDelivery: false,
    shippingInput: "",
    setShippingInput: vi.fn(),
    formatPrice: (value = 0) => String(value),
    discountInput: "",
    setDiscountInput: vi.fn(),
    paymentOptions: [
        { value: "cash", label: "Tunai" },
        { value: "qris", label: "QRIS" },
    ],
    paymentMethod: "cash",
    splitMode: false,
    setSplitMode: vi.fn(),
    setSplitTenders: vi.fn(),
    emptyTender,
    resetSplitTenders: vi.fn(),
    splitRemaining: 10000,
    splitTenders: [{ ...emptyTender }, { ...emptyTender }],
    updateSplitTender: vi.fn(),
    bankAccounts: [],
    selectedBankAccount: null,
    isCashPayment: true,
    payable: 10000,
    cash: 0,
    cashDue: 10000,
    t: (key) => key,
    cashRounding: 0,
    cashInput: "",
    setCashInput: vi.fn(),
    quickCashAmounts: [10000, 20000, 50000, 100000],
    showsChange: false,
    change: 0,
    promoDiscount: 0,
    pricingPreview: { summary: {} },
    redeemPointsInput: "",
    setRedeemPointsInput: vi.fn(),
    selectedVoucherId: "",
    setSelectedVoucherId: vi.fn(),
};

beforeAll(() => i18n.changeLanguage("id"));

describe("CheckoutPaymentPanel", () => {
    it("offers the payment methods", () => {
        render(<CheckoutPaymentPanel {...props} />);

        expect(screen.getByRole("button", { name: "Tunai" })).toBeInTheDocument();
        expect(screen.getByRole("button", { name: "QRIS" })).toBeInTheDocument();
    });

    it("shows the cash tender row in split mode", () => {
        render(
            <CheckoutPaymentPanel
                {...props}
                splitMode
                isCashPayment={false}
                splitTenders={[
                    { ...emptyTender, method: "cash" },
                    { ...emptyTender },
                ]}
            />
        );

        expect(screen.getByPlaceholderText("Uang diterima (opsional)")).toBeInTheDocument();
    });
});
