import React, { useState } from "react";
import { Head, router } from "@inertiajs/react";
import { useTranslation } from "react-i18next";
import { IconDatabaseOff, IconReceiptTax, IconSearch } from "@tabler/icons-react";
import DashboardLayout from "@/Layouts/DashboardLayout";
import Input from "@/Components/Dashboard/Input";
import Select from "@/Components/Dashboard/Select";
import Pagination from "@/Components/Dashboard/Pagination";

const cardClass =
    "bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-800";
const thClass =
    "px-4 py-4 text-xs font-semibold text-slate-500 dark:text-slate-400 uppercase whitespace-nowrap";
const tdClass = "px-4 py-4 text-right text-sm text-slate-600 dark:text-slate-400 whitespace-nowrap";

const StatCard = ({ title, value, description }) => (
    <div className={`${cardClass} p-5`}>
        <p className="text-sm font-medium text-slate-500 dark:text-slate-400">{title}</p>
        <p className="text-2xl font-bold text-slate-900 dark:text-white mt-1">{value}</p>
        {description && <p className="text-sm text-slate-500 dark:text-slate-400 mt-1">{description}</p>}
    </div>
);

const Badge = ({ children, tone = "warning" }) => (
    <span
        className={`inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium whitespace-nowrap ${
            tone === "danger"
                ? "bg-danger-50 text-danger-700 dark:bg-danger-950/50 dark:text-danger-400"
                : "bg-warning-50 text-warning-700 dark:bg-warning-950/50 dark:text-warning-400"
        }`}
    >
        {children}
    </span>
);

const DoublePpn = ({ filters, outlets = [], summary = [], totals, sales, errors = {} }) => {
    const { t, i18n } = useTranslation();
    const [filterData, setFilterData] = useState({
        outlet_id: String(filters?.outlet_id ?? ""),
        start_date: filters?.start_date ?? "",
        end_date: filters?.end_date ?? "",
    });
    const handleChange = (field) => (e) =>
        setFilterData((prev) => ({ ...prev, [field]: e.target.value }));

    const applyFilters = (e) => {
        e.preventDefault();
        // Empty dates would fail the server's date rule; leave them out of the query.
        const query = Object.fromEntries(Object.entries(filterData).filter(([, v]) => v !== ""));
        router.get(route("reports.double-ppn.index"), query, {
            preserveScroll: true,
            preserveState: true,
        });
    };

    const money = (value) =>
        value == null
            ? "-"
            : new Intl.NumberFormat(i18n.language, {
                  style: "currency",
                  currency: "IDR",
                  minimumFractionDigits: 0,
              }).format(value);
    const outletName = (id) => outlets.find((outlet) => outlet.id === id)?.name ?? "-";

    const rows = sales?.data ?? [];
    const total = sales?.total ?? rows.length;
    const empty = total === 0;
    const safeTotals = {
        confirmed: totals?.confirmed ?? 0,
        overcharge: totals?.overcharge ?? 0,
        needs_checking: totals?.needs_checking ?? 0,
    };

    return (
        <>
            <Head title={t("reports.doublePpn.title")} />

            <div className="space-y-6">
                <h1 className="text-2xl font-bold text-slate-900 dark:text-white flex items-center gap-2">
                    <IconReceiptTax size={28} className="text-primary-500" />
                    {t("reports.doublePpn.title")}
                </h1>

                <form onSubmit={applyFilters} className={`${cardClass} p-5`}>
                    <div className="grid gap-4 md:grid-cols-2 lg:grid-cols-4 items-end">
                        {outlets.length > 1 && (
                            <Select
                                id="outlet_id"
                                label={t("reports.doublePpn.outlet")}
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
                            type="date"
                            label={t("reports.doublePpn.startDate")}
                            value={filterData.start_date}
                            onChange={handleChange("start_date")}
                            errors={errors.start_date}
                        />
                        <Input
                            type="date"
                            label={t("reports.doublePpn.endDate")}
                            value={filterData.end_date}
                            min={filterData.start_date || undefined}
                            onChange={handleChange("end_date")}
                            errors={errors.end_date}
                        />
                        <button
                            type="submit"
                            className="inline-flex items-center justify-center gap-2 h-11 px-6 rounded-xl bg-primary-500 hover:bg-primary-600 text-white font-medium transition-colors"
                        >
                            <IconSearch size={18} />
                            {t("reports.doublePpn.apply")}
                        </button>
                    </div>
                </form>

                <p className="text-sm text-slate-600 dark:text-slate-400">
                    {t("reports.doublePpn.explanation")}
                </p>
                <p data-testid="double-ppn-limit" className="text-sm text-slate-500 dark:text-slate-400">
                    {t("reports.doublePpn.limit")}
                </p>

                {empty ? (
                    <div className={`${cardClass} flex flex-col items-center justify-center py-16`}>
                        <div className="w-16 h-16 rounded-full bg-slate-100 dark:bg-slate-800 flex items-center justify-center mb-4">
                            <IconDatabaseOff size={32} className="text-slate-400" />
                        </div>
                        <p className="text-lg font-medium text-slate-800 dark:text-slate-200">
                            {t("reports.doublePpn.empty")}
                        </p>
                    </div>
                ) : (
                    <>
                        <div data-tour="reports-summary" className="grid gap-4 sm:grid-cols-3">
                            <StatCard
                                title={t("reports.doublePpn.affectedSales")}
                                value={safeTotals.confirmed}
                            />
                            <StatCard
                                title={t("reports.doublePpn.totalOvercharge")}
                                value={money(safeTotals.overcharge)}
                            />
                            <StatCard
                                title={t("reports.doublePpn.needsChecking")}
                                value={safeTotals.needs_checking}
                            />
                        </div>

                        {summary.length > 0 && (
                            <div className={`${cardClass} overflow-hidden`}>
                                <div className="overflow-x-auto">
                                    <table className="w-full">
                                        <caption className="px-4 py-3 text-left text-sm font-semibold text-slate-900 dark:text-white">
                                            {t("reports.doublePpn.summary")}
                                        </caption>
                                        <thead>
                                            <tr className="border-b border-slate-100 dark:border-slate-800">
                                                <th scope="col" className={`${thClass} text-left`}>
                                                    {t("reports.doublePpn.outletColumn")}
                                                </th>
                                                <th scope="col" className={`${thClass} text-left`}>
                                                    {t("reports.doublePpn.month")}
                                                </th>
                                                <th scope="col" className={`${thClass} text-right`}>
                                                    {t("reports.doublePpn.salesCount")}
                                                </th>
                                                <th scope="col" className={`${thClass} text-right`}>
                                                    {t("reports.doublePpn.overcharge")}
                                                </th>
                                            </tr>
                                        </thead>
                                        <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
                                            {summary.map((row) => (
                                                <tr key={`${row.outlet_id}-${row.month}`}>
                                                    <td className="px-4 py-4 text-left text-sm text-slate-600 dark:text-slate-400 whitespace-nowrap">
                                                        {outletName(row.outlet_id)}
                                                    </td>
                                                    <td className="px-4 py-4 text-left text-sm text-slate-600 dark:text-slate-400 whitespace-nowrap">
                                                        {row.month}
                                                    </td>
                                                    <td className={tdClass}>{row.sales}</td>
                                                    <td className={tdClass}>{money(row.overcharge)}</td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        )}

                        <div className={`${cardClass} overflow-hidden`}>
                            <div className="overflow-x-auto">
                                <table className="w-full">
                                    <caption className="px-4 py-3 text-left text-sm font-semibold text-slate-900 dark:text-white">
                                        {t("reports.doublePpn.salesTable")}
                                    </caption>
                                    <thead>
                                        <tr className="border-b border-slate-100 dark:border-slate-800">
                                            <th scope="col" className={`${thClass} text-left`}>
                                                {t("reports.doublePpn.date")}
                                            </th>
                                            <th scope="col" className={`${thClass} text-left`}>
                                                {t("reports.doublePpn.invoice")}
                                            </th>
                                            <th scope="col" className={`${thClass} text-left`}>
                                                {t("reports.doublePpn.outletColumn")}
                                            </th>
                                            <th scope="col" className={`${thClass} text-left`}>
                                                {t("reports.doublePpn.customer")}
                                            </th>
                                            <th scope="col" className={`${thClass} text-right`}>
                                                {t("reports.doublePpn.charged")}
                                            </th>
                                            <th scope="col" className={`${thClass} text-right`}>
                                                {t("reports.doublePpn.shouldHaveBeen")}
                                            </th>
                                            <th scope="col" className={`${thClass} text-right`}>
                                                {t("reports.doublePpn.overcharge")}
                                            </th>
                                            <th scope="col" className={`${thClass} text-left`}>
                                                {t("reports.doublePpn.status")}
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
                                        {rows.map((row) => (
                                            <tr
                                                key={row.id}
                                                className="hover:bg-slate-50 dark:hover:bg-slate-800/50 transition-colors"
                                            >
                                                <td className="px-4 py-4 text-left text-sm text-slate-600 dark:text-slate-400 whitespace-nowrap">
                                                    {row.date}
                                                </td>
                                                <th
                                                    scope="row"
                                                    className="px-4 py-4 text-left text-sm font-semibold text-slate-900 dark:text-white whitespace-nowrap"
                                                >
                                                    {row.invoice}
                                                </th>
                                                <td className="px-4 py-4 text-left text-sm text-slate-600 dark:text-slate-400 whitespace-nowrap">
                                                    {outletName(row.outlet_id)}
                                                </td>
                                                <td className="px-4 py-4 text-left text-sm text-slate-600 dark:text-slate-400 whitespace-nowrap">
                                                    {row.customer || "-"}
                                                </td>
                                                <td className={tdClass}>{money(row.grand_total)}</td>
                                                <td className={tdClass}>
                                                    {row.needs_checking ? "-" : money(row.should_have_been)}
                                                </td>
                                                <td className={tdClass}>
                                                    {row.needs_checking ? "-" : money(row.overcharge)}
                                                </td>
                                                <td className="px-4 py-4 text-left text-sm whitespace-nowrap space-x-1">
                                                    {row.returned && (
                                                        <Badge tone="danger">{t("reports.doublePpn.returned")}</Badge>
                                                    )}
                                                    {row.needs_checking && (
                                                        <Badge>{t("reports.doublePpn.needsCheckingBadge")}</Badge>
                                                    )}
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        </div>

                        <Pagination links={sales?.links ?? []} />
                    </>
                )}
            </div>
        </>
    );
};

DoublePpn.layout = (page) => <DashboardLayout children={page} />;

export default DoublePpn;
