import React, { useState } from "react";
import { Head, router } from "@inertiajs/react";
import { useTranslation } from "react-i18next";
import { IconDatabaseOff, IconFileSearch, IconSearch } from "@tabler/icons-react";
import DashboardLayout from "@/Layouts/DashboardLayout";
import Input from "@/Components/Dashboard/Input";
import Select from "@/Components/Dashboard/Select";
import Pagination from "@/Components/Dashboard/Pagination";

const cardClass =
    "bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-800";
const thClass =
    "px-4 py-3 text-xs font-semibold text-slate-500 dark:text-slate-400 uppercase whitespace-nowrap";
const tdClass = "px-4 py-3 text-sm text-slate-600 dark:text-slate-400 whitespace-nowrap";

const formatCurrency = (value = 0) =>
    new Intl.NumberFormat("id-ID", {
        style: "currency",
        currency: "IDR",
        minimumFractionDigits: 0,
    }).format(value);

// #543: the read-only credit exception report (REQ-007 metric).
const CreditExceptions = ({ filters, outlets = [], count = 0, exceptions, errors = {}, timezone = "UTC" }) => {
    const { t, i18n } = useTranslation();
    const [filterData, setFilterData] = useState({
        outlet_id: String(filters?.outlet_id ?? ""),
        month: filters?.month ?? "",
    });
    const rows = exceptions?.data ?? [];

    const handleChange = (field) => (e) =>
        setFilterData((prev) => ({ ...prev, [field]: e.target.value }));

    const applyFilters = (e) => {
        e.preventDefault();
        // Empty values would fail the server's rules; leave them out of the query.
        const query = Object.fromEntries(Object.entries(filterData).filter(([, v]) => v !== ""));
        router.get(route("credit-exceptions.index"), query, {
            preserveScroll: true,
            preserveState: true,
        });
    };

    // The app's day, not the browser's: a decision at 23:00 app time is that day for the report.
    const formatDate = (value) => {
        if (!value) return "-";
        const date = new Date(value);
        if (Number.isNaN(date.getTime())) return value;
        return date.toLocaleDateString(i18n.language, { day: "2-digit", month: "short", year: "numeric", timeZone: timezone });
    };

    return (
        <>
            <Head title={t("creditExceptions.title")} />

            <div className="space-y-6">
                <h1 className="text-2xl font-bold text-slate-900 dark:text-white flex items-center gap-2">
                    <IconFileSearch size={28} className="text-primary-500" />
                    {t("creditExceptions.title")}
                </h1>

                <form onSubmit={applyFilters} className={`${cardClass} p-5`}>
                    <div className="grid gap-4 md:grid-cols-2 lg:grid-cols-3 items-end">
                        {outlets.length > 1 && (
                            <Select
                                id="outlet_id"
                                label={t("creditExceptions.outlet")}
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
                        )}
                        <Input
                            type="month"
                            label={t("creditExceptions.month")}
                            value={filterData.month}
                            onChange={handleChange("month")}
                            errors={errors.month}
                        />
                        <button
                            type="submit"
                            className="inline-flex items-center justify-center gap-2 h-11 px-6 rounded-xl bg-primary-500 hover:bg-primary-600 text-white font-medium transition-colors"
                        >
                            <IconSearch size={18} />
                            {t("creditExceptions.apply")}
                        </button>
                    </div>
                </form>

                <div className={`${cardClass} p-5 space-y-4`}>
                    <p aria-live="polite" className="text-lg font-semibold text-slate-800 dark:text-slate-200">
                        {t("creditExceptions.count", { total: count })}
                    </p>

                    {rows.length === 0 ? (
                        <div className="flex flex-col items-center justify-center py-16">
                            <div className="w-16 h-16 rounded-full bg-slate-100 dark:bg-slate-800 flex items-center justify-center mb-4">
                                <IconDatabaseOff size={32} className="text-slate-400" />
                            </div>
                            <p className="text-lg font-medium text-slate-800 dark:text-slate-200">
                                {t("creditExceptions.empty")}
                            </p>
                        </div>
                    ) : (
                        <div className="overflow-x-auto">
                            <table className="w-full">
                                <caption className="sr-only">{t("creditExceptions.caption")}</caption>
                                <thead>
                                    <tr className="border-b border-slate-200 dark:border-slate-800">
                                        <th scope="col" className={thClass}>{t("creditExceptions.date")}</th>
                                        <th scope="col" className={thClass}>{t("creditExceptions.customer")}</th>
                                        <th scope="col" className={`${thClass} text-right`}>{t("creditExceptions.amount")}</th>
                                        <th scope="col" className={`${thClass} text-right`}>{t("creditExceptions.remainingLimit")}</th>
                                        <th scope="col" className={thClass}>{t("creditExceptions.limitStatus")}</th>
                                        <th scope="col" className={thClass}>{t("creditExceptions.approver")}</th>
                                        <th scope="col" className={thClass}>{t("creditExceptions.cashier")}</th>
                                        <th scope="col" className={thClass}>{t("creditExceptions.reason")}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {rows.map((row) => (
                                        <tr key={row.id} className="border-b border-slate-100 dark:border-slate-800">
                                            <td className={tdClass}>{formatDate(row.date)}</td>
                                            <td className={`${tdClass} text-slate-800 dark:text-slate-200`}>{row.customer}</td>
                                            <td className={`${tdClass} text-right`}>{formatCurrency(row.amount)}</td>
                                            <td className={`${tdClass} text-right`}>{formatCurrency(row.remaining_limit)}</td>
                                            <td className={tdClass}>
                                                {row.over_by != null ? (
                                                    <span className="font-medium text-warning-600">
                                                        {t("creditExceptions.overBy", { value: formatCurrency(row.over_by) })}
                                                    </span>
                                                ) : row.overdue ? (
                                                    <span className="inline-flex rounded-full bg-danger-50 px-2.5 py-1 text-xs font-semibold text-danger-600 dark:bg-danger-950/40 dark:text-danger-300">
                                                        {t("creditExceptions.overdue")}
                                                    </span>
                                                ) : (
                                                    "-"
                                                )}
                                            </td>
                                            <td className={tdClass}>{row.approver || "-"}</td>
                                            <td className={tdClass}>{row.cashier || "-"}</td>
                                            <td className={`${tdClass} whitespace-normal min-w-[14rem]`}>{row.reason || "-"}</td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                </div>

                {exceptions?.last_page > 1 && <Pagination links={exceptions.links} />}
            </div>
        </>
    );
};

CreditExceptions.layout = (page) => <DashboardLayout children={page} />;

export default CreditExceptions;
