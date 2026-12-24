import { describe, expect, it } from "vitest";
import { render, screen } from "@testing-library/react";
import { IconReceipt2 } from "@tabler/icons-react";
import SummaryCard from "./SummaryCard";
import EmptyState from "./EmptyState";
import ChartCard from "./ChartCard";
import SummaryGrid from "./SummaryGrid";
import RepeatSummaryGrid from "./RepeatSummaryGrid";
import TopSellingProductsTable from "./TopSellingProductsTable";
import "@/i18n";

describe("Insights components", () => {
    it("SummaryCard renders its title, value and description", () => {
        render(
            <SummaryCard
                title="Pendapatan"
                value="Rp 1.000"
                description="3 transaksi"
                icon={IconReceipt2}
                gradient="from-primary-500 to-primary-700"
            />
        );

        expect(screen.getByText("Pendapatan")).toBeInTheDocument();
        expect(screen.getByText("Rp 1.000")).toBeInTheDocument();
        expect(screen.getByText("3 transaksi")).toBeInTheDocument();
    });

    it("EmptyState renders its message", () => {
        render(<EmptyState message="Belum ada data untuk periode ini." />);

        expect(
            screen.getByText("Belum ada data untuk periode ini.")
        ).toBeInTheDocument();
    });

    it("ChartCard renders a canvas when it has data", () => {
        const { container } = render(
            <ChartCard
                title="Sales by Hour"
                subtitle="Pola omzet per jam."
                chartRef={{ current: null }}
                hasData
            />
        );

        expect(screen.getByText("Sales by Hour")).toBeInTheDocument();
        expect(screen.getByText("Pola omzet per jam.")).toBeInTheDocument();
        expect(container.querySelector("canvas")).toBeInTheDocument();
    });

    it("SummaryGrid renders the revenue card from the summary", () => {
        render(
            <SummaryGrid
                summary={{ revenue_total: 14856600, orders_count: 120, profit_total: 8813040, average_order: 123805 }}
                cashierPerformance={[]}
            />
        );

        expect(screen.getByText("Pendapatan")).toBeInTheDocument();
        expect(screen.getByText(/^120 transaksi • rata-rata Rp\s?123\.805$/)).toBeInTheDocument();
        expect(screen.getByText(/^Rata-rata Rp\s?73\.442 per transaksi$/)).toBeInTheDocument();
    });

    it("RepeatSummaryGrid renders the active-customer card", () => {
        render(
            <RepeatSummaryGrid
                repeatSummary={{ active_customers: 7, new_customers: 1 }}
                stockCoverageSummary={{}}
            />
        );

        expect(screen.getByText("Pelanggan Aktif")).toBeInTheDocument();
        expect(screen.getByText("1 pelanggan baru")).toBeInTheDocument();
    });

    it("RepeatSummaryGrid names the repeat and member-share cards for what they measure", () => {
        render(
            <RepeatSummaryGrid
                repeatSummary={{ repeat_customers: 12, member_revenue_total: 1250000, member_revenue_share: 25 }}
                stockCoverageSummary={{}}
            />
        );

        expect(screen.getByText("Pelanggan Berulang")).toBeInTheDocument();
        expect(screen.getByText("12 pelanggan belanja lebih dari sekali")).toBeInTheDocument();
        expect(screen.getByText("Porsi Penjualan Member")).toBeInTheDocument();
        expect(screen.getByText(/^Rp\s?1\.250\.000 dari seluruh penjualan$/)).toBeInTheDocument();
    });

    it("TopSellingProductsTable renders a product row", () => {
        render(
            <TopSellingProductsTable
                topSellingProducts={[
                    {
                        product_id: 1,
                        product_title: "Kopi Susu",
                        product_sku: "K1",
                        category_name: "Minuman",
                        qty_sold: 3,
                        revenue_total: 30000,
                        profit_total: 10000,
                    },
                ]}
            />
        );

        expect(screen.getByText("Top Selling Products")).toBeInTheDocument();
        expect(screen.getByText("Kopi Susu")).toBeInTheDocument();
    });
});
