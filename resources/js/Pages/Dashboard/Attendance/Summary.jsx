import React from "react";
import { Head, router } from "@inertiajs/react";
import { useTranslation } from "react-i18next";
import { IconChartBar } from "@tabler/icons-react";
import DashboardLayout from "@/Layouts/DashboardLayout";
import Input from "@/Components/Dashboard/Input";

const cardClass = "bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-800";
const thClass =
    "px-4 py-4 text-left text-xs font-semibold text-slate-500 dark:text-slate-400 uppercase whitespace-nowrap";
const tdClass = "px-4 py-4 text-sm text-slate-600 dark:text-slate-400 whitespace-nowrap";
const columns = ["days", "hours", "late", "absent", "missed"];

const Summary = ({ outlet, filters, rows = [], totals }) => {
    const { t } = useTranslation();

    const changeMonth = (e) => {
        if (e.target.value) router.get(route("attendance.summary.index"), { month: e.target.value }, { preserveScroll: true, preserveState: true });
    };
    const figures = (r) => [
        r.days,
        t("attendance.duration", { h: Math.floor(r.minutes / 60), m: r.minutes % 60 }),
        t("attendance.summary.lateValue", { n: r.late_count, m: r.late_minutes }),
        r.absent,
        r.missed,
    ];

    return (
        <>
            <Head title={t("attendance.summary.title")} />

            <div className="space-y-6">
                <div>
                    <h1 className="text-2xl font-bold text-slate-900 dark:text-white flex items-center gap-2">
                        <IconChartBar size={28} className="text-primary-500" />
                        {t("attendance.summary.title")}
                    </h1>
                    {outlet && <p className="text-sm text-slate-600 dark:text-slate-300">{outlet.name}</p>}
                </div>

                <div className={`${cardClass} p-5 md:w-1/3`}>
                    <Input type="month" label={t("attendance.summary.month")} value={filters?.month ?? ""} onChange={changeMonth} />
                </div>

                {rows.length === 0 ? (
                    <p role="status" className={`${cardClass} py-12 text-center text-slate-600 dark:text-slate-400`}>
                        {t("attendance.summary.empty")}
                    </p>
                ) : (
                    <div className={`${cardClass} overflow-hidden`}>
                        <div className="overflow-x-auto">
                            <table className="w-full">
                                <thead>
                                    <tr className="border-b border-slate-100 dark:border-slate-800">
                                        <th scope="col" className={thClass}>
                                            {t("attendance.entries.staff")}
                                        </th>
                                        {columns.map((column) => (
                                            <th key={column} scope="col" className={thClass}>
                                                {t(`attendance.summary.${column}`)}
                                            </th>
                                        ))}
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
                                    {rows.map((r) => (
                                        <tr key={r.user_id}>
                                            <td className={tdClass}>
                                                {r.deleted ? `${r.name} ${t("attendance.summary.deleted")}` : r.name}
                                            </td>
                                            {figures(r).map((value, i) => (
                                                <td key={columns[i]} className={tdClass}>
                                                    {value}
                                                </td>
                                            ))}
                                        </tr>
                                    ))}
                                </tbody>
                                <tfoot>
                                    <tr className="border-t border-slate-200 font-semibold dark:border-slate-700">
                                        <td className={tdClass}>{t("common.labels.total")}</td>
                                        {figures(totals).map((value, i) => (
                                            <td key={columns[i]} className={tdClass}>
                                                {value}
                                            </td>
                                        ))}
                                    </tr>
                                </tfoot>
                            </table>
                        </div>
                    </div>
                )}
            </div>
        </>
    );
};

Summary.layout = (page) => <DashboardLayout children={page} />;

export default Summary;
