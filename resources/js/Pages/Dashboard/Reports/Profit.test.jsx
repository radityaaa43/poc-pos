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
