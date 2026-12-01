import { usePage } from "@inertiajs/react";
import { useTranslation } from "react-i18next";

// The sale's queue number on its page (REQ-012 AC-04), or the checkout's warning when none was left to give. Screen
// only: the A4 invoice never carries it; the thermal receipts print QueueNumberSlip.
export default function QueueNumberBadge({ transaction }) {
    const { t } = useTranslation();
    const warning = usePage().props.flash?.queueWarning;

    if (!transaction?.queue_number) {
        return warning ? (
            <p role="status" className="mt-1 rounded-lg bg-warning-100 px-2 py-1 text-sm font-semibold text-warning-800 print:hidden">
                {warning}
            </p>
        ) : null;
    }

    return (
        <p className="mt-1 text-center sm:text-right print:hidden">
            <span className="block text-xs font-medium">{t("receipt.queueNumber")}</span>
            <span className="block text-4xl font-black leading-tight">{transaction.queue_number}</span>
        </p>
    );
}

// The number on a thermal receipt preview: a small label and the number large (REQ-012 AC-04).
export function QueueNumberSlip({ number }) {
    const { t } = useTranslation();

    return number ? (
        <div className="my-1 text-center">
            <p className="text-xs">{t("receipt.queueNumber")}</p>
            <p className="text-4xl font-black leading-tight">{number}</p>
        </div>
    ) : null;
}
