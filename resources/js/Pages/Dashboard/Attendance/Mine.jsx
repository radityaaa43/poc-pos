import React from "react";
import { Head, router } from "@inertiajs/react";
import { useTranslation } from "react-i18next";
import { IconClockCheck } from "@tabler/icons-react";
import DashboardLayout from "@/Layouts/DashboardLayout";
import Input from "@/Components/Dashboard/Input";

const cardClass = "bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-800";
const thClass =
    "px-4 py-4 text-left text-xs font-semibold text-slate-500 dark:text-slate-400 uppercase whitespace-nowrap";
const tdClass = "px-4 py-4 text-sm text-slate-600 dark:text-slate-400 whitespace-nowrap";
const tagClass =
    "ml-2 inline-block rounded-full bg-slate-100 px-2 py-0.5 text-xs text-slate-600 dark:bg-slate-800 dark:text-slate-300";
const columns = ["date", "outlet", "in", "out", "duration", "status"];

const Mine = ({ filters, entries = [] }) => {
    const { t } = useTranslation();

    const changeMonth = (e) => {
        if (e.target.value) router.get(route("attendance.mine"), { month: e.target.value }, { preserveScroll: true, preserveState: true });
    };

    return (
        <>
            <Head title={t("attendance.mine.title")} />

            <div className="space-y-6">
                <h1 className="text-2xl font-bold text-slate-900 dark:text-white flex items-center gap-2">
                    <IconClockCheck size={28} className="text-primary-500" />
                    {t("attendance.mine.title")}
                </h1>

                <div className={`${cardClass} p-5 md:w-1/3`}>
                    <Input type="month" label={t("attendance.mine.month")} value={filters?.month ?? ""} onChange={changeMonth} />
                </div>

                {entries.length === 0 ? (
                    <p role="status" className={`${cardClass} py-12 text-center text-slate-600 dark:text-slate-400`}>
                        {t("attendance.mine.empty")}
                    </p>
                ) : (
                    <div className={`${cardClass} overflow-hidden`}>
                        <div className="overflow-x-auto">
                            <table className="w-full">
                                <thead>
                                    <tr className="border-b border-slate-100 dark:border-slate-800">
                                        {columns.map((column) => (
                                            <th key={column} scope="col" className={thClass}>
                                                {t(`attendance.mine.${column}`)}
                                            </th>
                                        ))}
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
                                    {entries.map((entry) => (
                                        <tr key={entry.id}>
                                            <td className={tdClass}>{entry.date}</td>
                                            <td className={tdClass}>{entry.outlet}</td>
                                            <td className={tdClass}>{entry.in}</td>
                                            <td className={tdClass}>{entry.out ?? "-"}</td>
                                            <td className={tdClass}>
                                                {entry.minutes === null
                                                    ? "-"
                                                    : t("attendance.duration", { h: Math.floor(entry.minutes / 60), m: entry.minutes % 60 })}
                                            </td>
                                            <td className={tdClass}>
                                                {t(`attendance.status.${entry.status}`)}
                                                {entry.corrected && <span className={tagClass}>{t("attendance.tags.corrected")}</span>}
                                                {entry.added && <span className={tagClass}>{t("attendance.tags.added")}</span>}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    </div>
                )}
            </div>
        </>
    );
};

Mine.layout = (page) => <DashboardLayout children={page} />;

export default Mine;
