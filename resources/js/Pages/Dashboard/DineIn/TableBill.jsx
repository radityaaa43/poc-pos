import React from "react";
import DashboardLayout from "@/Layouts/DashboardLayout";
import { Head } from "@inertiajs/react";
import { useTranslation } from "react-i18next";

const formatCurrency = (value = 0) =>
    new Intl.NumberFormat("id-ID", {
        style: "currency",
        currency: "IDR",
        minimumFractionDigits: 0,
    }).format(value);

const SOURCE_LABELS = { qr: "sourceQr", pos: "sourcePos" };

const PART_STATUS = {
    unpaid: "partUnpaid",
    paid: "partPaid",
    cancelled: "partCancelled",
};

/** A table's unpaid bills and its open equal split (#427, AC-06). Split controls and part payment arrive in later slices. */
export default function TableBill({ table, bills = [], split = null, total = 0 }) {
    const { t } = useTranslation();

    return (
        <>
            <Head title={t("dine.tableBill.title")} />

            <div className="space-y-6 p-4 sm:p-6">
                <h1 className="text-xl font-semibold text-slate-800 dark:text-slate-100">
                    {t("dine.tableBill.title")} · {t("dine.tableBill.table", { name: table.name })}
                </h1>

                <section className="rounded-lg border border-slate-200 bg-white dark:border-slate-700 dark:bg-slate-900">
                    <h2 className="border-b border-slate-200 px-4 py-3 font-semibold text-slate-700 dark:border-slate-700 dark:text-slate-200">
                        {t("dine.tableBill.bills")}
                    </h2>

                    {bills.length === 0 ? (
                        <p className="px-4 py-6 text-sm text-slate-500 dark:text-slate-400">
                            {t("dine.tableBill.empty")}
                        </p>
                    ) : (
                        <table className="w-full text-sm">
                            <thead className="text-left text-slate-500 dark:text-slate-400">
                                <tr>
                                    <th className="px-4 py-2">{t("dine.tableBill.order")}</th>
                                    <th className="px-4 py-2">{t("dine.tableBill.source")}</th>
                                    <th className="px-4 py-2 text-right">{t("dine.tableBill.owed")}</th>
                                </tr>
                            </thead>
                            <tbody>
                                {bills.map((bill) => (
                                    <tr key={bill.id} className="border-t border-slate-100 dark:border-slate-800">
                                        <td className="px-4 py-2 text-slate-700 dark:text-slate-200">{bill.invoice}</td>
                                        <td className="px-4 py-2 text-slate-500 dark:text-slate-400">
                                            {SOURCE_LABELS[bill.source] ? t(`dine.tableBill.${SOURCE_LABELS[bill.source]}`) : bill.source}
                                        </td>
                                        <td className="px-4 py-2 text-right text-slate-800 dark:text-slate-100">
                                            {formatCurrency(bill.owed)}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    )}

                    <div className="flex justify-between border-t border-slate-200 px-4 py-3 font-semibold text-slate-800 dark:border-slate-700 dark:text-slate-100">
                        <span>{t("dine.tableBill.total")}</span>
                        <span>{formatCurrency(total)}</span>
                    </div>
                </section>

                {split && (
                    <section className="rounded-lg border border-slate-200 bg-white dark:border-slate-700 dark:bg-slate-900">
                        <h2 className="border-b border-slate-200 px-4 py-3 font-semibold text-slate-700 dark:border-slate-700 dark:text-slate-200">
                            {t("dine.tableBill.split")} · {split.parts_count} {t("dine.tableBill.parts")}
                        </h2>
                        <ul className="divide-y divide-slate-100 dark:divide-slate-800">
                            {split.parts.map((part) => (
                                <li key={part.position} className="flex items-center justify-between px-4 py-2 text-sm">
                                    <span className="text-slate-700 dark:text-slate-200">
                                        {t("dine.tableBill.part", { number: part.position })}
                                    </span>
                                    <span className="flex items-center gap-4">
                                        <span className="text-slate-500 dark:text-slate-400">
                                            {t(`dine.tableBill.${PART_STATUS[part.status]}`)}
                                        </span>
                                        <span className="font-medium text-slate-800 dark:text-slate-100">
                                            {formatCurrency(part.amount)}
                                        </span>
                                    </span>
                                </li>
                            ))}
                        </ul>
                    </section>
                )}
            </div>
        </>
    );
}

TableBill.layout = (page) => <DashboardLayout children={page} />;
