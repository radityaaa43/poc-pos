import React, { useEffect, useRef, useState } from "react";
import DashboardLayout from "@/Layouts/DashboardLayout";
import { Head, router, usePage, usePoll } from "@inertiajs/react";
import { useTranslation } from "react-i18next";
import axios from "axios";
import toast from "react-hot-toast";
import OpenBillPayModal from "@/Components/POS/OpenBillPayModal";
import TogetherTablesPicker from "@/Components/Dine/TogetherTablesPicker";
import { useOnlineStatus } from "@/Context/OnlineStatusContext";
import { cashAdjustment } from "@/Utils/cashRounding";
import ItemSplitPanel from "@/Components/Dine/ItemSplitPanel";
import LateRefundBadge from "@/Pages/Dashboard/Transactions/LateRefundBadge";
import { useAuthorization } from "@/Utils/authorization";
import useConfirm from "@/Components/Dashboard/ConfirmDialog";

const formatCurrency = (value = 0) =>
    new Intl.NumberFormat("id-ID", {
        style: "currency",
        currency: "IDR",
        minimumFractionDigits: 0,
    }).format(value);

const SOURCE_LABELS = { qr: "sourceQr", pos: "sourcePos" };

/** mm:ss left until the gateway closes a charge. */
function Countdown({ until }) {
    const { t } = useTranslation();
    const [now, setNow] = useState(() => Date.now());

    useEffect(() => {
        const timer = setInterval(() => setNow(Date.now()), 1000);
        return () => clearInterval(timer);
    }, []);

    const left = Math.max(0, Math.floor((new Date(until).getTime() - now) / 1000));
    const time = `${String(Math.floor(left / 60)).padStart(2, "0")}:${String(left % 60).padStart(2, "0")}`;

    return <p className="text-sm text-slate-500 dark:text-slate-400">{t("dine.tableBill.gateway.expiresIn", { time })}</p>;
}

const PART_STATUS = {
    unpaid: "partUnpaid",
    paid: "partPaid",
    cancelled: "partCancelled",
};

/** A table's unpaid bills, its equal split, per-part payment (#427; #429 gateway/transfer) and tables paid together (#430). */
export default function TableBill({ table, tables = [], otherTables = [], selected = [], bills = [], split = null, total = 0, flash = {}, lines = [], gateways = {}, bankAccounts = [], togetherTransfers = [] }) {
    const [confirm, confirmDialog] = useConfirm();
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
    const [payMethod, setPayMethod] = useState("cash");
    const [bankAccount, setBankAccount] = useState("");
    const [payingPart, setPayingPart] = useState(null);
    const [togetherCash, setTogetherCash] = useState("");
    const [togetherMethod, setTogetherMethod] = useState("cash");
    const [togetherBank, setTogetherBank] = useState("");
    const [payingTogether, setPayingTogether] = useState(false);
    const [receipt, setReceipt] = useState(flash?.togetherReceipt ?? flash?.partReceipt ?? null);
    const [itemSplit, setItemSplit] = useState(false);
    const { can } = useAuthorization();
    // #663: a waiting pay-together transfer holds its bills; the server refuses every other way to pay them.
    const heldBills = new Set(togetherTransfers.flatMap((transfer) => transfer.bill_ids));

    // A live gateway charge (QRIS QR / hosted page) or a waiting transfer: poll the split so the page follows it.
    const hasLiveCharge = Boolean(split?.parts?.some((part) => part.charge?.state === "pending"));
    // autoStart is read once at mount, and a charge usually starts later: start and stop by hand.
    const { start, stop } = usePoll(4000, { only: ["split", "bills", "total"] }, { autoStart: false });
    useEffect(() => {
        if (hasLiveCharge) start();
        else stop();
        // usePoll hands out new functions each render: depending on them would restart the interval every time.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [hasLiveCharge]);

    // A part that was waiting and is now paid arrived by webhook or confirm: say so.
    const waiting = useRef([]);
    useEffect(() => {
        if (split?.parts?.some((part) => part.status === "paid" && waiting.current.includes(part.id))) {
            toast.success(t("dine.tableBill.gateway.received"));
        }
        waiting.current = split?.parts?.filter((part) => part.charge?.state === "pending").map((part) => part.id) ?? [];
    }, [split, t]);

    const methodLabel = (method) => t(`dine.tableBill.gateway.${method}`);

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

    const cancelSplit = async () => {
        const confirmed = await confirm({
            title: t("dine.tableBill.confirmCancelSplit"),
            confirmText: t("dine.tableBill.cancelSplit"),
            cancelText: t("common.buttons.back"),
            danger: true,
        });
        if (!confirmed) return;
        router.delete(route("dine.table-bill.cancel", split.id), { preserveScroll: true, onError: refuse });
    };

    const openPartForm = (position) => {
        if (payingPart !== null) return;
        setCashReceived("");
        setPayMethod("cash");
        setBankAccount("");
        setUnpaidForm(position);
    };

    const partTender = (part) => {
        if (payMethod === "cash") {
            return { method: "cash", amount: part.amount, cash_received: Number(cashReceived || 0) };
        }
        if (payMethod === "bank_transfer") {
            return { method: "bank_transfer", amount: part.amount, bank_account_id: Number(bankAccount || 0) };
        }

        return { method: payMethod, amount: part.amount };
    };

    const submitPart = (event) => {
        event.preventDefault();
        if (payingPart !== null) return;

        const part = split?.parts?.find((candidate) => candidate.position === unpaidForm);
        if (!part) return;
        if (payMethod === "bank_transfer" && !bankAccount) {
            toast.error(t("dine.tableBill.gateway.chooseBank"));
            return;
        }

        setPayingPart(part.position);
        router.post(
            route("dine.table-bill.pay-part", { split: split.id, part: part.id }),
            { tenders: [partTender(part)] },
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

    const confirmTransfer = (part) => {
        router.post(route("dine.table-bill.confirm-transfer", { split: split.id, part: part.id }), {}, {
            preserveScroll: true,
            onSuccess: (page) => {
                if (page?.props?.flash?.partReceipt) setReceipt(page.props.flash.partReceipt);
                if (page?.props?.flash?.success) toast.success(page.props.flash.success);
            },
            onError: refuse,
        });
    };

    const cancelTransfer = (part) => {
        router.post(route("dine.table-bill.cancel-transfer", { split: split.id, part: part.id }), {}, {
            preserveScroll: true,
            onSuccess: (page) => {
                if (page?.props?.flash?.success) toast.success(page.props.flash.success);
            },
            onError: refuse,
        });
    };

    // action: "confirm-together" or "cancel-together".
    const decideTogether = (action, transfer) => {
        router.post(route(`dine.table-bill.${action}`, transfer.id), {}, {
            preserveScroll: true,
            onSuccess: (page) => {
                if (page?.props?.flash?.togetherReceipt) setReceipt(page.props.flash.togetherReceipt);
                if (page?.props?.flash?.success) toast.success(page.props.flash.success);
            },
            onError: refuse,
        });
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
                tenders: [
                    togetherMethod === "cash"
                        ? { method: "cash", amount: total, cash_received: Number(togetherCash || 0) }
                        : { method: togetherMethod, amount: total, bank_account_id: togetherBank || null },
                ],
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

            <div className="space-y-6 p-4 tabular-nums sm:p-6">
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
                            <thead className="text-left text-slate-500 max-sm:sr-only dark:text-slate-400">
                                <tr>
                                    <th className="px-4 py-2">{t("dine.tableBill.order")}</th>
                                    <th className="px-4 py-2">{t("dine.tableBill.source")}</th>
                                    <th className="px-4 py-2 text-right">{t("dine.tableBill.owed")}</th>
                                    <th className="px-4 py-2" />
                                </tr>
                            </thead>
                            <tbody>
                                {bills.map((bill) => (
                                    <tr key={bill.id} className="border-t border-slate-100 max-sm:flex max-sm:flex-wrap max-sm:items-center dark:border-slate-800">
                                        <td className="px-4 py-2 text-slate-700 max-sm:basis-full max-sm:break-all dark:text-slate-200">{bill.invoice}</td>
                                        <td className="px-4 py-2 text-slate-500 dark:text-slate-400">
                                            {SOURCE_LABELS[bill.source] ? t(`dine.tableBill.${SOURCE_LABELS[bill.source]}`) : bill.source}
                                        </td>
                                        <td className="px-4 py-2 text-right text-slate-800 dark:text-slate-100">
                                            {formatCurrency(bill.owed)}
                                        </td>
                                        <td className="px-4 py-2 text-right max-sm:ml-auto">
                                            {!heldBills.has(bill.id) && (
                                                <button
                                                    type="button"
                                                    data-testid={`pay-full-${bill.id}`}
                                                    onClick={() => setPayBill(bill)}
                                                    className="rounded-lg border border-primary-500 px-3 py-1 text-sm font-medium text-primary-700 hover:bg-slate-50 dark:text-primary-300"
                                                >
                                                    {t("dine.tableBill.payFull")}
                                                </button>
                                            )}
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

                {togetherTransfers.map((transfer) => (
                    <section
                        key={transfer.id}
                        data-testid="together-transfer"
                        className="space-y-2 rounded-lg border border-amber-300 bg-white px-4 py-3 dark:border-amber-700 dark:bg-slate-900"
                    >
                        <h2 className="font-semibold text-slate-700 dark:text-slate-200">
                            {transfer.tables.join(", ")} · {formatCurrency(transfer.amount)}
                        </h2>
                        <p className="text-sm text-slate-600 dark:text-slate-300">{t("dine.tableBill.gateway.waitingTransfer")}</p>
                        {can("transactions-confirm-payment") && (
                            <>
                                <p className="text-sm text-slate-500 dark:text-slate-400">
                                    {t("dine.tableBill.gateway.fullAmountOnly", { amount: formatCurrency(transfer.amount) })}
                                </p>
                                <div className="flex flex-wrap gap-3">
                                    <button
                                        type="button"
                                        data-testid="confirm-together"
                                        onClick={() => decideTogether("confirm-together", transfer)}
                                        className="rounded-lg bg-emerald-600 px-3 py-1 text-sm font-semibold text-white hover:bg-emerald-700"
                                    >
                                        {t("dine.tableBill.gateway.confirmTransfer")}
                                    </button>
                                    <button
                                        type="button"
                                        data-testid="cancel-together"
                                        onClick={() => decideTogether("cancel-together", transfer)}
                                        className="rounded-lg border border-rose-300 px-3 py-1 text-sm font-medium text-rose-700 hover:bg-rose-50 dark:border-rose-800 dark:text-rose-300"
                                    >
                                        {t("dine.tableBill.gateway.cancelTransfer")}
                                    </button>
                                </div>
                            </>
                        )}
                    </section>
                ))}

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

                {tables.length > 1 && bills.length > 0 && !split && heldBills.size === 0 && (
                    <section className="rounded-lg border border-slate-200 bg-white dark:border-slate-700 dark:bg-slate-900">
                        <h2 className="border-b border-slate-200 px-4 py-3 font-semibold text-slate-700 dark:border-slate-700 dark:text-slate-200">
                            {t("dine.together.title")}
                        </h2>
                        <form onSubmit={submitTogether} className="flex flex-wrap items-end gap-3 px-4 py-3">
                            <div>
                                <label className="mb-1 block text-sm text-slate-600 dark:text-slate-300" htmlFor="together-method">
                                    {t("dine.tableBill.gateway.method")}
                                </label>
                                <select
                                    id="together-method"
                                    value={togetherMethod}
                                    onChange={(event) => setTogetherMethod(event.target.value)}
                                    className="h-10 max-w-full rounded-lg border border-slate-200 bg-white px-3 text-sm dark:border-slate-700 dark:bg-slate-900 dark:text-white"
                                >
                                    <option value="cash">{t("dine.tableBill.gateway.cash")}</option>
                                    {bankAccounts.length > 0 && <option value="bank_transfer">{t("dine.tableBill.gateway.bank_transfer")}</option>}
                                </select>
                            </div>
                            {togetherMethod === "bank_transfer" ? (
                                <div>
                                    <label className="mb-1 block text-sm text-slate-600 dark:text-slate-300" htmlFor="together-bank">
                                        {t("dine.tableBill.gateway.bankAccount")}
                                    </label>
                                    <select
                                        id="together-bank"
                                        value={togetherBank}
                                        onChange={(event) => setTogetherBank(event.target.value)}
                                        className="h-10 max-w-full rounded-lg border border-slate-200 bg-white px-3 text-sm dark:border-slate-700 dark:bg-slate-900 dark:text-white"
                                    >
                                        <option value="">—</option>
                                        {bankAccounts.map((account) => (
                                            <option key={account.id} value={account.id}>
                                                {account.bank_name} · {account.account_number}
                                            </option>
                                        ))}
                                    </select>
                                </div>
                            ) : (
                                <>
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
                                </>
                            )}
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

                {!split && bills.length > 0 && heldBills.size === 0 && (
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
                            {split.status !== "completed" && (
                                <button
                                    type="button"
                                    data-testid="cancel-split"
                                    onClick={cancelSplit}
                                    disabled={hasLiveCharge}
                                    aria-describedby={hasLiveCharge ? "split-held" : undefined}
                                    className="rounded-lg border border-rose-300 px-3 py-1 text-sm font-medium text-rose-700 hover:bg-rose-50 disabled:cursor-not-allowed disabled:opacity-60 dark:border-rose-800 dark:text-rose-300"
                                >
                                    {t("dine.tableBill.cancelSplit")}
                                </button>
                            )}
                        </div>
                        {hasLiveCharge && (
                            <p id="split-held" className="px-4 py-2 text-sm text-amber-700 dark:text-amber-300">
                                {t("dine.tableBill.gateway.held")}
                            </p>
                        )}

                        <ul className="divide-y divide-slate-100 dark:divide-slate-800">
                            {split.parts.map((part) => (
                                <li key={part.position} className="px-4 py-2 text-sm">
                                    <div className="flex flex-wrap items-center justify-between gap-2">
                                        <span className="text-slate-700 dark:text-slate-200">
                                            {t("dine.tableBill.part", { number: part.position })}
                                        </span>
                                        <span className="ml-auto flex flex-wrap items-center justify-end gap-x-4 gap-y-2">
                                            <span className="text-slate-500 dark:text-slate-400">
                                                {t(`dine.tableBill.${PART_STATUS[part.status]}`)}
                                            </span>
                                            <LateRefundBadge transaction={{ late_superseded_payment_at: part.refund_flagged_at }} />
                                            <span className="font-medium text-slate-800 dark:text-slate-100">
                                                {formatCurrency(part.amount)}
                                            </span>
                                            {part.status === "unpaid" && part.charge?.state !== "pending" && (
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
                                            {part.status === "paid" && part.receipt && (
                                                <button
                                                    type="button"
                                                    data-testid={`print-receipt-${part.position}`}
                                                    onClick={() => setReceipt(part.receipt)}
                                                    className="rounded-lg border border-slate-200 px-3 py-1 text-sm font-medium text-slate-600 dark:border-slate-700 dark:text-slate-300"
                                                >
                                                    {t("dine.tableBill.printReceipt")}
                                                </button>
                                            )}
                                        </span>
                                    </div>

                                    {part.charge?.state === "pending" && (
                                        <div className="mt-2 rounded-lg bg-slate-50 p-3 dark:bg-slate-800">
                                            {part.charge.transfer ? (
                                                <div className="flex flex-wrap items-center gap-3">
                                                    <span className="text-sm text-slate-600 dark:text-slate-300">{t("dine.tableBill.gateway.waitingTransfer")}</span>
                                                    <p className="basis-full text-sm text-slate-500 dark:text-slate-400">
                                                        {t("dine.tableBill.gateway.fullAmountOnly", { amount: formatCurrency(part.amount) })}
                                                    </p>
                                                    <button
                                                        type="button"
                                                        data-testid={`confirm-transfer-${part.position}`}
                                                        onClick={() => confirmTransfer(part)}
                                                        className="rounded-lg bg-emerald-600 px-3 py-1 text-sm font-semibold text-white hover:bg-emerald-700"
                                                    >
                                                        {t("dine.tableBill.gateway.confirmTransfer")}
                                                    </button>
                                                    <button
                                                        type="button"
                                                        data-testid={`cancel-transfer-${part.position}`}
                                                        onClick={() => cancelTransfer(part)}
                                                        className="rounded-lg border border-rose-300 px-3 py-1 text-sm font-medium text-rose-700 hover:bg-rose-50 dark:border-rose-800 dark:text-rose-300"
                                                    >
                                                        {t("dine.tableBill.gateway.cancelTransfer")}
                                                    </button>
                                                </div>
                                            ) : (
                                                <div className="space-y-2 text-center">
                                                    <p className="text-sm font-medium text-slate-700 dark:text-slate-200">
                                                        {t("dine.tableBill.gateway.waiting")} · {methodLabel(part.charge.method)} · {formatCurrency(part.amount)}
                                                    </p>
                                                    {part.charge.expires_at && <Countdown until={part.charge.expires_at} />}
                                                    {part.charge.qr && (
                                                        <p className="text-sm text-slate-600 dark:text-slate-300">{t("dine.tableBill.gateway.scan")}</p>
                                                    )}
                                                    {part.charge.qr && (
                                                        <img src={part.charge.qr} alt="QRIS" data-testid={`part-qr-${part.position}`} className="mx-auto h-48 w-48" />
                                                    )}
                                                    {part.charge.payment_url && (
                                                        <a
                                                            href={part.charge.payment_url}
                                                            target="_blank"
                                                            rel="noreferrer"
                                                            className="inline-block rounded-lg border border-primary-500 px-3 py-1 text-sm font-medium text-primary-600 hover:bg-primary-50 dark:text-primary-300"
                                                        >
                                                            {t("dine.tableBill.gateway.openPayment")}
                                                        </a>
                                                    )}
                                                </div>
                                            )}
                                        </div>
                                    )}

                                    {(part.charge?.state === "expired" || part.charge?.state === "failed") && (
                                        <p className="mt-1 text-sm text-rose-600 dark:text-rose-400">
                                            {part.charge.state === "expired" ? t("dine.tableBill.gateway.expired") : t("dine.tableBill.gateway.failed")}
                                        </p>
                                    )}

                                    {unpaidForm === part.position && (
                                        <form onSubmit={submitPart} className="mt-2 flex flex-wrap items-end gap-3 rounded-lg bg-slate-50 p-3 dark:bg-slate-800">
                                            <div>
                                                <label className="mb-1 block text-sm text-slate-600 dark:text-slate-300" htmlFor={`method-${part.position}`}>
                                                    {t("dine.tableBill.gateway.method")}
                                                </label>
                                                <select
                                                    id={`method-${part.position}`}
                                                    value={payMethod}
                                                    onChange={(event) => setPayMethod(event.target.value)}
                                                    className="h-10 max-w-full rounded-lg border border-slate-200 bg-white px-3 text-sm dark:border-slate-700 dark:bg-slate-900 dark:text-white"
                                                >
                                                    <option value="cash">{t("dine.tableBill.gateway.cash")}</option>
                                                    {bankAccounts.length > 0 && <option value="bank_transfer">{t("dine.tableBill.gateway.bank_transfer")}</option>}
                                                    {gateways.qris && <option value="qris">{t("dine.tableBill.gateway.qris")}</option>}
                                                    {gateways.midtrans && <option value="midtrans">{t("dine.tableBill.gateway.midtrans")}</option>}
                                                    {gateways.xendit && <option value="xendit">{t("dine.tableBill.gateway.xendit")}</option>}
                                                </select>
                                            </div>
                                            {payMethod === "cash" && (
                                                <>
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
                                                </>
                                            )}

                                            {payMethod === "bank_transfer" && (
                                                <div>
                                                    <label className="mb-1 block text-sm text-slate-600 dark:text-slate-300" htmlFor={`bank-${part.position}`}>
                                                        {t("dine.tableBill.gateway.bankAccount")}
                                                    </label>
                                                    <select
                                                        id={`bank-${part.position}`}
                                                        value={bankAccount}
                                                        onChange={(event) => setBankAccount(event.target.value)}
                                                        className="h-10 max-w-full rounded-lg border border-slate-200 bg-white px-3 text-sm dark:border-slate-700 dark:bg-slate-900 dark:text-white"
                                                    >
                                                        <option value="">—</option>
                                                        {bankAccounts.map((account) => (
                                                            <option key={account.id} value={account.id}>
                                                                {account.bank_name} · {account.account_number}
                                                            </option>
                                                        ))}
                                                    </select>
                                                </div>
                                            )}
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
            {confirmDialog}
        </>
    );
}

TableBill.layout = (page) => <DashboardLayout children={page} />;
