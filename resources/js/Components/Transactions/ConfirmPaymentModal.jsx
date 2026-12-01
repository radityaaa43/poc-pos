import React, { useEffect, useRef, useState } from "react";
import { router, usePage } from "@inertiajs/react";
import { useTranslation } from "react-i18next";
import toast from "react-hot-toast";
import { IconAlertCircle, IconBuildingBank, IconCheck } from "@tabler/icons-react";

// Confirm a pending bank transfer: the cashier records what the bank shows (Jumlah diterima), prefilled with what
// the sale still owes, or rejects the transfer with a reason (#599). Its own component so the history page does not
// grow (#507).
export default function ConfirmPaymentModal({ transaction, onClose }) {
    const { t } = useTranslation();
    const errors = usePage().props.errors ?? {};
    const [isConfirming, setIsConfirming] = useState(false);
    const [receivedAmount, setReceivedAmount] = useState(String(transaction.transfer_due ?? transaction.amount_due ?? transaction.grand_total ?? ""));

    const [showReject, setShowReject] = useState(false);
    const [reason, setReason] = useState("");
    const reasonField = useRef(null);
    const rejectError = errors.reason ?? errors.payment;

    // A pay-now single transfer takes a short receipt as a part payment (#646). The server decides; this only warns.
    // After a return a single transfer is short only below what is still owed, the reduced amount_due (#647).
    const single = transaction.payment_method === "bank_transfer";
    const due = single ? (transaction.amount_due ?? transaction.transfer_due) : transaction.transfer_due;
    const shortBy = Number(due) - Number(receivedAmount);
    const showShortHint =
        (single || transaction.payment_method === "split") &&
        transaction.payment_status !== "pending_approval" &&
        !transaction.is_pay_later &&
        !transaction.dine_order &&
        Number(receivedAmount) > 0 &&
        shortBy > 0;
    const describedBy = [showShortHint && "received_amount_short", errors.received_amount && "received_amount_error"]
        .filter(Boolean)
        .join(" ");

    useEffect(() => {
        if (showReject) reasonField.current?.focus();
    }, [showReject]);

    const rejectTransfer = () => {
        setIsConfirming(true);
        router.patch(
            route("transactions.reject-transfer", transaction.id),
            { reason },
            {
                // A password step-up also lands here, without a success message: only the server's own is shown.
                onSuccess: (page) => {
                    const flash = page?.props?.flash;
                    if (flash?.success) toast.success(flash.success, { duration: 8000 });
                    else if (flash?.error) toast.error(flash.error);
                    onClose();
                    setIsConfirming(false);
                },
                onError: () => setIsConfirming(false),
            }
        );
    };

    const formatCurrency = (value = 0) =>
        new Intl.NumberFormat("id-ID", { style: "currency", currency: "IDR", minimumFractionDigits: 0 }).format(value);

    return (
        <div className="fixed inset-0 z-50 flex items-center justify-center p-4 print:hidden">
            {/* Backdrop */}
            <div
                className="absolute inset-0 bg-black/50 backdrop-blur-sm"
                onClick={() =>
                    !isConfirming &&
                    onClose()
                }
            />

            {/* Modal */}
            <div
                role="dialog"
                aria-modal="true"
                aria-labelledby="confirm-payment-title"
                className="relative bg-white dark:bg-slate-900 rounded-2xl shadow-2xl w-full max-w-md overflow-hidden animate-in fade-in zoom-in duration-200"
            >
                {/* Header */}
                <div className="bg-gradient-to-r from-primary-500 to-primary-600 px-6 py-5 text-white">
                    <div className="flex items-center gap-3">
                        <div className="w-12 h-12 rounded-full bg-white/20 flex items-center justify-center">
                            <IconBuildingBank size={24} />
                        </div>
                        <div>
                            <h3 id="confirm-payment-title" className="text-lg font-bold">
                                Konfirmasi Pembayaran
                            </h3>
                            <p className="text-sm opacity-90">
                                Transfer Bank
                            </p>
                        </div>
                    </div>
                </div>

                {/* Content */}
                <div className="p-6 space-y-4">
                    {/* Invoice Info */}
                    <div className="bg-slate-50 dark:bg-slate-800 rounded-xl p-4">
                        <div className="flex justify-between items-center mb-2">
                            <span className="text-sm text-slate-500 dark:text-slate-400">
                                Invoice
                            </span>
                            <span className="text-sm font-bold text-slate-900 dark:text-white">
                                {transaction.invoice}
                            </span>
                        </div>
                        <div className="flex justify-between items-center mb-2">
                            <span className="text-sm text-slate-500 dark:text-slate-400">
                                Pelanggan
                            </span>
                            <span className="text-sm font-medium text-slate-700 dark:text-slate-300">
                                {transaction.customer
                                    ?.name ?? "Umum"}
                            </span>
                        </div>
                        <div className="flex justify-between items-center">
                            <span className="text-sm text-slate-500 dark:text-slate-400">
                                {transaction.amount_due != null ? "Sisa tagihan" : "Total"}
                            </span>
                            <span className="text-lg font-bold text-primary-600 dark:text-primary-400">
                                {formatCurrency(
                                    transaction.amount_due ??
                                        transaction.grand_total ?? 0
                                )}
                            </span>
                        </div>
                    </div>

                    {/* Amount received: what the bank shows, prefilled with the amount due (#507). */}
                    <div>
                        <label htmlFor="received_amount" className="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-1">
                            {t("transactions.receivedAmount")}
                        </label>
                        <input
                            id="received_amount"
                            type="number"
                            min="0"
                            inputMode="numeric"
                            value={receivedAmount}
                            onChange={(e) => setReceivedAmount(e.target.value)}
                            aria-invalid={errors.received_amount ? "true" : undefined}
                            aria-describedby={describedBy || undefined}
                            className="w-full rounded-xl border border-slate-300 dark:border-slate-600 bg-white dark:bg-slate-800 px-4 py-2 text-slate-900 dark:text-white"
                        />
                        {showShortHint && (
                            <p id="received_amount_short" role="status" className="mt-1 text-sm text-warning-800 dark:text-warning-300">
                                {t("transactions.receivedShort", { amount: new Intl.NumberFormat("id-ID").format(shortBy) })}
                            </p>
                        )}
                        {errors.received_amount && (
                            <p id="received_amount_error" role="alert" className="mt-1 text-sm text-danger-600 dark:text-danger-400">
                                {errors.received_amount}
                            </p>
                        )}
                    </div>

                    {/* Confirmation Message */}
                    <div className="flex items-start gap-3 p-4 bg-warning-50 dark:bg-warning-900/20 rounded-xl border border-warning-200 dark:border-warning-800">
                        <IconAlertCircle
                            size={20}
                            className="text-warning-600 dark:text-warning-400 flex-shrink-0 mt-0.5"
                        />
                        <p className="text-sm text-warning-800 dark:text-warning-300">
                            Pastikan dana sudah diterima sebelum
                            mengkonfirmasi pembayaran ini. Tindakan ini
                            tidak dapat dibatalkan.
                        </p>
                    </div>

                    {/* Nothing arrived: reject the transfer, so the sale can be paid another way (#599). */}
                    <div>
                        <button
                            type="button"
                            aria-expanded={showReject}
                            onClick={() => setShowReject((open) => !open)}
                            disabled={isConfirming}
                            className="text-sm font-medium text-danger-600 dark:text-danger-400 underline disabled:opacity-50"
                        >
                            {t("transactions.rejectTransfer")}
                        </button>
                        {showReject && (
                            <div className="mt-3 space-y-2">
                                <label htmlFor="reject_reason" className="block text-sm font-medium text-slate-700 dark:text-slate-300">
                                    {t("transactions.rejectReason")}
                                </label>
                                <textarea
                                    id="reject_reason"
                                    ref={reasonField}
                                    rows={2}
                                    maxLength={255}
                                    value={reason}
                                    onChange={(e) => setReason(e.target.value)}
                                    aria-invalid={rejectError ? "true" : undefined}
                                    aria-describedby={rejectError ? "reject_reason_error" : undefined}
                                    className="w-full rounded-xl border border-slate-300 dark:border-slate-600 bg-white dark:bg-slate-800 px-4 py-2 text-slate-900 dark:text-white"
                                />
                                {rejectError && (
                                    <p id="reject_reason_error" role="alert" className="text-sm text-danger-600 dark:text-danger-400">
                                        {rejectError}
                                    </p>
                                )}
                                <button
                                    type="button"
                                    onClick={rejectTransfer}
                                    disabled={isConfirming}
                                    className="w-full px-4 py-2 rounded-xl bg-danger-500 hover:bg-danger-600 text-white font-medium transition-colors disabled:opacity-50"
                                >
                                    {t("transactions.confirmRejection")}
                                </button>
                            </div>
                        )}
                    </div>
                </div>

                {/* Actions */}
                <div className="px-6 pb-6 flex gap-3">
                    <button
                        onClick={onClose}
                        disabled={isConfirming}
                        className="flex-1 px-4 py-3 rounded-xl border border-slate-200 dark:border-slate-700 text-slate-700 dark:text-slate-300 font-medium hover:bg-slate-50 dark:hover:bg-slate-800 transition-colors disabled:opacity-50"
                    >
                        Batal
                    </button>
                    <button
                        onClick={() => {
                            setIsConfirming(true);
                            router.patch(
                                route(
                                    "transactions.confirm-payment",
                                    transaction.id
                                ),
                                { received_amount: receivedAmount === "" ? undefined : Number(receivedAmount) },
                                {
                                    // Only a part payment is announced: a full one shows as Lunas.
                                    onSuccess: (page) => {
                                        const flash = page?.props?.flash;
                                        if (showShortHint && flash?.success) toast.success(flash.success, { duration: 8000 });
                                        onClose();
                                        setIsConfirming(false);
                                    },
                                    onError: () => {
                                        setIsConfirming(false);
                                    },
                                }
                            );
                        }}
                        disabled={isConfirming}
                        className="flex-1 px-4 py-3 rounded-xl bg-success-500 hover:bg-success-600 text-white font-medium transition-colors disabled:opacity-50 flex items-center justify-center gap-2"
                    >
                        {isConfirming ? (
                            <>
                                <svg
                                    className="animate-spin h-4 w-4"
                                    viewBox="0 0 24 24"
                                >
                                    <circle
                                        className="opacity-25"
                                        cx="12"
                                        cy="12"
                                        r="10"
                                        stroke="currentColor"
                                        strokeWidth="4"
                                        fill="none"
                                    />
                                    <path
                                        className="opacity-75"
                                        fill="currentColor"
                                        d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"
                                    />
                                </svg>
                                Memproses...
                            </>
                        ) : (
                            <>
                                <IconCheck size={18} />
                                Konfirmasi Lunas
                            </>
                        )}
                    </button>
                </div>
            </div>
        </div>
    );
}