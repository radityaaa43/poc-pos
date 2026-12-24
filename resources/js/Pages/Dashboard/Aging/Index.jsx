import React from "react";
import DashboardLayout from "@/Layouts/DashboardLayout";
import OverdueTrend from "@/Components/Dashboard/OverdueTrend";
import hasAnyPermission from "@/Utils/Permission";
import { Head, Link, usePage } from "@inertiajs/react";
import { useTranslation } from "react-i18next";
import { dueText } from "@/Utils/dueText";
import {
    IconAlertTriangle,
    IconChartBar,
    IconClock,
    IconCurrencyDollar,
    IconReceipt,
    IconTruck,
} from "@tabler/icons-react";

const formatCurrency = (value = 0) =>
    new Intl.NumberFormat("id-ID", {
        style: "currency",
        currency: "IDR",
        minimumFractionDigits: 0,
    }).format(value);

const formatDate = (value) => {
    if (!value) return "-";
    const d = new Date(value);
    if (Number.isNaN(d.getTime())) return value;
    return d.toLocaleDateString("id-ID", {
        day: "2-digit",
        month: "short",
        year: "numeric",
    });
};

const overdueTotal = (summary) =>
    summary
        ?.filter((b) => ["0-30", "31-60", "61-90", "90+"].includes(b.bucket))
        .reduce((s, b) => s + (b.remaining || 0), 0) || 0;

const agingBucketLabel = (bucket) => {
    const map = {
        current: "Belum Jatuh Tempo",
        "0-30": "1-30 Hari",
        "31-60": "31-60 Hari",
        "61-90": "61-90 Hari",
        "90+": "90+ Hari",
        paid: "Lunas",
    };
    return map[bucket] || bucket;
};

const agingBucketColor = (bucket) => {
    const map = {
        current: "bg-success-100 text-success-700 dark:bg-success-950/30 dark:text-success-400",
        "0-30": "bg-warning-100 text-warning-700 dark:bg-warning-950/30 dark:text-warning-400",
        "31-60": "bg-warning-100 text-warning-700 dark:bg-warning-950/30 dark:text-warning-400",
        "61-90": "bg-orange-100 text-orange-700 dark:bg-orange-950/30 dark:text-orange-400",
        "90+": "bg-rose-100 text-rose-700 dark:bg-rose-950/30 dark:text-rose-400",
        paid: "bg-slate-100 text-slate-500 dark:bg-slate-800 dark:text-slate-400",
    };
    return map[bucket] || "bg-slate-100 text-slate-600";
};

export default function AgingIndex() {
    const { t } = useTranslation();
    const { payableAgingSummary, receivableAgingSummary, payableNotifications, receivableNotifications, overdueTrend = [], overdueTrendOutlets = [], overdueTrendOutletId = null } = usePage().props;

    // Without payables-access the payable page answers 403, so the row stays as plain text.
    const canOpenPayable = hasAnyPermission(["payables-access"]);
    const PayableRow = canOpenPayable ? Link : "div";

    const payableTotalOutstanding = payableAgingSummary?.reduce((s, b) => s + (b.remaining || 0), 0) || 0;
    const receivableTotalOutstanding = receivableAgingSummary?.reduce((s, b) => s + (b.remaining || 0), 0) || 0;

    const payablesDueSoon = payableNotifications?.length || 0;
    const receivablesDueSoon = receivableNotifications?.length || 0;

    return (
        <>
            <Head title="Aging & Pengingat" />
            <div className="space-y-6">
                <div>
                    <h1 className="text-2xl font-bold text-slate-900 dark:text-white flex items-center gap-2">
                        <IconChartBar size={28} className="text-primary-500" />
                        Aging & Pengingat
                    </h1>
                    <p className="text-sm text-slate-500 dark:text-slate-400">
                        Ringkasan piutang dan hutang berdasarkan aging bucket, plus pengingat jatuh tempo.
                    </p>
                </div>

                {/* Summary Cards */}
                <div className="grid grid-cols-2 md:grid-cols-4 gap-4">
                    <div className="rounded-2xl border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900">
                        <div className="flex items-center gap-2 mb-3">
                            <div className="p-2 rounded-lg bg-rose-50 dark:bg-rose-950/30">
                                <IconTruck size={20} className="text-rose-500" />
                            </div>
                            <p className="text-xs font-semibold text-slate-500 dark:text-slate-400 uppercase tracking-wide">Total Hutang</p>
                        </div>
                        <p className="text-2xl font-bold text-slate-900 dark:text-white">
                            {formatCurrency(payableTotalOutstanding)}
                        </p>
                        <p className="text-xs text-slate-500 dark:text-slate-400 mt-1">{payablesDueSoon} akan jatuh tempo</p>
                    </div>

                    <div className="rounded-2xl border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900">
                        <div className="flex items-center gap-2 mb-3">
                            <div className="p-2 rounded-lg bg-primary-50 dark:bg-primary-950/30">
                                <IconReceipt size={20} className="text-primary-500" />
                            </div>
                            <p className="text-xs font-semibold text-slate-500 dark:text-slate-400 uppercase tracking-wide">Total Piutang</p>
                        </div>
                        <p className="text-2xl font-bold text-slate-900 dark:text-white">
                            {formatCurrency(receivableTotalOutstanding)}
                        </p>
                        <p className="text-xs text-slate-500 dark:text-slate-400 mt-1">{receivablesDueSoon} akan jatuh tempo</p>
                    </div>

                    <div className="rounded-2xl border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900">
                        <div className="flex items-center gap-2 mb-3">
                            <div className="p-2 rounded-lg bg-amber-50 dark:bg-amber-950/30">
                                <IconAlertTriangle size={20} className="text-amber-500" />
                            </div>
                            <p className="text-xs font-semibold text-slate-500 dark:text-slate-400 uppercase tracking-wide">{t("reportFigures.payablesOverdue")}</p>
                        </div>
                        <p className="text-2xl font-bold text-amber-600">
                            {formatCurrency(overdueTotal(payableAgingSummary))}
                        </p>
                        <p className="text-xs text-slate-500 dark:text-slate-400 mt-1">{t("reportFigures.overdueFrom")}</p>
                    </div>

                    <div className="rounded-2xl border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900">
                        <div className="flex items-center gap-2 mb-3">
                            <div className="p-2 rounded-lg bg-rose-50 dark:bg-rose-950/30">
                                <IconReceipt size={20} className="text-rose-500" />
                            </div>
                            <p className="text-xs font-semibold text-slate-500 dark:text-slate-400 uppercase tracking-wide">{t("reportFigures.receivablesOverdue")}</p>
                        </div>
                        <p className="text-2xl font-bold text-rose-600">
                            {formatCurrency(overdueTotal(receivableAgingSummary))}
                        </p>
                        <p className="text-xs text-slate-500 dark:text-slate-400 mt-1">{t("reportFigures.overdueFrom")}</p>
                    </div>
                </div>

                <div className="grid grid-cols-1 md:grid-cols-2 gap-6">
                    {/* Payable Aging */}
                    <div className="rounded-2xl border border-slate-200 bg-white dark:border-slate-800 dark:bg-slate-900">
                        <div className="px-5 py-4 border-b border-slate-100 dark:border-slate-800">
                            <h2 className="text-lg font-semibold text-slate-900 dark:text-white flex items-center gap-2">
                                <IconTruck size={20} className="text-rose-500" />
                                Aging Hutang Supplier
                            </h2>
                        </div>
                        <div className="p-5">
                            <div className="space-y-3 mb-6">
                                {payableAgingSummary?.map((bucket) => (
                                    <div key={bucket.bucket} className="flex items-center justify-between">
                                        <span className={`px-2.5 py-1 rounded-full text-xs font-semibold ${agingBucketColor(bucket.bucket)}`}>
                                            {agingBucketLabel(bucket.bucket)}
                                        </span>
                                        <div className="text-right">
                                            <p className="text-sm font-bold text-slate-800 dark:text-white">
                                                {formatCurrency(bucket.remaining)}
                                            </p>
                                            <p className="text-xs text-slate-500 dark:text-slate-400">{bucket.count} nota</p>
                                        </div>
                                    </div>
                                ))}
                            </div>

                            {payableNotifications?.length > 0 && (
                                <div>
                                    <h3 className="text-sm font-semibold text-slate-700 dark:text-slate-200 mb-3 flex items-center gap-1.5">
                                        <IconClock size={16} className="text-warning-500" />
                                        Akan Jatuh Tempo
                                    </h3>
                                    <div className="space-y-2">
                                        {payableNotifications.map((item) => (
                                            <PayableRow
                                                key={item.id}
                                                {...(canOpenPayable ? { href: route("payables.show", item.id) } : {})}
                                                className={`flex items-center justify-between p-3 rounded-xl border border-slate-100 dark:border-slate-800 ${canOpenPayable ? "hover:bg-slate-50 dark:hover:bg-slate-800/50 transition-colors" : ""}`}
                                            >
                                                <div>
                                                    <p className="text-sm font-medium text-slate-800 dark:text-white">{item.title}</p>
                                                    <p className="text-xs text-slate-500 dark:text-slate-400">{dueText(t, item.due_days)}</p>
                                                </div>
                                                <div className="text-right">
                                                    <p className="text-sm font-semibold text-warning-600">{item.subtitle}</p>
                                                </div>
                                            </PayableRow>
                                        ))}
                                    </div>
                                </div>
                            )}
                        </div>
                    </div>

                    {/* Receivable Aging */}
                    <div className="rounded-2xl border border-slate-200 bg-white dark:border-slate-800 dark:bg-slate-900">
                        <div className="px-5 py-4 border-b border-slate-100 dark:border-slate-800">
                            <h2 className="text-lg font-semibold text-slate-900 dark:text-white flex items-center gap-2">
                                <IconReceipt size={20} className="text-primary-500" />
                                Aging Piutang Pelanggan
                            </h2>
                        </div>
                        <div className="p-5">
                            <div className="space-y-3 mb-6">
                                {receivableAgingSummary?.map((bucket) => (
                                    <div key={bucket.bucket} className="flex items-center justify-between">
                                        <span className={`px-2.5 py-1 rounded-full text-xs font-semibold ${agingBucketColor(bucket.bucket)}`}>
                                            {agingBucketLabel(bucket.bucket)}
                                        </span>
                                        <div className="text-right">
                                            <p className="text-sm font-bold text-slate-800 dark:text-white">
                                                {formatCurrency(bucket.remaining)}
                                            </p>
                                            <p className="text-xs text-slate-500 dark:text-slate-400">{bucket.count} nota</p>
                                        </div>
                                    </div>
                                ))}
                            </div>

                            {receivableNotifications?.length > 0 && (
                                <div>
                                    <h3 className="text-sm font-semibold text-slate-700 dark:text-slate-200 mb-3 flex items-center gap-1.5">
                                        <IconClock size={16} className="text-warning-500" />
                                        Akan Jatuh Tempo
                                    </h3>
                                    <div className="space-y-2">
                                        {receivableNotifications.map((item) => (
                                            <Link
                                                key={item.id}
                                                href={route("receivables.show", item.id)}
                                                className="flex items-center justify-between p-3 rounded-xl border border-slate-100 dark:border-slate-800 hover:bg-slate-50 dark:hover:bg-slate-800/50 transition-colors"
                                            >
                                                <div>
                                                    <p className="text-sm font-medium text-slate-800 dark:text-white">{item.title}</p>
                                                    <p className="text-xs text-slate-500 dark:text-slate-400">{dueText(t, item.due_days)}</p>
                                                </div>
                                                <div className="text-right">
                                                    <p className="text-sm font-semibold text-warning-600">{item.subtitle}</p>
                                                </div>
                                            </Link>
                                        ))}
                                    </div>
                                </div>
                            )}
                        </div>
                    </div>
                </div>
                <OverdueTrend rows={overdueTrend} outlets={overdueTrendOutlets} outletId={overdueTrendOutletId} />
            </div>
        </>
    );
}

AgingIndex.layout = (page) => <DashboardLayout children={page} />;
