import React from "react";
import { useTranslation } from "react-i18next";

const thClass =
    "px-4 py-3 text-xs font-semibold text-slate-500 dark:text-slate-400 uppercase whitespace-nowrap";
const tdClass = "px-4 py-3 text-right text-sm text-slate-600 dark:text-slate-400 whitespace-nowrap";

// REQ-013: where the payment-fee figure comes from, method by method.
export default function PaymentFeeBreakdown({ detail, formatCurrency }) {
    const { t } = useTranslation();
    const rows =
        detail.other.payments > 0 ? [...detail.methods, { ...detail.other, method: "other" }] : detail.methods;
    // A method with no rate says so instead of "0"; no rate can be set for the other methods at all.
    const feeText = ({ method, fee }) => {
        if (method === "other") return "-";
        return fee === null ? t("profitReport.paymentFee.notSet") : formatCurrency(fee);
    };

    return (
        <section
            aria-labelledby="payment-fee-breakdown"
            className="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-800 p-5"
        >
            <h2 id="payment-fee-breakdown" className="text-lg font-semibold text-slate-900 dark:text-white">
                {t("profitReport.paymentFee.title")}
            </h2>
            {rows.length === 0 ? (
                <p className="mt-2 text-sm text-slate-500 dark:text-slate-400">
                    {t(detail.configured ? "profitReport.paymentFee.empty" : "profitReport.paymentFee.notSet")}
                </p>
            ) : (
                <div className="mt-2 overflow-x-auto">
                    <table className="w-full">
                        <thead>
                            <tr className="border-b border-slate-100 dark:border-slate-800">
                                <th scope="col" className={`${thClass} text-left`}>
                                    {t("profitReport.paymentFee.method")}
                                </th>
                                {["payments", "received", "fee"].map((column) => (
                                    <th key={column} scope="col" className={`${thClass} text-right`}>
                                        {t(`profitReport.paymentFee.${column}`)}
                                    </th>
                                ))}
                            </tr>
                        </thead>
                        <tbody>
                            {rows.map((row) => (
                                <tr key={row.method} className="border-b border-slate-100 dark:border-slate-800">
                                    <th
                                        scope="row"
                                        className="px-4 py-3 text-left text-sm font-medium text-slate-900 dark:text-white"
                                    >
                                        {t(`profitReport.paymentFee.methods.${row.method}`)}
                                    </th>
                                    <td className={tdClass}>{row.payments}</td>
                                    <td className={tdClass}>{formatCurrency(row.received)}</td>
                                    <td className={tdClass}>{feeText(row)}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
        </section>
    );
}
