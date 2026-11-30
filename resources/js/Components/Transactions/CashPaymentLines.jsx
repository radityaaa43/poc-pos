import React from "react";
import { useTranslation } from "react-i18next";

// The receipt's cash lines: the cash due, what was handed over, the rounding kept apart from the sale, the
// change, and each split tender (a cash tender carries its own rounding). Written in both languages.
const tenderLabels = {
    cash: "Tunai",
    bank_transfer: "Transfer Bank",
    midtrans: "Midtrans",
    xendit: "Xendit",
    qris: "QRIS",
};

const signed = (format, value) => `${value > 0 ? "+" : ""}${format(value)}`;

export default function CashPaymentLines({ transaction, format }) {
    const { t } = useTranslation();
    const isCash = transaction.payment_method === "cash";
    const rounding = Number(transaction.cash_rounding || 0);
    const cashDue = Number(transaction.grand_total || 0) + rounding;

    return (
        <>
            {isCash && (
                <>
                    {rounding !== 0 && (
                        <div className="flex justify-between pt-2 text-slate-600 dark:text-slate-400">
                            <span>{t("pos.cashRounding.cashDue")}</span>
                            <span>{format(cashDue)}</span>
                        </div>
                    )}
                    <div className={`flex justify-between text-slate-600 dark:text-slate-400 ${rounding === 0 ? "pt-2" : ""}`}>
                        <span>Tunai</span>
                        <span>{format(transaction.cash)}</span>
                    </div>
                    {rounding !== 0 && (
                        <div className="flex justify-between text-slate-600 dark:text-slate-400">
                            <span>{t("pos.cashRounding.rounding")}</span>
                            <span>{signed(format, rounding)}</span>
                        </div>
                    )}
                    <div className="flex justify-between font-medium text-success-600 dark:text-success-400">
                        <span>Kembali</span>
                        <span>{format(transaction.change)}</span>
                    </div>
                </>
            )}
            {transaction.tenders?.length > 0 && (
                <div className="mt-3 space-y-1 border-t border-slate-200 pt-3 dark:border-slate-700">
                    {transaction.tenders.map((tender) => (
                        <div key={tender.id} className="flex justify-between text-slate-600 dark:text-slate-400">
                            <span>{tenderLabels[tender.method] ?? tender.method}</span>
                            <span>
                                {format(tender.amount)}
                                {Number(tender.rounding || 0) !== 0 && ` (${signed(format, Number(tender.rounding))})`}
                            </span>
                        </div>
                    ))}
                </div>
            )}
        </>
    );
}
