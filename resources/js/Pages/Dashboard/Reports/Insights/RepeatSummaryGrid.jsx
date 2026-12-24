import {
    IconClock,
    IconCoin,
    IconTrendingUp,
    IconUsers,
} from "@tabler/icons-react";
import SummaryCard from "./SummaryCard";
import { formatCurrency, formatPercentage } from "./format";

export default function RepeatSummaryGrid({ repeatSummary, stockCoverageSummary }) {
    return (
        <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
            <SummaryCard
                title="Pelanggan Aktif"
                value={(repeatSummary.active_customers ?? 0).toLocaleString("id-ID")}
                description={`${repeatSummary.new_customers ?? 0} pelanggan baru`}
                icon={IconUsers}
                gradient="from-sky-500 to-sky-700"
            />
            <SummaryCard
                title="Pelanggan Berulang"
                value={`${formatPercentage(repeatSummary.repeat_rate ?? 0)}%`}
                description={`${repeatSummary.repeat_customers ?? 0} pelanggan belanja lebih dari sekali`}
                icon={IconTrendingUp}
                gradient="from-primary-500 to-primary-700"
            />
            <SummaryCard
                title="Porsi Penjualan Member"
                value={`${formatPercentage(repeatSummary.member_revenue_share ?? 0)}%`}
                description={`${formatCurrency(
                    repeatSummary.member_revenue_total ?? 0
                )} dari seluruh penjualan`}
                icon={IconCoin}
                gradient="from-teal-500 to-teal-700"
            />
            <SummaryCard
                title="Stok Perlu Perhatian"
                value={(
                    (stockCoverageSummary.critical ?? 0) +
                    (stockCoverageSummary.low ?? 0)
                ).toLocaleString("id-ID")}
                description={`${stockCoverageSummary.window_days ?? 0} hari jendela analisa`}
                icon={IconClock}
                gradient="from-rose-500 to-rose-700"
            />
        </div>
    );
}
