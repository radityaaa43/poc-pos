import React, { useState } from "react";
import { router, usePage } from "@inertiajs/react";
import { useTranslation } from "react-i18next";
import { IconChartLine } from "@tabler/icons-react";

const rupiah = (value) =>
    new Intl.NumberFormat("id-ID", { style: "currency", currency: "IDR", minimumFractionDigits: 0 }).format(value);

const monthLabel = (month, language) =>
    new Intl.DateTimeFormat(language === "en" ? "en-GB" : "id-ID", { month: "long", year: "numeric" }).format(
        new Date(`${month}-01T00:00:00`)
    );

/** REQ-007 "Piutang macet": the overdue total at each of the last 12 month-ends (last row = this month). */
export default function OverdueTrend({ rows = [], outlets = [], outletId = null }) {
    const { t, i18n } = useTranslation();
    const { errors } = usePage().props;
    const [busy, setBusy] = useState(false);
    const biggest = Math.max(...rows.map((row) => row.overdue), 1);
    // Plan §6: the trend is empty when every one of the twelve months is zero, not when there are no rows.
    const empty = rows.every((row) => row.count === 0);

    const changeOutlet = (event) =>
        router.get(route("aging.index"), event.target.value ? { outlet_id: event.target.value } : {}, {
            preserveScroll: true,
            preserveState: true,
            onStart: () => setBusy(true),
            onFinish: () => setBusy(false),
        });

    return (
        <section className="rounded-2xl border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900">
            <div className="flex flex-wrap items-center justify-between gap-3">
                <h2 className="flex items-center gap-2 font-semibold text-slate-800 dark:text-white">
                    <IconChartLine size={22} className="text-primary-500" />
                    {t("overdueTrend.title")}
                </h2>
                {outlets.length > 1 && (
                    <div>
                        <label htmlFor="overdue_trend_outlet" className="mr-2 text-sm text-slate-600 dark:text-slate-300">
                            {t("overdueTrend.outlet")}
                        </label>
                        <select
                            id="overdue_trend_outlet"
                            value={outletId ?? ""}
                            onChange={changeOutlet}
                            className="rounded-xl border border-slate-200 bg-slate-50 px-3 py-1.5 text-sm dark:border-slate-700 dark:bg-slate-800 dark:text-slate-200"
                        >
                            <option value="">{t("overdueTrend.allOutlets")}</option>
                            {outlets.map((outlet) => (
                                <option key={outlet.id} value={outlet.id}>{outlet.name}</option>
                            ))}
                        </select>
                    </div>
                )}
            </div>

            {errors?.outlet_id && <p role="alert" className="mt-2 text-sm text-danger-600 dark:text-danger-400">{errors.outlet_id}</p>}

            {empty ? (
                <p className="mt-3 text-sm text-slate-500 dark:text-slate-400">{t("overdueTrend.empty")}</p>
            ) : (
                <table className="mt-4 w-full text-left" aria-busy={busy}>
                    <caption className="mb-2 text-left text-xs text-slate-500 dark:text-slate-400">{t("overdueTrend.restated")}</caption>
                    <thead>
                        <tr>
                            <th scope="col" className="px-3 py-2 text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{t("overdueTrend.month")}</th>
                            <th scope="col" className="px-3 py-2 text-right text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{t("overdueTrend.bills")}</th>
                            <th scope="col" className="px-3 py-2 text-right text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{t("overdueTrend.overdue")}</th>
                        </tr>
                    </thead>
                    <tbody className={busy ? "opacity-60" : undefined}>
                        {rows.map((row) => (
                            <tr key={row.month} className="border-t border-slate-100 dark:border-slate-800">
                                <td className="px-3 py-2 text-sm text-slate-700 dark:text-slate-300">{monthLabel(row.month, i18n.language)}</td>
                                <td className="px-3 py-2 text-right text-sm text-slate-700 dark:text-slate-300">{row.count}</td>
                                <td className="px-3 py-2 text-right text-sm font-semibold text-slate-900 dark:text-white">
                                    {rupiah(row.overdue)}
                                    <div aria-hidden="true" className="mt-1 h-1 w-full rounded bg-slate-100 dark:bg-slate-800">
                                        <div className="h-1 rounded bg-primary-500" style={{ width: `${(row.overdue / biggest) * 100}%` }} />
                                    </div>
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            )}
        </section>
    );
}
