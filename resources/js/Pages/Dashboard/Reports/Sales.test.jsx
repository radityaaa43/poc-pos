import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { render, screen } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { router } from "@inertiajs/react";
import i18n from "@/i18n";
import Sales from "./Sales";

vi.mock("@inertiajs/react", async (importActual) => ({
    ...(await importActual()),
    Head: () => null,
}));
vi.mock("@/Layouts/DashboardLayout", () => ({ default: ({ children }) => children }));

const summary = (over = {}) => ({
    orders_count: 2,
    revenue_total: 247610,
    discount_total: 0,
    items_sold: 3,
    profit_total: 146884,
    average_order: 123805,
    ...over,
});
const props = (over = {}) => ({
    transactions: { data: [], links: [], current_page: 1, per_page: 10 },
    summary: summary(),
    filters: {},
    cashiers: [],
    customers: [],
    ...over,
});

describe("Sales report page", () => {
    beforeEach(async () => {
        window.route = (name) => `/${name}`;
        vi.spyOn(router, "get").mockImplementation(() => {});
        await i18n.changeLanguage("id");
    });
    afterEach(() => vi.restoreAllMocks());

    it("shows profit per order under Profit and the revenue average under revenue", () => {
        render(<Sales {...props()} />);

        expect(screen.getByText(/^Rata-rata Rp\s?73\.442 per transaksi$/)).toBeInTheDocument();
        expect(screen.getByText(/^Setelah diskon • rata-rata Rp\s?123\.805 per transaksi$/)).toBeInTheDocument();
    });

    it("shows a zero profit per order when there are no orders", () => {
        render(<Sales {...props({ summary: summary({ orders_count: 0, profit_total: 0, average_order: 0 }) })} />);

        expect(screen.getByText(/^Rata-rata Rp\s?0 per transaksi$/)).toBeInTheDocument();
    });

    it("writes the sale date as a date and time, not an ISO string", () => {
        const data = [{ id: 1, invoice: "TRX-1", created_at: "2026-12-24T14:30:00", grand_total: 1000, total_profit: 100 }];
        render(<Sales {...props({ transactions: { data, links: [], current_page: 1, per_page: 10 } })} />);

        expect(screen.getByText("24 Des 2026, 14.30")).toBeInTheDocument();
        expect(screen.queryByText("2026-12-24T14:30:00")).toBeNull();
    });

    it("states the period in force", () => {
        render(<Sales {...props({ filters: { start_date: "2026-12-01", end_date: "2026-12-24" } })} />);

        expect(screen.getByText("Periode: 1 Des 2026 – 24 Des 2026")).toBeInTheDocument();
    });

    it("keeps the chosen warehouse when the filter is applied again", async () => {
        render(<Sales {...props({ filters: { warehouse_id: 3 } })} />);

        await userEvent.click(screen.getByRole("button", { name: "Filter" }));
        await userEvent.click(screen.getByRole("button", { name: "Terapkan" }));

        expect(router.get).toHaveBeenCalledWith(
            "/reports.sales.index",
            expect.objectContaining({ warehouse_id: "3" }),
            expect.anything()
        );
    });
});
