import React from "react";
import { useTranslation } from "react-i18next";

const formatCurrency = (value) =>
    new Intl.NumberFormat("id-ID", {
        style: "currency",
        currency: "IDR",
        minimumFractionDigits: 0,
    }).format(value);

// The value is a plain `Y-m-d`: UTC keeps a browser west of UTC from showing the day before.
const formatDate = (value, language) =>
    new Intl.DateTimeFormat(language === "en" ? "en-GB" : "id-ID", {
        day: "numeric",
        month: "long",
        year: "numeric",
        timeZone: "UTC",
    }).format(new Date(value));

const orDash = (value, format = String) => (value === null ? "-" : format(value));

const ROWS = [
    ["shiftsCounted", (period) => String(period.shifts)],
    ["averageDifference", (period) => orDash(period.average_difference, formatCurrency)],
    ["withDifference", (period) => orDash(period.with_difference)],
];

/** REQ-010 success metrics (#691): cash difference before and after rounding, and outlets using bill rules. */
export default function CashRoundingMetric({ cashRoundingMetric = null, billRuleOutlets = null }) {
    const { t, i18n } = useTranslation();

    if (!cashRoundingMetric) return null;

    const { state, started_on: startedOn, after_days: afterDays, before, after } = cashRoundingMetric;

    return (
        <section
            aria-labelledby={state === "on" ? "cash-rounding-metric-title" : undefined}
            className="rounded-2xl border border-slate-200 bg-white p-5 text-sm text-slate-600 dark:border-slate-800 dark:bg-slate-900 dark:text-slate-300"
        >
            {state === "on" ? (
                <>
                    <h2 id="cash-rounding-metric-title" className="text-lg font-semibold text-slate-900 dark:text-white">
                        {t("cashierShifts.roundingMetric.title")}
                    </h2>
                    <p className="mt-1">
                        {t("cashierShifts.roundingMetric.startedOn", { tanggal: formatDate(startedOn, i18n.language) })}
                    </p>
                    <div className="mt-4 overflow-x-auto">
                        <table className="w-full text-left">
                            <thead>
                                <tr>
                                    <td />
                                    <th scope="col" className="px-3 py-2 text-right">{t("cashierShifts.roundingMetric.before")}</th>
                                    <th scope="col" className="px-3 py-2 text-right">{t("cashierShifts.roundingMetric.after")}</th>
                                </tr>
                            </thead>
                            <tbody>
                                {ROWS.map(([key, value]) => (
                                    <tr key={key} className="border-t border-slate-100 dark:border-slate-800">
                                        <th scope="row" className="py-2 font-normal">{t(`cashierShifts.roundingMetric.${key}`)}</th>
                                        <td className="px-3 py-2 text-right font-semibold text-slate-900 dark:text-white">{value(before)}</td>
                                        <td className="px-3 py-2 text-right font-semibold text-slate-900 dark:text-white">{value(after)}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                    {afterDays < 30 && <p className="mt-3">{t("cashierShifts.roundingMetric.afterDays", { n: afterDays })}</p>}
                </>
            ) : (
                <p>{t(`cashierShifts.roundingMetric.${state}`)}</p>
            )}

            {billRuleOutlets && (
                <p className="mt-3">
                    {t("cashierShifts.roundingMetric.billRuleOutlets", { n: billRuleOutlets.using, m: billRuleOutlets.total })}
                </p>
            )}
        </section>
    );
}
