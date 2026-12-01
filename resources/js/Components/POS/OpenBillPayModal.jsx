import React, { useState } from "react";
import { router } from "@inertiajs/react";
import { useTranslation } from "react-i18next";
import toast from "react-hot-toast";
import Modal from "@/Components/Dashboard/Modal";
import { useOnlineStatus } from "@/Context/OnlineStatusContext";
import { includedTaxLabel } from "@/Utils/billTotals";
import { cashAdjustment } from "@/Utils/cashRounding";

const formatPrice = (value = 0) =>
    Number(value || 0).toLocaleString("id-ID", {
        style: "currency",
        currency: "IDR",
        minimumFractionDigits: 0,
    });

const inputClass =
    "w-full h-11 rounded-xl border border-slate-200 bg-slate-50 px-3 text-sm text-slate-900 dark:border-slate-700 dark:bg-slate-800 dark:text-white";

/**
 * Settles an unpaid bill: a dine-in order's bill (POST dine-orders.pay) or a pay-later POS sale
 * (POST transactions.settle), with the same tenders[] payload as POS checkout. It never creates a new
 * transaction, and it is online only (a settle is never queued).
 * Gateway methods (QRIS, Midtrans, Xendit) leave the bill pending and open the receipt with the QR.
 * Used by the POS "Belum Lunas" section and by Transactions History.
 */
export default function OpenBillPayModal({ bill, gone = false, bankAccounts = [], paymentGateways = [], cashRoundingUnit = 0, onClose }) {
    const { t } = useTranslation();
    const online = useOnlineStatus();
    const [method, setMethod] = useState("cash");
    const [cashReceived, setCashReceived] = useState("");
    const [bankAccountId, setBankAccountId] = useState(bankAccounts[0]?.id ?? "");
    const [isSubmitting, setIsSubmitting] = useState(false);

    if (!bill) {
        return null;
    }

    const total = Number(bill.amount ?? bill.grand_total ?? 0);
    const rounding = cashAdjustment(total, cashRoundingUnit);
    const due = total + rounding;
    // The cashier collects the rounded due in cash; another method pays the bill total.
    const payable = method === "cash" ? due : total;
    const received = Number(cashReceived || 0);
    const change = Math.max(received - due, 0);

    // REQ-010: what the bill total already includes; the row only names the parts that apply.
    const includedTax = Number(bill.tax_included || 0);
    const addedTax = Math.max(0, Number(bill.tax_total || 0) - includedTax);
    const included = [
        bill.service_charge > 0 && `${t("dine.bill.serviceCharge")} ${formatPrice(bill.service_charge)}`,
        addedTax > 0 && `${t(bill.tax_kind === "pb1" ? "dine.bill.pb1" : "dine.bill.ppn")} ${formatPrice(addedTax)}`,
    ]
        .filter(Boolean)
        .join(" · ");

    const handleSubmit = (event) => {
        event.preventDefault();

        if (method === "cash" && received < due) {
            toast.error("Uang tunai kurang dari total tagihan");
            return;
        }

        setIsSubmitting(true);
        router.post(
            bill.order_id ? route("dine-orders.pay", bill.order_id) : route("transactions.settle", bill.id),
            {
                tenders: [
                    {
                        method,
                        amount: total,
                        cash_received: method === "cash" ? received : null,
                        bank_account_id: method === "bank_transfer" ? bankAccountId : null,
                    },
                ],
            },
            {
                onError: (errors) => toast.error(errors.bill ?? Object.values(errors)[0] ?? "Gagal membayar tagihan"),
                onFinish: () => setIsSubmitting(false),
            }
        );
    };

    return (
        <Modal show onClose={onClose} title={`${t("pos.unpaidBills.pay")} ${bill.label ?? bill.table ?? "Meja"} · ${bill.invoice}${bill.order_name ? ` · ${bill.order_name}` : ""}`} maxWidth="md">
            <form onSubmit={handleSubmit} className="space-y-4">
                {gone && (
                    // The list no longer has this bill (paid or cancelled meanwhile). The server would refuse the payment anyway.
                    <p role="alert" className="rounded-xl border border-danger-200 bg-danger-50 px-4 py-3 text-sm font-medium text-danger-800 dark:border-danger-800/50 dark:bg-danger-950/30 dark:text-danger-200">
                        {t("pos.unpaidBills.billGone")}
                    </p>
                )}

                {bill.awaiting_online && !gone && (
                    // The guest's online charge is still open: taking payment here supersedes it (takeover), so say so before submit.
                    <p role="status" className="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900 dark:border-amber-800/50 dark:bg-amber-950/30 dark:text-amber-200">
                        {t("pos.unpaidBills.takeoverNotice")}
                    </p>
                )}

                <div className="flex items-center justify-between rounded-xl bg-slate-50 px-4 py-3 dark:bg-slate-800">
                    <span className="text-sm text-slate-500 dark:text-slate-400">Total tagihan</span>
                    <span className="text-lg font-bold text-slate-900 dark:text-white">{formatPrice(payable)}</span>
                </div>

                {included && <p className="text-xs text-slate-500 dark:text-slate-400">{t("dine.bill.includes", { amounts: included })}</p>}
                {includedTax > 0 && (
                    <p className="text-xs text-slate-500 dark:text-slate-400">
                        {includedTaxLabel(bill, t)}: {formatPrice(includedTax)}
                    </p>
                )}

                <div>
                    <label htmlFor="open-bill-method" className="mb-1 block text-sm font-medium text-slate-700 dark:text-slate-300">
                        Metode pembayaran
                    </label>
                    <select id="open-bill-method" className={inputClass} value={method} onChange={(e) => setMethod(e.target.value)}>
                        <option value="cash">Tunai</option>
                        {paymentGateways.map((gateway) => (
                            <option key={gateway.value} value={gateway.value}>
                                {gateway.label}
                            </option>
                        ))}
                        {/* QRIS is charged through whichever of Midtrans or Xendit is ready */}
                        {paymentGateways.some((gateway) => ["midtrans", "xendit"].includes(gateway.value)) && (
                            <option value="qris">QRIS</option>
                        )}
                    </select>
                </div>

                {method === "cash" && (
                    <div>
                        <label htmlFor="open-bill-cash" className="mb-1 block text-sm font-medium text-slate-700 dark:text-slate-300">
                            Uang diterima
                        </label>
                        <input
                            id="open-bill-cash"
                            type="number"
                            inputMode="numeric"
                            min="0"
                            className={inputClass}
                            value={cashReceived}
                            onChange={(e) => setCashReceived(e.target.value)}
                        />
                        {rounding !== 0 && (
                            <p className="mt-1 text-sm text-slate-500 dark:text-slate-400">
                                {t("pos.cashRounding.rounding")}: {rounding > 0 ? "+" : ""}
                                {formatPrice(rounding)}
                            </p>
                        )}
                        <p className="mt-1 text-sm text-slate-500 dark:text-slate-400">Kembalian: {formatPrice(change)}</p>
                    </div>
                )}

                {method === "bank_transfer" && (
                    <div>
                        <label htmlFor="open-bill-bank" className="mb-1 block text-sm font-medium text-slate-700 dark:text-slate-300">
                            Rekening tujuan
                        </label>
                        <select id="open-bill-bank" className={inputClass} value={bankAccountId} onChange={(e) => setBankAccountId(e.target.value)}>
                            {bankAccounts.map((bank) => (
                                <option key={bank.id} value={bank.id}>
                                    {bank.bank_name} · {bank.account_number}
                                </option>
                            ))}
                        </select>
                    </div>
                )}

                <div className="flex justify-end gap-2">
                    <button
                        type="button"
                        onClick={onClose}
                        className="h-11 rounded-xl border border-slate-200 px-4 text-sm font-medium text-slate-600 dark:border-slate-700 dark:text-slate-300"
                    >
                        Batal
                    </button>
                    <button
                        type="submit"
                        disabled={isSubmitting || !online || gone}
                        className="h-11 rounded-xl bg-primary-500 px-5 text-sm font-semibold text-white hover:bg-primary-600 disabled:opacity-50"
                    >
                        {t("pos.unpaidBills.pay")}
                    </button>
                </div>
            </form>
        </Modal>
    );
}
