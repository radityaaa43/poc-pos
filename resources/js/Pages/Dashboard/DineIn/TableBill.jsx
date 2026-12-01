import React, { useEffect, useState } from "react";
import DashboardLayout from "@/Layouts/DashboardLayout";
import { Head, router, usePage } from "@inertiajs/react";
import { useTranslation } from "react-i18next";
import axios from "axios";
import toast from "react-hot-toast";
import OpenBillPayModal from "@/Components/POS/OpenBillPayModal";
import TogetherTablesPicker from "@/Components/Dine/TogetherTablesPicker";
import { useOnlineStatus } from "@/Context/OnlineStatusContext";
import { cashAdjustment } from "@/Utils/cashRounding";
import ItemSplitPanel from "@/Components/Dine/ItemSplitPanel";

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

/** A table's unpaid bills, its equal split, and per-part payment (#427); several tables paid together (#430). */
export default function TableBill({ table, tables = [], otherTables = [], selected = [], bills = [], split = null, total = 0, flash = {}, lines = [] }) {
    const { t } = useTranslation();
    const online = useOnlineStatus();
    // REQ-010: a cash part is paid at the outlet's rounded due; the server computes the change the same way.
    const cashRoundingUnit = usePage().props.activeCashierShift?.cash_rounding_unit ?? 0;
    const dueFor = (amount) => amount + cashAdjustment(amount, cashRoundingUnit);
    const [payBill, setPayBill] = useState(null);
    const [parts, setParts] = useState(split?.parts_count ?? 2);
    const [picked] = useState(selected);
    const [preview, setPreview] = useState([]);
    const [previewTotal, setPreviewTotal] = useState(total);
    const [unpaidForm, setUnpaidForm] = useState(null);
    const [cashReceived, setCashReceived] = useState("");
    const [payingPart, setPayingPart] = useState(null);
    const [togetherCash, setTogetherCash] = useState("");
    const [payingTogether, setPayingTogether] = useState(false);
    const [receipt, setReceipt] = useState(flash?.togetherReceipt ?? flash?.partReceipt ?? null);
    const [itemSplit, setItemSplit] = useState(false);

    // The equal-split amounts come from the server (no write); the remainder is already on the last part.
    useEffect(() => {
        if (split || bills.length === 0) return undefined;

        let active = true;
        const params = { parts };
        if (picked.length) params.with = picked;
        axios
            .get(route("dine.table-bill.preview", table.id), { params })
            .then(({ data }) => {
                if (!active) return;
                setPreview(data.parts ?? []);
                setPreviewTotal(data.total ?? 0);
            })
            .catch(() => active && setPreview([]));

        return () => {
            active = false;
        };
    }, [parts, picked, split, bills.length, table.id]);

    const refuse = (errors) => toast.error(Object.values(errors ?? {})[0] ?? t("dine.tableBill.payFailed"));

    const chooseParts = (next) => setParts(Math.min(20, Math.max(2, Number(next) || 2)));

    const createSplit = () => {
        if (!online) {
            toast.error(t("dine.together.offline"));
            return;
        }
        router.post(
            route("dine.table-bill.split", table.id),
            { type: "equal", parts, with: picked },
            { preserveScroll: true, onError: refuse },
        );
    };

    const cancelSplit = () => {
        if (!window.confirm(t("dine.tableBill.confirmCancelSplit"))) return;
        router.delete(route("dine.table-bill.cancel", split.id), { preserveScroll: true, onError: refuse });
    };

    const openPartForm = (position) => {
        if (payingPart !== null) return;
        setCashReceived("");
        setUnpaidForm(position);
    };

    const submitPart = (event) => {
        event.preventDefault();
        if (payingPart !== null) return;

        const part = split?.parts?.find((candidate) => candidate.position === unpaidForm);
        if (!part) return;

        setPayingPart(part.position);
        router.post(
            route("dine.table-bill.pay-part", { split: split.id, part: part.id }),
            { tenders: [{ method: "cash", amount: part.amount, cash_received: Number(cashReceived || 0) }] },
            {
                preserveScroll: true,
                onSuccess: (page) => {
                    setUnpaidForm(null);
                    if (page?.props?.flash?.partReceipt) setReceipt(page.props.flash.partReceipt);
                    if (page?.props?.flash?.success) toast.success(page.props.flash.success);
                },
                onError: refuse,
                onFinish: () => setPayingPart(null),
            },
        );
    };

    const submitTogether = (event) => {
        event.preventDefault();
        if (payingTogether) return;
        if (!online) {
            toast.error(t("dine.together.offline"));
            return;
        }

        setPayingTogether(true);
        router.post(
            route("dine.table-bill.pay-together", table.id),
            {
                with: picked,
                expected_total: total,
                tenders: [{ method: "cash", amount: total, cash_received: Number(togetherCash || 0) }],
            },
            {
                preserveScroll: true,
                onSuccess: (page) => {
                    setTogetherCash("");
                    if (page?.props?.flash?.togetherReceipt) setReceipt(page.props.flash.togetherReceipt);
                    if (page?.props?.flash?.success) toast.success(page.props.flash.success);
                },
                onError: refuse,
                onFinish: () => setPayingTogether(false),
            },
        );
    };

    const canSplit = preview.length === parts && previewTotal >= parts;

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
                                    <th className="px-4 py-2" />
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
                                        <td className="px-4 py-2 text-right">
                                            <button
                                                type="button"
                                                data-testid={`pay-full-${bill.id}`}
                                                onClick={() => setPayBill(bill)}
                                                className="rounded-lg border border-primary-500 px-3 py-1 text-sm font-medium text-primary-700 hover:bg-slate-50 dark:text-primary-300"
                                            >
                                                {t("dine.tableBill.payFull")}
                                            </button>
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

                {tables.length > 1 && (
                    <section className="rounded-lg border border-slate-200 bg-white dark:border-slate-700 dark:bg-slate-900">
                        <h2 className="border-b border-slate-200 px-4 py-3 font-semibold text-slate-700 dark:border-slate-700 dark:text-slate-200">
                            {t("dine.together.perTable")}
                        </h2>
                        <ul className="divide-y divide-slate-100 dark:divide-slate-800">
                            {tables.map((entry) => (
                                <li key={entry.id} className="flex justify-between px-4 py-2 text-sm text-slate-700 dark:text-slate-200">
                                    <span>{entry.name}</span>
                                    <span>{formatCurrency(entry.subtotal)}</span>
                                </li>
                            ))}
                        </ul>
                    </section>
                )}

                {!split && <TogetherTablesPicker table={table} otherTables={otherTables} selected={picked} />}

                {tables.length > 1 && bills.length > 0 && !split && (
                    <section className="rounded-lg border border-slate-200 bg-white dark:border-slate-700 dark:bg-slate-900">
                        <h2 className="border-b border-slate-200 px-4 py-3 font-semibold text-slate-700 dark:border-slate-700 dark:text-slate-200">
                            {t("dine.together.title")}
                        </h2>
                        <form onSubmit={submitTogether} className="flex flex-wrap items-end gap-3 px-4 py-3">
                            <div>
                                <label className="mb-1 block text-sm text-slate-600 dark:text-slate-300" htmlFor="together-cash">
                                    {t("dine.tableBill.cashReceived")}
                                </label>
                                <input
                                    id="together-cash"
                                    type="number"
                                    inputMode="numeric"
                                    min="0"
                                    value={togetherCash}
                                    onChange={(event) => setTogetherCash(event.target.value)}
                                    className="h-10 w-40 rounded-lg border border-slate-200 bg-white px-3 text-sm dark:border-slate-700 dark:bg-slate-900 dark:text-white"
                                />
                            </div>
                            {cashAdjustment(total, cashRoundingUnit) !== 0 && (
                                <span className="text-sm text-slate-500 dark:text-slate-400" role="status">
                                    {t("pos.cashRounding.rounding")} {formatCurrency(cashAdjustment(total, cashRoundingUnit))} · {t("pos.cashRounding.cashDue")} {formatCurrency(dueFor(total))}
                                </span>
                            )}
                            <span className="text-sm text-slate-500 dark:text-slate-400">
                                {t("dine.tableBill.change")}: {formatCurrency(Math.max(Number(togetherCash || 0) - dueFor(total), 0))}
                            </span>
                            <span className="text-sm font-medium text-slate-700 dark:text-slate-200">
                                {t("dine.tableBill.total")}: {formatCurrency(total)}
                            </span>
                            <button
                                type="submit"
                                data-testid="pay-together"
                                disabled={payingTogether}
                                className="ml-auto h-10 rounded-lg bg-primary-600 px-4 text-sm font-semibold text-white hover:bg-primary-700 disabled:cursor-not-allowed disabled:opacity-60"
                            >
                                {t("dine.together.pay")}
                            </button>
                        </form>
                    </section>
                )}

                {!split && bills.length > 0 && (
                    <section className="rounded-lg border border-slate-200 bg-white dark:border-slate-700 dark:bg-slate-900">
                        <h2 className="border-b border-slate-200 px-4 py-3 font-semibold text-slate-700 dark:border-slate-700 dark:text-slate-200">
                            {t("dine.tableBill.equalSplit")}
                        </h2>

                        <div className="flex flex-wrap items-center gap-3 px-4 py-3">
                            <label className="text-sm text-slate-600 dark:text-slate-300" htmlFor="split-parts">
                                {t("dine.tableBill.partsCount")}
                            </label>
                            <div className="flex items-center gap-1">
                                <button
                                    type="button"
                                    onClick={() => chooseParts(parts - 1)}
                                    className="h-8 w-8 rounded-lg border border-slate-200 text-slate-600 dark:border-slate-700 dark:text-slate-300"
                                >
                                    −
                                </button>
                                <input
                                    id="split-parts"
                                    type="number"
                                    min="2"
                                    max="20"
                                    value={parts}
                                    onChange={(event) => chooseParts(event.target.value)}
                                    className="h-8 w-16 rounded-lg border border-slate-200 bg-white text-center text-sm dark:border-slate-700 dark:bg-slate-800 dark:text-white"
                                />
                                <button
                                    type="button"
                                    onClick={() => chooseParts(parts + 1)}
                                    className="h-8 w-8 rounded-lg border border-slate-200 text-slate-600 dark:border-slate-700 dark:text-slate-300"
                                >
                                    +
                                </button>
                            </div>

                            <button
                                type="button"
                                data-testid="open-item-split"
                                onClick={() => setItemSplit(true)}
                                disabled={lines.length === 0}
                                className="ml-auto rounded-lg border border-primary-500 px-4 py-2 text-sm font-semibold text-primary-700 hover:bg-slate-50 disabled:cursor-not-allowed disabled:opacity-60 dark:text-primary-300"
                            >
                                {t("dine.tableBill.itemSplit.title")}
                            </button>
                            <button
                                type="button"
                                data-testid="create-split"
                                onClick={createSplit}
                                disabled={!canSplit}
                                className="rounded-lg bg-primary-600 px-4 py-2 text-sm font-semibold text-white hover:bg-primary-700 disabled:cursor-not-allowed disabled:opacity-60"
                            >
                                {t("dine.tableBill.equalSplit")}
                            </button>
                        </div>

                        <div className="border-t border-slate-100 px-4 py-3 dark:border-slate-800">
                            <p className="mb-2 text-sm font-medium text-slate-600 dark:text-slate-300">
                                {t("dine.tableBill.preview")}
                            </p>
                            <ul className="space-y-1 text-sm">
                                {preview.map((amount, index) => (
                                    <li key={index} className="flex justify-between text-slate-700 dark:text-slate-200">
                                        <span>{t("dine.tableBill.part", { number: index + 1 })}</span>
                                        <span>{formatCurrency(amount)}</span>
                                    </li>
                                ))}
                            </ul>
                        </div>
                    </section>
                )}

                {split && (
                    <section className="rounded-lg border border-slate-200 bg-white dark:border-slate-700 dark:bg-slate-900">
                        <div className="flex items-center justify-between border-b border-slate-200 px-4 py-3 dark:border-slate-700">
                            <h2 className="font-semibold text-slate-700 dark:text-slate-200">
                                {t("dine.tableBill.split")} · {split.parts_count} {t("dine.tableBill.parts")}
                            </h2>
                            <button
                                type="button"
                                data-testid="cancel-split"
                                onClick={cancelSplit}
                                className="rounded-lg border border-rose-300 px-3 py-1 text-sm font-medium text-rose-700 hover:bg-rose-50 dark:border-rose-800 dark:text-rose-300"
                            >
                                {t("dine.tableBill.cancelSplit")}
                            </button>
                        </div>

                        <ul className="divide-y divide-slate-100 dark:divide-slate-800">
                            {split.parts.map((part) => (
                                <li key={part.position} className="px-4 py-2 text-sm">
                                    <div className="flex items-center justify-between">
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
                                            {part.status === "unpaid" && (
                                                <button
                                                    type="button"
                                                    data-testid={`pay-part-open-${part.position}`}
                                                    onClick={() => openPartForm(part.position)}
                                                    disabled={payingPart !== null}
                                                    className="rounded-lg bg-primary-600 px-3 py-1 text-sm font-semibold text-white hover:bg-primary-700 disabled:cursor-not-allowed disabled:opacity-60"
                                                >
                                                    {t("dine.tableBill.pay")}
                                                </button>
                                            )}
                                        </span>
                                    </div>

                                    {unpaidForm === part.position && (
                                        <form onSubmit={submitPart} className="mt-2 flex flex-wrap items-end gap-3 rounded-lg bg-slate-50 p-3 dark:bg-slate-800">
                                            <div>
                                                <label className="mb-1 block text-sm text-slate-600 dark:text-slate-300" htmlFor={`cash-${part.position}`}>
                                                    {t("dine.tableBill.cashReceived")}
                                                </label>
                                                <input
                                                    id={`cash-${part.position}`}
                                                    type="number"
                                                    inputMode="numeric"
                                                    min="0"
                                                    value={cashReceived}
                                                    onChange={(event) => setCashReceived(event.target.value)}
                                                    className="h-10 w-40 rounded-lg border border-slate-200 bg-white px-3 text-sm dark:border-slate-700 dark:bg-slate-900 dark:text-white"
                                                />
                                            </div>
                                            {cashAdjustment(part.amount, cashRoundingUnit) !== 0 && (
                                                <span className="text-sm text-slate-500 dark:text-slate-400" role="status">
                                                    {t("pos.cashRounding.rounding")} {formatCurrency(cashAdjustment(part.amount, cashRoundingUnit))} · {t("pos.cashRounding.cashDue")} {formatCurrency(dueFor(part.amount))}
                                                </span>
                                            )}
                                            <span className="text-sm text-slate-500 dark:text-slate-400">
                                                {t("dine.tableBill.change")}: {formatCurrency(Math.max(Number(cashReceived || 0) - dueFor(part.amount), 0))}
                                            </span>
                                            <div className="ml-auto flex gap-2">
                                                <button
                                                    type="button"
                                                    onClick={() => setUnpaidForm(null)}
                                                    className="h-10 rounded-lg border border-slate-200 px-3 text-sm font-medium text-slate-600 dark:border-slate-700 dark:text-slate-300"
                                                >
                                                    {t("dine.tableBill.cancel")}
                                                </button>
                                                <button
                                                    type="submit"
                                                    data-testid={`pay-part-submit-${part.position}`}
                                                    disabled={payingPart === part.position}
                                                    className="h-10 rounded-lg bg-primary-600 px-4 text-sm font-semibold text-white hover:bg-primary-700 disabled:cursor-not-allowed disabled:opacity-60"
                                                >
                                                    {t("dine.tableBill.pay")}
                                                </button>
                                            </div>
                                        </form>
                                    )}
                                </li>
                            ))}
                        </ul>
                    </section>
                )}

                {receipt && (
                    <section className="rounded-lg border border-slate-200 bg-white dark:border-slate-700 dark:bg-slate-900">
                        <h2 className="border-b border-slate-200 px-4 py-3 font-semibold text-slate-700 dark:border-slate-700 dark:text-slate-200">
                            {t("dine.tableBill.receipt")}
                        </h2>
                        <pre data-testid="part-receipt" className="overflow-x-auto px-4 py-3 text-xs text-slate-700 dark:text-slate-200">
                            {receipt}
                        </pre>
                        <div className="flex justify-end gap-2 border-t border-slate-100 px-4 py-3 dark:border-slate-800">
                            <button
                                type="button"
                                onClick={() => window.print()}
                                className="rounded-lg border border-slate-200 px-3 py-1 text-sm font-medium text-slate-600 dark:border-slate-700 dark:text-slate-300"
                            >
                                {t("dine.tableBill.print")}
                            </button>
                            <button
                                type="button"
                                onClick={() => setReceipt(null)}
                                className="rounded-lg border border-slate-200 px-3 py-1 text-sm font-medium text-slate-600 dark:border-slate-700 dark:text-slate-300"
                            >
                                {t("dine.tableBill.close")}
                            </button>
                        </div>
                    </section>
                )}
            </div>

            {itemSplit && (
                <div className="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto bg-slate-900/50 p-4" role="dialog" aria-modal="true" aria-label={t("dine.tableBill.itemSplit.title")}>
                    <div className="mt-10 w-full max-w-2xl rounded-xl bg-white shadow-xl dark:bg-slate-900">
                        <ItemSplitPanel table={table} lines={lines} onClose={() => setItemSplit(false)} />
                    </div>
                </div>
            )}

            {payBill && (
                <OpenBillPayModal
                    bill={{
                        id: payBill.id,
                        order_id: payBill.order_id,
                        invoice: payBill.invoice,
                        amount: payBill.owed,
                        label: table.name,
                    }}
                    bankAccounts={[]}
                    paymentGateways={[]}
                    onClose={() => setPayBill(null)}
                />
            )}
        </>
    );
}

TableBill.layout = (page) => <DashboardLayout children={page} />;
