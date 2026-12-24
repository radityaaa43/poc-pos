import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { render, screen, within } from "@testing-library/react";
import { router } from "@inertiajs/react";
import i18n from "@/i18n";
import Profit from "./Profit";

vi.mock("@inertiajs/react", async (importActual) => ({
    ...(await importActual()),
    Head: () => null,
}));
vi.mock("@/Layouts/DashboardLayout", () => ({ default: ({ children }) => children }));
const permissions = vi.hoisted(() => ({ granted: [] }));
vi.mock("@/Utils/authorization", () => ({
    useAuthorization: () => ({ can: (name) => permissions.granted.includes(name) }),
}));

const summary = (over = {}) => ({
    profit_total: 15000,
    revenue_total: 40000,
    orders_count: 1,
    items_sold: 1,
    average_profit: 15000,
    margin: 37.5,
    best_invoice: "INV-1",
    best_profit: 15000,
    waste_cost_total: 2000,
    profit_after_waste: 13000,
    ...over,
});
const filters = (over = {}) => ({
    start_date: "",
    end_date: "",
    invoice: "",
    cashier_id: "",
    customer_id: "",
    ...over,
});
const props = (over = {}) => ({
    transactions: { data: [], links: [], current_page: 1, per_page: 10 },
    summary: summary(),
    filters: filters(),
    cashiers: [],
    customers: [],
    ...over,
});

describe("Profit report page: waste line", () => {
    beforeEach(async () => {
        window.route = (name) => `/${name}`;
        vi.spyOn(router, "get").mockImplementation(() => {});
        await i18n.changeLanguage("id");
    });
    afterEach(() => vi.restoreAllMocks());

    it("shows waste cost and profit after waste as their own cards, separate from the sales profit", () => {
        render(<Profit {...props()} />);

        const cost = screen.getByText("Biaya waste").closest("div.relative");
        expect(within(cost).getByText(/Rp\s?2\.000/)).toBeInTheDocument();
        expect(within(cost).getByText("Tidak termasuk HPP penjualan")).toBeInTheDocument();

        const after = screen.getByText("Profit setelah waste").closest("div.relative");
        expect(within(after).getByText(/Rp\s?13\.000/)).toBeInTheDocument();

        // The sales line is unchanged: waste never joins it.
        const sales = screen.getByText("Total Profit").closest("div.relative");
        expect(within(sales).getByText(/Rp\s?15\.000/)).toBeInTheDocument();
        expect(screen.getByRole("link", { name: /Lihat laporan waste/ })).toHaveAttribute(
            "href",
            "/reports.waste.index",
        );
    });

    it("hides both cards and says why while an invoice, cashier or customer filter is set", () => {
        render(
            <Profit
                {...props({
                    summary: summary({ waste_cost_total: null, profit_after_waste: null }),
                    filters: filters({ invoice: "INV-1" }),
                })}
            />,
        );

        expect(screen.queryByText("Biaya waste")).not.toBeInTheDocument();
        expect(screen.queryByText("Profit setelah waste")).not.toBeInTheDocument();
        expect(
            screen.getByText("Biaya waste tidak ditampilkan saat filter faktur, kasir atau pelanggan aktif"),
        ).toBeInTheDocument();
    });

    it("shows a negative profit after waste with its sign", () => {
        render(
            <Profit
                {...props({ summary: summary({ waste_cost_total: 3000, profit_after_waste: -2000 }) })}
            />,
        );

        const after = screen.getByText("Profit setelah waste").closest("div.relative");
        expect(within(after).getByText(/-Rp\s?2\.000/)).toBeInTheDocument();
    });
});

describe("Profit report page: payment fee line", () => {
    beforeEach(async () => {
        window.route = (name) => `/${name}`;
        vi.spyOn(router, "get").mockImplementation(() => {});
        await i18n.changeLanguage("id");
    });
    afterEach(() => vi.restoreAllMocks());

    const detail = (over = {}) => ({
        configured: true,
        methods: [
            { method: "cash", payments: 1, received: 50000, fee: null },
            { method: "qris", payments: 2, received: 100000, fee: 700 },
        ],
        other: { payments: 0, received: 0 },
        ...over,
    });
    const withFee = (line = {}, over = {}) =>
        summary({
            cost_lines: [{ key: "payment_fee", amount: 700, failed: false, detail: detail(), ...line }],
            net_profit: 12300,
            ...over,
        });
    const card = (title) => screen.getByText(title).closest("div.relative");
    const cells = (method) =>
        within(screen.getByRole("rowheader", { name: method }).closest("tr"))
            .getAllByRole("cell")
            .map((cell) => cell.textContent.replace(/\s/g, ""));
    const feeTitle = "Biaya transaksi pembayaran";
    const netTitle = "Laba bersih (sebelum pajak penghasilan)";

    it("shows the fee card, the net profit and one breakdown row per method", () => {
        render(<Profit {...props({ summary: withFee() })} />);

        expect(within(card(feeTitle)).getByText(/^Rp\s?700$/)).toBeInTheDocument();
        expect(within(card(netTitle)).getByText(/^Rp\s?12\.300$/)).toBeInTheDocument();
        expect(screen.getByRole("heading", { name: "Rincian biaya transaksi" })).toBeInTheDocument();
        expect(cells("QRIS")).toEqual(["2", "Rp100.000", "Rp700"]);
        // A method without a rate says so, never "Rp 0".
        expect(cells("Tunai")).toEqual(["1", "Rp50.000", "Belumdiatur"]);
        expect(screen.queryByRole("rowheader", { name: "Metode lain" })).not.toBeInTheDocument();
    });

    it("shows Rp 0 for a method with a saved 0 % rate", () => {
        const zero = detail({ methods: [{ method: "cash", payments: 1, received: 50000, fee: 0 }] });
        render(<Profit {...props({ summary: withFee({ amount: 0, detail: zero }) })} />);

        expect(cells("Tunai")).toEqual(["1", "Rp50.000", "Rp0"]);
    });

    it("says Belum diatur, with no fee number, when the outlet has no rate", () => {
        const unrated = detail({
            configured: false,
            methods: [{ method: "cash", payments: 1, received: 50000, fee: null }],
        });
        render(<Profit {...props({ summary: withFee({ amount: 0, detail: unrated }, { net_profit: 13000 }) })} />);

        expect(within(card(feeTitle)).getByText("Belum diatur")).toBeInTheDocument();
        expect(within(card(feeTitle)).queryByText(/Rp/)).not.toBeInTheDocument();
        expect(cells("Tunai")).toEqual(["1", "Rp50.000", "Belumdiatur"]);
        expect(within(card(netTitle)).getByText(/^Rp\s?13\.000$/)).toBeInTheDocument();
    });

    it("keeps Belum diatur when there is no rate and no payment", () => {
        const empty = detail({ configured: false, methods: [] });
        render(<Profit {...props({ summary: withFee({ amount: 0, detail: empty }) })} />);

        expect(screen.getAllByText("Belum diatur")).toHaveLength(2);
        expect(screen.queryByRole("rowheader")).not.toBeInTheDocument();
    });

    it("says when a rated outlet received nothing in the period", () => {
        render(<Profit {...props({ summary: withFee({ amount: 0, detail: detail({ methods: [] }) }) })} />);

        expect(within(card(feeTitle)).getByText(/^Rp\s?0$/)).toBeInTheDocument();
        expect(screen.getByText("Belum ada pembayaran pada periode ini")).toBeInTheDocument();
    });

    it("sums the methods no rate can be set for in one row without a fee", () => {
        const other = detail({ other: { payments: 3, received: 75000 } });
        render(<Profit {...props({ summary: withFee({ detail: other }) })} />);

        expect(cells("Metode lain")).toEqual(["3", "Rp75.000", "-"]);
    });

    it("shows a negative net profit with its sign", () => {
        render(<Profit {...props({ summary: withFee({}, { net_profit: -4000 }) })} />);

        expect(within(card(netTitle)).getByText(/^-Rp\s?4\.000$/)).toBeInTheDocument();
    });

    it("hides the fee, its breakdown and the net profit under a filter and says why", () => {
        const hidden = summary({
            cost_lines: [{ key: "payment_fee", amount: null, failed: false }],
            net_profit: null,
        });
        render(<Profit {...props({ summary: hidden, filters: filters({ invoice: "INV-1" }) })} />);

        expect(screen.queryByText(feeTitle)).not.toBeInTheDocument();
        expect(screen.queryByText("Rincian biaya transaksi")).not.toBeInTheDocument();
        expect(screen.queryByText(netTitle)).not.toBeInTheDocument();
        expect(
            screen.getByText(
                "Biaya harian, biaya tetap, biaya transaksi pembayaran, dan laba bersih tidak ditampilkan saat filter faktur, kasir, pelanggan, atau gudang aktif.",
            ),
        ).toBeInTheDocument();
    });

    it("says in English why a filter hides the fee", async () => {
        await i18n.changeLanguage("en");
        const hidden = summary({ cost_lines: [{ key: "payment_fee", amount: null, failed: false }], net_profit: null });
        render(<Profit {...props({ summary: hidden, filters: filters({ invoice: "INV-1" }) })} />);

        expect(
            screen.getByText(
                "Daily expenses, fixed costs, payment transaction fees and net profit are not shown while an invoice, cashier, customer or warehouse filter is active.",
            ),
        ).toBeInTheDocument();
    });

    it("shows no figure for a fee that could not be calculated", () => {
        const failed = summary({
            cost_lines: [{ key: "payment_fee", amount: null, failed: true }],
            net_profit: null,
        });
        render(<Profit {...props({ summary: failed })} />);

        expect(within(card(feeTitle)).getByText("-")).toBeInTheDocument();
        expect(within(card(feeTitle)).getByText(/Sebagian biaya tidak bisa dihitung/)).toBeInTheDocument();
        expect(screen.queryByText(netTitle)).not.toBeInTheDocument();
    });

    it("reads in English", async () => {
        await i18n.changeLanguage("en");
        render(<Profit {...props({ summary: withFee() })} />);

        expect(screen.getByText("Payment transaction fees")).toBeInTheDocument();
        expect(screen.getByText("Net profit (before income tax)")).toBeInTheDocument();
        expect(screen.getByRole("heading", { name: "Payment fee breakdown" })).toBeInTheDocument();
        expect(cells("Cash")).toEqual(["1", "Rp50.000", "Notset"]);
    });
});

// REQ-013: the cost lines the server sends, and the net profit left after them.
describe("Profit report page: cost lines", () => {
    beforeEach(async () => {
        window.route = (name) => `/${name}`;
        vi.spyOn(router, "get").mockImplementation(() => {});
        await i18n.changeLanguage("id");
    });
    afterEach(() => {
        vi.restoreAllMocks();
        permissions.granted = [];
    });

    const card = (title) => screen.getByText(title, { exact: true }).closest("div.relative");
    const line = (over = {}) => ({ key: "fixed_cost", amount: 4000, failed: false, ...over });
    const NET = "Laba bersih (sebelum pajak penghasilan)";
    const HIDDEN = /Biaya harian, biaya tetap, biaya transaksi pembayaran, dan laba bersih tidak ditampilkan/;

    it("shows one card per cost line and the net profit", () => {
        render(<Profit {...props({ summary: summary({ cost_lines: [line()], net_profit: 9000 }) })} />);

        expect(within(card("Biaya tetap")).getByText(/Rp\s?4\.000/)).toBeInTheDocument();
        expect(within(card("Biaya tetap")).getByText("Nominal bulanan dibagi per hari")).toBeInTheDocument();
        expect(within(card(NET)).getByText(/Rp\s?9\.000/)).toBeInTheDocument();
        expect(screen.queryByText(HIDDEN)).not.toBeInTheDocument();
    });

    it("writes a negative net profit with its minus sign", () => {
        render(<Profit {...props({ summary: summary({ cost_lines: [line({ amount: 20000 })], net_profit: -7000 }) })} />);

        expect(within(card(NET)).getByText(/-\s?Rp\s?7\.000/)).toBeInTheDocument();
    });

    it("hides a line and the net under a filter, and says why", () => {
        render(<Profit {...props({ summary: summary({ cost_lines: [line({ amount: null })], net_profit: null }) })} />);

        expect(screen.queryByText("Biaya tetap")).not.toBeInTheDocument();
        expect(screen.queryByText(NET)).not.toBeInTheDocument();
        expect(screen.getByText(HIDDEN)).toBeInTheDocument();
    });

    it("shows a failed line without a number and no net profit", () => {
        render(<Profit {...props({ summary: summary({ cost_lines: [line({ amount: null, failed: true })], net_profit: null }) })} />);

        expect(within(card("Biaya tetap")).getByText("-")).toBeInTheDocument();
        expect(within(card("Biaya tetap")).getByText("Sebagian biaya tidak bisa dihitung; Laba bersih tidak ditampilkan.")).toBeInTheDocument();
        expect(screen.queryByText(NET)).not.toBeInTheDocument();
        expect(screen.queryByText(HIDDEN)).not.toBeInTheDocument();
    });

    it("shows Biaya harian with its sign when only a cancellation falls in the period", () => {
        const reversal = line({ key: "operating_expense", amount: -1000 });
        render(<Profit {...props({ summary: summary({ cost_lines: [reversal], net_profit: 14000 }) })} />);

        expect(within(card("Biaya harian")).getByText(/-\s?Rp\s?1\.000/)).toBeInTheDocument();
        expect(within(card("Biaya harian")).getByText("Dicatat dikurangi yang dibatalkan")).toBeInTheDocument();
    });

    it.each(["expenses-record", "expenses-void"])("links to the expense list with %s", (permission) => {
        permissions.granted = [permission];
        render(<Profit {...props()} />);

        expect(screen.getByRole("link", { name: "Lihat biaya harian" })).toHaveAttribute("href", "/expenses.index");
    });

    it("has no expense list link without an expense permission", () => {
        render(<Profit {...props()} />);

        expect(screen.queryByRole("link", { name: "Lihat biaya harian" })).not.toBeInTheDocument();
    });

    it("reads in English", async () => {
        await i18n.changeLanguage("en");
        permissions.granted = ["expenses-record"];
        const daily = line({ key: "operating_expense" });
        render(<Profit {...props({ summary: summary({ cost_lines: [daily, line()], net_profit: 5000 }) })} />);

        expect(card("Daily expenses")).toHaveTextContent("Recorded minus cancelled");
        expect(screen.getByRole("link", { name: "View daily expenses" })).toBeInTheDocument();
        expect(card("Fixed costs")).toHaveTextContent("Monthly amounts spread per day");
        expect(card("Net profit (before income tax)")).toHaveTextContent("After waste and costs");
    });
});

describe("Profit report page: date and period", () => {
    beforeEach(async () => {
        window.route = (name) => `/${name}`;
        await i18n.changeLanguage("id");
    });

    it("writes the sale date as a date and time and states the period", () => {
        const data = [{ id: 1, invoice: "INV-1", created_at: "2026-12-24T14:30:00", grand_total: 1000, total_profit: 100 }];
        render(
            <Profit
                {...props({
                    transactions: { data, links: [], current_page: 1, per_page: 10 },
                    filters: filters({ end_date: "2026-12-24" }),
                })}
            />
        );

        expect(screen.getAllByText("24 Des 2026, 14.30").length).toBeGreaterThan(0);
        expect(screen.queryByText("2026-12-24T14:30:00")).toBeNull();
        expect(screen.getByText("Periode: sampai 24 Des 2026")).toBeInTheDocument();
    });
});
