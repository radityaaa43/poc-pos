import React, { useState } from "react";
import { Head, router } from "@inertiajs/react";
import { useTranslation } from "react-i18next";
import { IconSearch, IconReceipt2 } from "@tabler/icons-react";
import DashboardLayout from "@/Layouts/DashboardLayout";
import Input from "@/Components/Dashboard/Input";
import Select from "@/Components/Dashboard/Select";

const cardClass = "bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-800";

// REQ-009 success metric "Split bill": the share of the paid table bills paid with a split, per outlet and month.
const SplitBill = ({ filters, outlets = [], summary, errors = {} }) => {
    const { t, i18n } = useTranslation();
    const [form, setForm] = useState({
        outlet_id: filters?.outlet_id ? String(filters.outlet_id) : "",
        month: filters?.month ?? "",
    });

    const apply = (event) => {
        event.preventDefault();
        const query = Object.fromEntries(Object.entries(form).filter(([, value]) => value !== ""));
        router.get(route("reports.split-bill.index"), query, { preserveState: true, preserveScroll: true });
    };

    const percent = summary.split_percent === null
        ? "-"
        : `${summary.split_percent.toLocaleString(i18n.language, { minimumFractionDigits: 1, maximumFractionDigits: 1 })}%`;

    const cards = [
        ["paidBills", summary.paid_bills],
        ["splitBills", summary.split_bills],
        ["splitEqual", summary.split_equal],
        ["splitItem", summary.split_item],
        ["splitPercent", percent],
    ];

    return (
        <>
            <Head title={t("reports.splitBill.title")} />
            <div className="space-y-6">
                <h1 className="text-2xl font-bold text-slate-900 dark:text-white flex items-center gap-2">
                    <IconReceipt2 size={28} className="text-primary-500" />
                    {t("reports.splitBill.title")}
                </h1>

                <form onSubmit={apply} className={`${cardClass} p-5`}>
                    <div className="grid gap-4 md:grid-cols-3 items-end">
                        {outlets.length > 1 && (
                            <Select
                                label={t("reports.splitBill.outlet")}
                                value={form.outlet_id}
                                onChange={(e) => setForm((prev) => ({ ...prev, outlet_id: e.target.value }))}
                                errors={errors.outlet_id}
                            >
                                <option value="">{t("reports.splitBill.allOutlets")}</option>
                                {outlets.map((outlet) => (
                                    <option key={outlet.id} value={outlet.id}>
                                        {outlet.code} - {outlet.name}
                                    </option>
                                ))}
                            </Select>
                        )}
                        <Input
                            type="month"
                            label={t("reports.splitBill.month")}
                            value={form.month}
                            onChange={(e) => setForm((prev) => ({ ...prev, month: e.target.value }))}
                            errors={errors.month}
                        />
                        <button
                            type="submit"
                            className="inline-flex items-center justify-center gap-2 h-11 px-6 rounded-xl bg-primary-500 hover:bg-primary-600 text-white font-medium transition-colors"
                        >
                            <IconSearch size={18} />
                            {t("reports.splitBill.apply")}
                        </button>
                    </div>
                </form>

                <div className={`${cardClass} p-5`}>
                    <h2 className="font-semibold text-slate-800 dark:text-white">
                        {t("reports.splitBill.summary", { month: summary.month })}
                    </h2>
                    <dl className="mt-4 grid grid-cols-2 gap-4 sm:grid-cols-5">
                        {cards.map(([key, value]) => (
                            <div key={key}>
                                <dt className="text-xs text-slate-500 dark:text-slate-400">{t(`reports.splitBill.${key}`)}</dt>
                                <dd className="text-xl font-semibold text-slate-900 dark:text-white">{value}</dd>
                            </div>
                        ))}
                    </dl>
                    {summary.paid_bills === 0 && (
                        <p className="mt-3 text-sm text-slate-500 dark:text-slate-400">{t("reports.splitBill.empty")}</p>
                    )}
                </div>
            </div>
        </>
    );
};

SplitBill.layout = (page) => <DashboardLayout children={page} />;
export default SplitBill;
