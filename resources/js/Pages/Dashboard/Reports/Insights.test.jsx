import { describe, expect, it, vi } from "vitest";
import { render, screen } from "@testing-library/react";
import Insights from "./Insights";
import "@/i18n";

vi.mock("@inertiajs/react", async (importActual) => ({
    ...(await importActual()),
    Head: () => null,
}));
vi.mock("chart.js/auto", () => ({ default: vi.fn() }));

const props = {
    filters: { start_date: "2026-12-01" },
    cashiers: [],
    customers: [],
    categories: [],
    summary: {},
    salesByHour: [],
    salesByDay: [],
    topSellingProducts: [],
    lowPerformingProducts: [],
    marginByProduct: [],
    marginByCategory: [],
    cashierPerformance: [],
    repeatCustomerMetrics: {},
    stockCoverage: {},
    promoMonitor: {},
    loyaltyPerformance: {},
    crmOperations: {},
};

describe("Insights page", () => {
    it("states the period and names the low performing list", () => {
        window.route = (name) => `/${name}`;
        render(<Insights {...props} />);

        expect(screen.getByText("Periode: sejak 1 Des 2026")).toBeInTheDocument();
        expect(screen.getByText("Produk Kurang Laku")).toBeInTheDocument();
    });

    it("words the empty states like their titles", () => {
        window.route = (name) => `/${name}`;
        render(<Insights {...props} />);

        expect(screen.getByText("Belum ada data produk kurang laku pada periode ini.")).toBeInTheDocument();
        expect(screen.getByText("Belum ada pelanggan berulang pada periode ini.")).toBeInTheDocument();
    });
});
