import React, { useState } from "react";
import { Head, router } from "@inertiajs/react";
import { useTranslation } from "react-i18next";
import { IconDatabaseOff, IconReceiptTax, IconSearch } from "@tabler/icons-react";
import DashboardLayout from "@/Layouts/DashboardLayout";
import Input from "@/Components/Dashboard/Input";
import Select from "@/Components/Dashboard/Select";

const cardClass =
    "bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-800";
const thClass =
    "px-4 py-4 text-xs font-semibold text-slate-500 dark:text-slate-400 uppercase whitespace-nowrap";
const tdClass = "px-4 py-4 text-right text-sm text-slate-600 dark:text-slate-400 whitespace-nowrap";

// The service returns these keys in display order: PPN, the pre-release row, PB1, then the total.
const rows = ["ppn", "preRelease", "pb1", "total"];
const columns = ["base", "service", "taxCollected", "returnedBase", "returnedService", "returnedTax", "netBase", "netService", "netTax"];

const Tax = ({ filters, outlets = [], report = {}, empty = false, errors = {}, inclusiveReturns = 0 }) => {
    const { t, i18n } = useTranslation();
    const [filterData, setFilterData] = useState({
        outlet_id: String(filters?.outlet_id ?? ""),
        month: filters?.month ?? "",
    });
    const [processing, setProcessing] = useState(false);
    const format = (value) =>
        new Intl.NumberFormat(i18n.language, { style: "currency", currency: "IDR", minimumFractionDigits: 0 }).format(value ?? 0);
    const handleChange = (field) => (e) =>
        setFilterData((prev) => ({ ...prev, [field]: e.target.value }));

    const applyFilters = (e) => {
        e.preventDefault();
        setProcessing(true);
        const query = Object.fromEntries(Object.entries(filterData).filter(([, v]) => v !== ""));
        router.get(route("reports.tax.index"), query, {
            preserveScroll: true,
            preserveState: true,
            onFinish: () => setProcessing(false),
        });
    };

    return (
        <>
            <Head title={t("reports.tax.title")} />

            <div className="space-y-6">
                <h1 className="text-2xl font-bold text-slate-900 dark:text-white flex items-center gap-2">
                    <IconReceiptTax size={28} className="text-primary-500" />
                    {t("reports.tax.title")}
                </h1>

                <form onSubmit={applyFilters} className={`${cardClass} p-5`}>
                    <div className="grid gap-4 md:grid-cols-3 items-end">
                        <Select
                            id="outlet_id"
                            label={t("reports.tax.outlet")}
                            value={filterData.outlet_id}
                            onChange={handleChange("outlet_id")}
                            error={errors.outlet_id}
                        >
                            {outlets.map((outlet) => (
                                <option key={outlet.id} value={outlet.id}>
                                    {outlet.name}
                                </option>
                            ))}
                        </Select>
                        <Input
                            type="month"
                            label={t("reports.tax.month")}
                            value={filterData.month}
                            onChange={handleChange("month")}
                            errors={errors.month}
                        />
                        <button
                            type="submit"
                            disabled={processing}
                            className="inline-flex items-center justify-center gap-2 h-11 px-6 rounded-xl bg-primary-500 hover:bg-primary-600 disabled:opacity-60 disabled:cursor-not-allowed text-white font-medium transition-colors"
                        >
                            <IconSearch size={18} />
                            {t("reports.tax.apply")}
                        </button>
                    </div>
                </form>

                {inclusiveReturns > 0 && (
                    <p
                        role="note"
                        className="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800 dark:border-amber-900 dark:bg-amber-950 dark:text-amber-200"
                    >
                        {t("reports.tax.inclusiveReturnsWarning")}
                    </p>
                )}

                {empty ? (
                    <div role="status" className={`${cardClass} flex flex-col items-center justify-center py-16`}>
                        <div className="w-16 h-16 rounded-full bg-slate-100 dark:bg-slate-800 flex items-center justify-center mb-4">
                            <IconDatabaseOff size={32} className="text-slate-400" />
                        </div>
                        <p className="text-lg font-medium text-slate-800 dark:text-slate-200">
                            {t("reports.tax.empty")}
                        </p>
                    </div>
                ) : (
                    <div className={`${cardClass} overflow-hidden`}>
                        <div className="overflow-x-auto">
                            <table className="w-full" aria-busy={processing}>
                                <caption className="px-4 pt-4 text-left text-sm text-slate-500 dark:text-slate-400">
                                    {t("reports.tax.caption")}
                                </caption>
                                <thead>
                                    <tr className="border-b border-slate-100 dark:border-slate-800">
                                        <th scope="col" className={`${thClass} text-left`}>
                                            {t("reports.tax.kind")}
                                        </th>
                                        <th scope="col" className={`${thClass} text-right`}>
                                            {t("reports.tax.bills")}
                                        </th>
                                        {columns.map((column) => (
                                            <th key={column} scope="col" className={`${thClass} text-right`}>
                                                {t(`reports.tax.${column}`)}
                                            </th>
                                        ))}
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
                                    {rows.map((key) => {
                                        const row = report[key] ?? {};
                                        return (
                                            <tr
                                                key={key}
                                                className={key === "total" ? "font-semibold" : "hover:bg-slate-50 dark:hover:bg-slate-800/50 transition-colors"}
                                            >
                                                <th scope="row" className="px-4 py-4 text-left text-sm font-semibold text-slate-900 dark:text-white whitespace-nowrap">
                                                    {t(`reports.tax.${key}`)}
                                                </th>
                                                <td className={tdClass}>{row.bills ?? 0}</td>
                                                <td className={tdClass}>{format(row.base)}</td>
                                                <td className={tdClass}>{format(row.service)}</td>
                                                <td className={tdClass}>{format(row.tax)}</td>
                                                <td className={tdClass}>{format(row.returned_base)}</td>
                                                <td className={tdClass}>{format(row.returned_service)}</td>
                                                <td className={tdClass}>{format(row.returned_tax)}</td>
                                                <td className={tdClass}>{format(row.net_base)}</td>
                                                <td className={tdClass}>{format(row.net_service)}</td>
                                                <td className={tdClass}>{format(row.net_tax)}</td>
                                            </tr>
                                        );
                                    })}
                                </tbody>
                            </table>
                        </div>
                    </div>
                )}

                <p className="text-xs text-slate-400 dark:text-slate-500">{t("reports.tax.note")}</p>
            </div>
        </>
    );
};

Tax.layout = (page) => <DashboardLayout children={page} />;

export default Tax;
