import React, { useEffect, useState } from "react";
import { Head, router, Link, usePage } from "@inertiajs/react";
import DashboardLayout from "@/Layouts/DashboardLayout";
import Button from "@/Components/Dashboard/Button";
import Table from "@/Components/Dashboard/Table";
import OpenBillPayModal from "@/Components/POS/OpenBillPayModal";
import AmountDueNote from "@/Components/POS/AmountDueNote";
import LateRefundBadge from "./LateRefundBadge";
import PaidAfterCloseBadge from "./PaidAfterCloseBadge";
import { useTranslation } from "react-i18next";
import Pagination from "@/Components/Dashboard/Pagination";
import { useAuthorization } from "@/Utils/authorization";
import {
    IconDatabaseOff,
    IconSearch,
    IconHistory,
    IconCalendar,
    IconReceipt,
    IconPrinter,
    IconFilter,
    IconX,
    IconCheck,
    IconBuildingBank,
    IconAlertCircle,
    IconBrandWhatsapp,
} from "@tabler/icons-react";

const defaultFilters = {
    invoice: "",
    start_date: "",
    end_date: "",
    warehouse_id: "",
    late_payment: "",
    paid_after_close: "",
};

const formatCurrency = (value = 0) =>
    new Intl.NumberFormat("id-ID", {
        style: "currency",
        currency: "IDR",
        minimumFractionDigits: 0,
    }).format(value);

// Same format as the print page: the browser's local time, not the raw UTC timestamp.
const formatDateTime = (value) =>
    new Date(value).toLocaleString("id-ID", {
        day: "2-digit",
        month: "short",
        year: "numeric",
        hour: "2-digit",
        minute: "2-digit",
    });

// A claim the request died on: pending, a gateway tender, no reference after 120 s. The server derives it from the
// same scope the POS "Belum Lunas" list uses, so there is one rule.
const abandoned = (transaction) =>
    Boolean(transaction.abandoned_claim) && transaction.payment_status === "pending";
// A pay-later POS sale the guest or the cashier never settled (mirrors Transaction::payLaterBills). A fully returned
// sale is no bill: Belum Lunas hides it and the server refuses a payment of what is left.
const isPosBill = (transaction) =>
    transaction.is_pay_later &&
    !transaction.dine_order &&
    !transaction.receivable &&
    transaction.can_create_sales_return !== false &&
    transaction.owed_total > 0;
const DINE_IN_PROGRESS = ["accepted", "preparing", "ready", "served"];
// A pay-later POS sale whose gateway attempt failed or expired still offers Bayar, as Belum Lunas does (#532 Q1).
const isFailedGatewayBill = (transaction) =>
    isPosBill(transaction) &&
    ["failed", "expired"].includes(transaction.payment_status);
// A split sale that holds some money but has a failed or pending rest: the rest is collected on its receipt (#530).
// The server decides it (the partly paid split scope), so a failed dine split, a returned one or one waiting for
// discount approval is not offered Bayar here.
const isSplitRest = (transaction) => transaction.partly_paid_split === true;
// An unsettled bill: a dine-in order still in progress (the same states as Belum Lunas), a POS pay-later sale whose
// gateway claim was abandoned or failed, or a partly paid split. A live pending transfer or gateway claim keeps its
// own action (confirm / QR).
const isOpenBill = (transaction) =>
    (DINE_IN_PROGRESS.includes(transaction.dine_order?.status) &&
        (["unpaid", "failed", "expired"].includes(transaction.payment_status) ||
            (transaction.payment_status === "pending" && transaction.payment_method !== "bank_transfer"))) ||
    (abandoned(transaction) && isPosBill(transaction)) ||
    isFailedGatewayBill(transaction) ||
    isSplitRest(transaction);

// The cashier pays an unpaid bill from here or from the POS "Belum Lunas" section. A pending gateway payment keeps
// its receipt link, which shows the QR, until the webhook marks it paid; an abandoned claim has no QR, so it offers
// Bayar like the POS list does.
const OpenBillStatus = ({ transaction, canPay, onPay }) => {
    const { t } = useTranslation();
    const isDine = Boolean(transaction.dine_order);
    const isSplit = Boolean(transaction.partly_paid_split);
    // A denied discount leaves the money already received in the recap and its rest is collected with Bayar selisih (#509).
    const denied = transaction.discount_approval_status === "denied";
    const showQr = transaction.payment_status === "pending" && !abandoned(transaction);
    // A POS bill settles with transactions-access, which this page already requires; a dine bill needs its own permission.
    const canPayHere = isDine ? canPay : true;
    return (
        <span className="inline-flex items-center gap-2">
            <span className="inline-flex items-center px-2 py-1 text-xs font-medium bg-amber-100 dark:bg-amber-900/30 text-amber-700 dark:text-amber-400 rounded-full">
                {isDine
                    ? `Belum Lunas · ${transaction.dine_order.table?.name ?? "Meja"}`
                    : "Belum Lunas"}
            </span>
            {isSplit ? (
                // The rest is collected on the sale's receipt, where the paid part is kept (the same action as Belum Lunas).
                <Link
                    href={route("transactions.print", transaction.invoice)}
                    className="inline-flex items-center px-3 py-1 text-xs font-semibold bg-primary-500 text-white rounded-full hover:bg-primary-600 transition-colors"
                >
                    {denied ? t("pos.unpaidBills.payDifference") : "Bayar"}
                </Link>
            ) : showQr ? (
                <Link
                    href={route("transactions.print", transaction.invoice)}
                    className="inline-flex items-center px-3 py-1 text-xs font-semibold bg-sky-500 text-white rounded-full hover:bg-sky-600 transition-colors"
                >
                    Lihat QR
                </Link>
            ) : (
                canPayHere && (
                    <button
                        type="button"
                        onClick={() =>
                            onPay({
                                id: transaction.id,
                                order_id: transaction.dine_order?.id,
                                invoice: transaction.invoice,
                                table: transaction.dine_order?.table?.name,
                                label: isDine
                                    ? undefined
                                    : transaction.customer?.name ??
                                      transaction.note,
                                amount: transaction.owed_total,
                                // What the pay dialog reports the total already includes (REQ-010).
                                service_charge: transaction.service_charge,
                                tax_kind: transaction.tax_kind,
                                tax_rate: transaction.tax_rate,
                                tax_total: transaction.tax_total,
                                tax_included: transaction.tax_included,
                                tax_included_rate: transaction.tax_included_rate,
                            })
                        }
                        className="inline-flex items-center px-3 py-1 text-xs font-semibold bg-primary-500 text-white rounded-full hover:bg-primary-600 transition-colors"
                    >
                        Bayar
                    </button>
                )
            )}
        </span>
    );
};

const History = ({ transactions, filters, warehouses = [], bankAccounts = [], paymentGateways = [] }) => {
    const { can } = useAuthorization();
    const { t } = useTranslation();
    const cashRoundingUnit = usePage().props.activeCashierShift?.cash_rounding_unit ?? 0;
    const canCreateSalesReturn = can("sales-returns-create");
    const canConfirmPayment = can("transactions-confirm-payment");
    const canPayOpenBill = can("dine-orders-process");
    const [payingBill, setPayingBill] = useState(null);
    const canCreateCrmCampaign = can("crm-campaigns-create");
    const [filterData, setFilterData] = useState({
        ...defaultFilters,
        ...filters,
    });
    const [showFilters, setShowFilters] = useState(false);
    const [confirmModal, setConfirmModal] = useState({
        open: false,
        transaction: null,
    });
    const [isConfirming, setIsConfirming] = useState(false);

    useEffect(() => {
        setFilterData({
            ...defaultFilters,
            ...filters,
        });
    }, [filters]);

    const handleChange = (field, value) => {
        setFilterData((prev) => ({
            ...prev,
            [field]: value,
        }));
    };

    const applyFilters = (event) => {
        event.preventDefault();
        router.get(route("transactions.history"), filterData, {
            preserveScroll: true,
            preserveState: true,
        });
        setShowFilters(false);
    };

    const resetFilters = () => {
        setFilterData(defaultFilters);
        router.get(route("transactions.history"), defaultFilters, {
            preserveScroll: true,
            preserveState: true,
            replace: true,
        });
    };

    // Sales paid twice (a late payment of a superseded attempt) that need a manual refund.
    // filters.late_payment comes back from the server as a boolean (Request::boolean), the chip sends "1".
    const lateOnly = [true, "1", 1].includes(filterData.late_payment);
    const toggleLatePayment = () =>
        router.get(
            route("transactions.history"),
            { ...filterData, late_payment: lateOnly ? "" : "1" },
            { preserveScroll: true, preserveState: true }
        );

    // Gateway sales paid after their shift closed; same boolean-or-"1" handling as the chip above.
    const afterCloseOnly = [true, "1", 1].includes(filterData.paid_after_close);
    const togglePaidAfterClose = () =>
        router.get(
            route("transactions.history"),
            { ...filterData, paid_after_close: afterCloseOnly ? "" : "1" },
            { preserveScroll: true, preserveState: true }
        );

    const rows = transactions?.data ?? [];
    const links = transactions?.links ?? [];
    const currentPage = transactions?.current_page ?? 1;
    const perPage = transactions?.per_page
        ? Number(transactions?.per_page)
        : rows.length || 1;

    const hasActiveFilters =
        filterData.invoice || filterData.start_date || filterData.end_date || filterData.warehouse_id || lateOnly || afterCloseOnly;

    return (
        <>
            <Head title="Riwayat Transaksi" />

            <div className="space-y-6">
                {/* Header */}
                <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-4">
                    <div>
                        <h1 className="text-2xl font-bold text-slate-900 dark:text-white flex items-center gap-2">
                            <IconHistory
                                size={28}
                                className="text-primary-500"
                            />
                            Riwayat Transaksi
                        </h1>
                        <p className="text-sm text-slate-500 dark:text-slate-400">
                            {transactions?.total || 0} transaksi tercatat
                        </p>
                    </div>
                    <div className="flex gap-2">
                        <button
                            type="button"
                            aria-pressed={lateOnly}
                            onClick={toggleLatePayment}
                            className={`inline-flex items-center gap-2 px-4 py-2.5 rounded-xl border text-sm font-medium transition-colors ${
                                lateOnly
                                    ? "bg-danger-50 border-danger-200 text-danger-700 dark:bg-danger-950/50 dark:border-danger-800 dark:text-danger-400"
                                    : "bg-white border-slate-200 text-slate-700 hover:bg-slate-50 dark:bg-slate-900 dark:border-slate-700 dark:text-slate-300 dark:hover:bg-slate-800"
                            }`}
                        >
                            {t("transactions.lateRefund.filter")}
                        </button>
                        <button
                            type="button"
                            aria-pressed={afterCloseOnly}
                            onClick={togglePaidAfterClose}
                            className={`inline-flex items-center gap-2 px-4 py-2.5 rounded-xl border text-sm font-medium transition-colors ${
                                afterCloseOnly
                                    ? "bg-warning-50 border-warning-200 text-warning-700 dark:bg-warning-950/50 dark:border-warning-800 dark:text-warning-400"
                                    : "bg-white border-slate-200 text-slate-700 hover:bg-slate-50 dark:bg-slate-900 dark:border-slate-700 dark:text-slate-300 dark:hover:bg-slate-800"
                            }`}
                        >
                            {t("transactions.paidAfterClose.filter")}
                        </button>
                        <button
                            onClick={() => setShowFilters(!showFilters)}
                            className={`inline-flex items-center gap-2 px-4 py-2.5 rounded-xl border text-sm font-medium transition-colors ${
                                showFilters || hasActiveFilters
                                    ? "bg-primary-50 border-primary-200 text-primary-700 dark:bg-primary-950/50 dark:border-primary-800 dark:text-primary-400"
                                    : "bg-white border-slate-200 text-slate-700 hover:bg-slate-50 dark:bg-slate-900 dark:border-slate-700 dark:text-slate-300 dark:hover:bg-slate-800"
                            }`}
                        >
                            <IconFilter size={18} />
                            <span>Filter</span>
                            {hasActiveFilters && (
                                <span className="w-2 h-2 rounded-full bg-primary-500"></span>
                            )}
                        </button>
                        <Link
                            href={route("transactions.index")}
                            className="inline-flex items-center gap-2 px-4 py-2.5 rounded-xl bg-primary-500 hover:bg-primary-600 text-white text-sm font-medium transition-colors shadow-lg shadow-primary-500/30"
                        >
                            <IconReceipt size={18} />
                            <span>Transaksi Baru</span>
                        </Link>
                    </div>
                </div>

                {/* Filters Panel */}
                {showFilters && (
                    <div className="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-800 p-5 animate-slide-up">
                        <form onSubmit={applyFilters}>
                            <div className="grid gap-4 md:grid-cols-2 lg:grid-cols-4">
                                <div>
                                    <label className="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-2">
                                        Nomor Invoice
                                    </label>
                                    <input
                                        type="text"
                                        placeholder="TRX-..."
                                        value={filterData.invoice}
                                        onChange={(e) =>
                                            handleChange(
                                                "invoice",
                                                e.target.value
                                            )
                                        }
                                        className="w-full h-11 px-4 rounded-xl border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-800 text-slate-800 dark:text-slate-200 placeholder-slate-400 focus:ring-2 focus:ring-primary-500/20 focus:border-primary-500 transition-all"
                                    />
                                </div>
                                <div>
                                    <label className="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-2">
                                        Tanggal Mulai
                                    </label>
                                    <input
                                        type="date"
                                        value={filterData.start_date}
                                        onChange={(e) =>
                                            handleChange(
                                                "start_date",
                                                e.target.value
                                            )
                                        }
                                        className="w-full h-11 px-4 rounded-xl border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-800 text-slate-800 dark:text-slate-200 focus:ring-2 focus:ring-primary-500/20 focus:border-primary-500 transition-all"
                                    />
                                </div>
                                <div>
                                    <label className="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-2">
                                        Tanggal Akhir
                                    </label>
                                    <input
                                        type="date"
                                        value={filterData.end_date}
                                        onChange={(e) =>
                                            handleChange(
                                                "end_date",
                                                e.target.value
                                            )
                                        }
                                        className="w-full h-11 px-4 rounded-xl border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-800 text-slate-800 dark:text-slate-200 focus:ring-2 focus:ring-primary-500/20 focus:border-primary-500 transition-all"
                                    />
                                </div>
                                <div>
                                    <label className="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-2">
                                        Gudang / Cabang
                                    </label>
                                    <select
                                        value={filterData.warehouse_id}
                                        onChange={(e) => handleChange("warehouse_id", e.target.value)}
                                        className="w-full h-11 px-4 rounded-xl border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-800 text-slate-800 dark:text-slate-200 focus:ring-2 focus:ring-primary-500/20 focus:border-primary-500 transition-all"
                                    >
                                        <option value="">Semua Gudang</option>
                                        {warehouses.map((w) => (
                                            <option key={w.id} value={w.id}>{w.code} — {w.name}</option>
                                        ))}
                                    </select>
                                </div>
                                <div className="flex items-end gap-2">
                                    <button
                                        type="submit"
                                        className="flex-1 h-11 inline-flex items-center justify-center gap-2 rounded-xl bg-primary-500 hover:bg-primary-600 text-white font-medium transition-colors"
                                    >
                                        <IconSearch size={18} />
                                        <span>Cari</span>
                                    </button>
                                    {hasActiveFilters && (
                                        <button
                                            type="button"
                                            onClick={resetFilters}
                                            className="h-11 px-4 inline-flex items-center justify-center gap-2 rounded-xl border border-slate-200 dark:border-slate-700 text-slate-600 dark:text-slate-400 hover:bg-slate-100 dark:hover:bg-slate-800 transition-colors"
                                        >
                                            <IconX size={18} />
                                        </button>
                                    )}
                                </div>
                            </div>
                        </form>
                    </div>
                )}

                {/* Transaction List */}
                {rows.length > 0 ? (
                    <div className="bg-transparent border-0 shadow-none rounded-2xl sm:bg-white sm:dark:bg-slate-900 sm:border sm:border-slate-200 sm:dark:border-slate-800 sm:overflow-hidden">
                        {/* Desktop Table */}
                        <div className="overflow-x-auto hidden sm:block">
                            <table className="w-full">
                                <thead>
                                    <tr className="border-b border-slate-100 dark:border-slate-800">
                                        <th className="px-4 py-4 text-left text-xs font-semibold text-slate-500 dark:text-slate-400 uppercase tracking-wider">
                                            No
                                        </th>
                                        <th className="px-4 py-4 text-left text-xs font-semibold text-slate-500 dark:text-slate-400 uppercase tracking-wider">
                                            Invoice
                                        </th>
                                        <th className="px-4 py-4 text-left text-xs font-semibold text-slate-500 dark:text-slate-400 uppercase tracking-wider">
                                            Tanggal
                                        </th>
                                        <th className="px-4 py-4 text-left text-xs font-semibold text-slate-500 dark:text-slate-400 uppercase tracking-wider">
                                            Kasir
                                        </th>
                                        <th className="px-4 py-4 text-left text-xs font-semibold text-slate-500 dark:text-slate-400 uppercase tracking-wider">
                                            Pelanggan
                                        </th>
                                        <th className="px-4 py-4 text-center text-xs font-semibold text-slate-500 dark:text-slate-400 uppercase tracking-wider">
                                            Item
                                        </th>
                                        <th className="px-4 py-4 text-right text-xs font-semibold text-slate-500 dark:text-slate-400 uppercase tracking-wider">
                                            Total
                                        </th>
                                        <th className="px-4 py-4 text-center text-xs font-semibold text-slate-500 dark:text-slate-400 uppercase tracking-wider">
                                            Status
                                        </th>
                                        <th className="px-4 py-4 text-center text-xs font-semibold text-slate-500 dark:text-slate-400 uppercase tracking-wider">
                                            Aksi
                                        </th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
                                    {rows.map((transaction, index) => (
                                        <tr
                                            key={transaction.id}
                                            className="hover:bg-slate-50 dark:hover:bg-slate-800/50 transition-colors"
                                        >
                                            <td className="px-4 py-4 text-sm text-slate-600 dark:text-slate-400">
                                                {index +
                                                    1 +
                                                    (currentPage - 1) * perPage}
                                            </td>
                                            <td className="px-4 py-4">
                                                <span className="text-sm font-semibold text-slate-900 dark:text-white">
                                                    {transaction.invoice}
                                                </span>
                                                {transaction.order_name && (
                                                    <span className="block text-xs text-slate-500 dark:text-slate-400">
                                                        {transaction.order_name}
                                                    </span>
                                                )}
                                            </td>
                                            <td className="px-4 py-4 text-sm text-slate-600 dark:text-slate-400">
                                                {formatDateTime(transaction.created_at)}
                                            </td>
                                            <td className="px-4 py-4 text-sm text-slate-600 dark:text-slate-400">
                                                {transaction.cashier?.name ??
                                                    "-"}
                                            </td>
                                            <td className="px-4 py-4">
                                                <span className="px-2 py-1 text-xs font-medium bg-slate-100 dark:bg-slate-800 text-slate-600 dark:text-slate-400 rounded-md">
                                                    {transaction.customer
                                                        ?.name ?? "Umum"}
                                                </span>
                                            </td>
                                            <td className="px-4 py-4 text-center">
                                                <span className="px-2 py-1 text-xs font-medium bg-primary-100 dark:bg-primary-900/50 text-primary-700 dark:text-primary-400 rounded-full">
                                                    {transaction.total_items ??
                                                        0}
                                                </span>
                                            </td>
                                            <td className="px-4 py-4 text-right text-sm font-semibold text-slate-900 dark:text-white">
                                                {formatCurrency(
                                                    transaction.grand_total ?? 0
                                                )}
                                                <AmountDueNote transaction={transaction} />
                                            </td>
                                            <td className="px-4 py-4 text-center">
                                                {transaction.payment_method ===
                                                    "pay_later" &&
                                                transaction.payment_status !==
                                                    "paid" ? (
                                                    <span className="inline-flex items-center gap-1 px-2 py-1 text-xs font-medium bg-amber-100 dark:bg-amber-900/30 text-amber-700 dark:text-amber-400 rounded-full">
                                                        Piutang
                                                    </span>
                                                ) : transaction.payment_status ===
                                                  "paid" ? (
                                                    <span className="inline-flex items-center gap-1 px-2 py-1 text-xs font-medium bg-success-100 dark:bg-success-900/30 text-success-700 dark:text-success-400 rounded-full">
                                                        <IconCheck size={12} />
                                                        Lunas
                                                    </span>
                                                ) : isOpenBill(transaction) ? (
                                                    <OpenBillStatus
                                                        transaction={transaction}
                                                        canPay={canPayOpenBill}
                                                        onPay={setPayingBill}
                                                    />
                                                ) : transaction.payment_status ===
                                                      "pending" &&
                                                  canConfirmPayment ? (
                                                    <button
                                                        onClick={() =>
                                                            setConfirmModal({
                                                                open: true,
                                                                transaction,
                                                            })
                                                        }
                                                        className="inline-flex items-center gap-1 px-2 py-1 text-xs font-medium bg-warning-100 dark:bg-warning-900/30 text-warning-700 dark:text-warning-400 rounded-full hover:bg-warning-200 dark:hover:bg-warning-900/50 transition-colors"
                                                    >
                                                        Pending - Konfirmasi
                                                    </button>
                                                ) : (
                                                    <span className="inline-flex items-center px-2 py-1 text-xs font-medium bg-danger-100 dark:bg-danger-900/30 text-danger-700 dark:text-danger-400 rounded-full">
                                                        {transaction.payment_status ??
                                                            "-"}
                                                    </span>
                                                )}
                                                <LateRefundBadge transaction={transaction} />
                                                <PaidAfterCloseBadge transaction={transaction} />
                                            </td>
                                            <td className="px-4 py-4">
                                                <div className="flex items-center justify-center gap-2">
                                                    {canCreateSalesReturn ? (
                                                        transaction.can_create_sales_return ? (
                                                        <Link
                                                            href={route(
                                                                "sales-returns.create",
                                                                transaction.id
                                                            )}
                                                            className="inline-flex items-center justify-center rounded-lg bg-warning-50 px-3 py-2 text-xs font-semibold text-warning-700 hover:bg-warning-100 dark:bg-warning-950/30 dark:text-warning-300"
                                                            title="Buat retur"
                                                        >
                                                            Retur
                                                        </Link>
                                                        ) : (
                                                        <span className="inline-flex items-center justify-center rounded-lg bg-slate-100 px-3 py-2 text-xs font-semibold text-slate-500 dark:bg-slate-800 dark:text-slate-400">
                                                            Retur selesai
                                                        </span>
                                                        )
                                                    ) : null}
                                                    <a
                                                        href={`https://wa.me/?text=${encodeURIComponent(
                                                            `Invoice ${transaction.invoice}: ${route(
                                                                "transactions.public",
                                                                [transaction.invoice, { token: transaction.access_token }]
                                                            )}`
                                                        )}`}
                                                        target="_blank"
                                                        rel="noopener noreferrer"
                                                        className="inline-flex items-center justify-center w-9 h-9 rounded-lg text-green-600 hover:text-green-700 bg-green-50 hover:bg-green-100 dark:bg-green-900/30 dark:hover:bg-green-900/50 transition-colors"
                                                        title="Bagikan ke WhatsApp"
                                                    >
                                                        <IconBrandWhatsapp
                                                            size={18}
                                                        />
                                                    </a>
                                                    {canCreateCrmCampaign && (
                                                        <Link
                                                            href={route(
                                                                "transactions.share-campaign",
                                                                transaction.id
                                                            )}
                                                            method="post"
                                                            as="button"
                                                            className="inline-flex h-9 w-9 items-center justify-center rounded-lg bg-primary-50 text-primary-600 transition-colors hover:bg-primary-100 hover:text-primary-700 dark:bg-primary-950/30 dark:hover:bg-primary-950/50"
                                                            title="Buat campaign share"
                                                        >
                                                            <IconBuildingBank
                                                                size={18}
                                                            />
                                                        </Link>
                                                    )}
                                                    <Link
                                                        href={route(
                                                            "transactions.print",
                                                            transaction.invoice
                                                        )}
                                                        className="inline-flex items-center justify-center w-9 h-9 rounded-lg text-slate-500 hover:text-primary-600 hover:bg-primary-50 dark:hover:bg-primary-950/50 transition-colors"
                                                        title="Cetak Struk"
                                                    >
                                                        <IconPrinter size={18} />
                                                    </Link>
                                                </div>
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>

                        {/* Mobile Cards */}
                        <div className="sm:hidden flex flex-col gap-3 px-1">
                            {rows.map((transaction, index) => (
                                <div
                                    key={transaction.id}
                                    className="p-4 space-y-3 bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-xl shadow-sm"
                                >
                                    <div className="flex items-center justify-between">
                                        <div className="space-y-1">
                                            <p className="text-xs text-slate-500 dark:text-slate-400">
                                                No {index + 1 + (currentPage - 1) * perPage}
                                            </p>
                                            <p className="text-base font-semibold text-slate-900 dark:text-white">
                                                {transaction.invoice}
                                            </p>
                                            <p className="text-xs text-slate-500 dark:text-slate-400">
                                                {formatDateTime(transaction.created_at)}
                                            </p>
                                        </div>
                                        <div className="text-right space-y-2">
                                            <div className="flex flex-wrap gap-2 justify-end">
                                                {transaction.payment_method ===
                                                    "pay_later" &&
                                                transaction.payment_status !==
                                                    "paid" ? (
                                                    <span className="inline-flex items-center gap-1 px-2 py-1 text-xs font-medium bg-amber-100 dark:bg-amber-900/30 text-amber-700 dark:text-amber-400 rounded-full">
                                                        Piutang
                                                    </span>
                                                ) : transaction.payment_status ===
                                                  "paid" ? (
                                                    <span className="inline-flex items-center gap-1 px-2 py-1 text-xs font-medium bg-success-100 dark:bg-success-900/30 text-success-700 dark:text-success-400 rounded-full">
                                                        <IconCheck size={12} />
                                                        Lunas
                                                    </span>
                                                ) : isOpenBill(transaction) ? (
                                                    <OpenBillStatus
                                                        transaction={transaction}
                                                        canPay={canPayOpenBill}
                                                        onPay={setPayingBill}
                                                    />
                                                ) : transaction.payment_status ===
                                                      "pending" &&
                                                  canConfirmPayment ? (
                                                    <button
                                                        onClick={() =>
                                                            setConfirmModal({
                                                                open: true,
                                                                transaction,
                                                            })
                                                        }
                                                        className="inline-flex items-center gap-1 px-2 py-1 text-xs font-medium bg-warning-100 dark:bg-warning-900/30 text-warning-700 dark:text-warning-400 rounded-full"
                                                    >
                                                        Pending
                                                    </button>
                                                ) : (
                                                    <span className="inline-flex items-center px-2 py-1 text-xs font-medium bg-danger-100 dark:bg-danger-900/30 text-danger-700 dark:text-danger-400 rounded-full">
                                                        {transaction.payment_status ??
                                                            "-"}
                                                    </span>
                                                )}
                                                <LateRefundBadge transaction={transaction} />
                                                <PaidAfterCloseBadge transaction={transaction} />
                                            </div>
                                            <p className="text-sm font-semibold text-slate-900 dark:text-white">
                                                {formatCurrency(
                                                    transaction.grand_total ?? 0
                                                )}
                                            </p>
                                            <AmountDueNote transaction={transaction} />
                                        </div>
                                    </div>

                                    <div className="grid grid-cols-2 gap-2 text-sm text-slate-600 dark:text-slate-300">
                                        <div>
                                            <p className="text-xs text-slate-500 dark:text-slate-400">
                                                Kasir
                                            </p>
                                            <p className="font-medium">
                                                {transaction.cashier?.name ??
                                                    "-"}
                                            </p>
                                        </div>
                                        <div className="text-right">
                                            <p className="text-xs text-slate-500 dark:text-slate-400">
                                                Pelanggan
                                            </p>
                                            <p className="font-medium">
                                                {transaction.customer?.name ??
                                                    "Umum"}
                                            </p>
                                        </div>
                                        <div>
                                            <p className="text-xs text-slate-500 dark:text-slate-400">
                                                Item
                                            </p>
                                            <p className="font-medium">
                                                {transaction.total_items ?? 0}
                                            </p>
                                        </div>
                                        <div className="text-right">
                                            <p className="text-xs text-slate-500 dark:text-slate-400">
                                                Pembayaran
                                            </p>
                                            <p className="font-medium capitalize">
                                                {transaction.payment_method?.replace("_", " ") ??
                                                    "-"}
                                            </p>
                                        </div>
                                    </div>

                                    <div className="grid grid-cols-2 gap-2">
                                        {canCreateSalesReturn ? (
                                            transaction.can_create_sales_return ? (
                                            <Link
                                                href={route(
                                                    "sales-returns.create",
                                                    transaction.id
                                                )}
                                                className="inline-flex items-center justify-center gap-1 px-3 py-2 text-xs font-semibold rounded-lg bg-warning-50 text-warning-700 hover:bg-warning-100 dark:bg-warning-950/30 dark:text-warning-300"
                                            >
                                                Retur
                                            </Link>
                                            ) : (
                                            <div className="inline-flex items-center justify-center gap-1 px-3 py-2 text-xs font-semibold rounded-lg bg-slate-100 text-slate-500 dark:bg-slate-800 dark:text-slate-400">
                                                Retur selesai
                                            </div>
                                            )
                                        ) : null}
                                        <Link
                                            href={route(
                                                "transactions.print",
                                                transaction.invoice
                                            )}
                                            className="inline-flex items-center justify-center gap-1 px-3 py-2 text-xs font-semibold rounded-lg bg-primary-50 text-primary-700 hover:bg-primary-100 dark:bg-primary-900/30 dark:text-primary-300 dark:hover:bg-primary-900/50"
                                        >
                                            Detail
                                        </Link>
                                        <a
                                            href={route(
                                                "transactions.public",
                                                [transaction.invoice, { token: transaction.access_token }]
                                            )}
                                            target="_blank"
                                            rel="noopener noreferrer"
                                            className="inline-flex items-center justify-center gap-1 px-3 py-2 text-xs font-semibold rounded-lg bg-slate-100 text-slate-700 hover:bg-slate-200 dark:bg-slate-800 dark:text-slate-200 dark:hover:bg-slate-700"
                                        >
                                            Invoice
                                        </a>
                                        {canCreateCrmCampaign && (
                                            <Link
                                                href={route(
                                                    "transactions.share-campaign",
                                                    transaction.id
                                                )}
                                                method="post"
                                                as="button"
                                                className="inline-flex items-center justify-center gap-1 rounded-lg bg-primary-50 px-3 py-2 text-xs font-semibold text-primary-700 hover:bg-primary-100 dark:bg-primary-900/30 dark:text-primary-300 dark:hover:bg-primary-900/50"
                                            >
                                                Campaign WA
                                            </Link>
                                        )}
                                        <a
                                            href={route(
                                                "pdf.transactions.shipping",
                                                transaction.invoice
                                            )}
                                            target="_blank"
                                            rel="noopener noreferrer"
                                            className="inline-flex items-center justify-center gap-1 px-3 py-2 text-xs font-semibold rounded-lg bg-emerald-50 text-emerald-700 hover:bg-emerald-100 dark:bg-emerald-900/30 dark:text-emerald-300 dark:hover:bg-emerald-900/50"
                                        >
                                            Resi
                                        </a>
                                    </div>
                                </div>
                            ))}
                        </div>
                    </div>
                ) : (
                    /* Empty State */
                    <div className="flex flex-col items-center justify-center py-16 bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-800">
                        <div className="w-16 h-16 rounded-full bg-slate-100 dark:bg-slate-800 flex items-center justify-center mb-4">
                            <IconDatabaseOff
                                size={32}
                                className="text-slate-400"
                                strokeWidth={1.5}
                            />
                        </div>
                        <h3 className="text-lg font-medium text-slate-800 dark:text-slate-200 mb-1">
                            Belum Ada Transaksi
                        </h3>
                        <p className="text-sm text-slate-500 dark:text-slate-400">
                            {hasActiveFilters
                                ? "Tidak ada transaksi sesuai filter."
                                : "Transaksi akan muncul di sini."}
                        </p>
                    </div>
                )}

                {links.length > 3 && <Pagination links={links} />}
            </div>

            {/* Confirmation Modal */}
            {payingBill && (
                <OpenBillPayModal bill={payingBill} bankAccounts={bankAccounts} paymentGateways={paymentGateways} cashRoundingUnit={cashRoundingUnit} onClose={() => setPayingBill(null)} />
            )}

            {confirmModal.open && confirmModal.transaction && (
                <div className="fixed inset-0 z-50 flex items-center justify-center p-4">
                    {/* Backdrop */}
                    <div
                        className="absolute inset-0 bg-black/50 backdrop-blur-sm"
                        onClick={() =>
                            !isConfirming &&
                            setConfirmModal({ open: false, transaction: null })
                        }
                    />

                    {/* Modal */}
                    <div className="relative bg-white dark:bg-slate-900 rounded-2xl shadow-2xl w-full max-w-md overflow-hidden animate-in fade-in zoom-in duration-200">
                        {/* Header */}
                        <div className="bg-gradient-to-r from-primary-500 to-primary-600 px-6 py-5 text-white">
                            <div className="flex items-center gap-3">
                                <div className="w-12 h-12 rounded-full bg-white/20 flex items-center justify-center">
                                    <IconBuildingBank size={24} />
                                </div>
                                <div>
                                    <h3 className="text-lg font-bold">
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
                                        {confirmModal.transaction.invoice}
                                    </span>
                                </div>
                                <div className="flex justify-between items-center mb-2">
                                    <span className="text-sm text-slate-500 dark:text-slate-400">
                                        Pelanggan
                                    </span>
                                    <span className="text-sm font-medium text-slate-700 dark:text-slate-300">
                                        {confirmModal.transaction.customer
                                            ?.name ?? "Umum"}
                                    </span>
                                </div>
                                <div className="flex justify-between items-center">
                                    <span className="text-sm text-slate-500 dark:text-slate-400">
                                        {confirmModal.transaction.amount_due != null ? "Sisa tagihan" : "Total"}
                                    </span>
                                    <span className="text-lg font-bold text-primary-600 dark:text-primary-400">
                                        {formatCurrency(
                                            confirmModal.transaction.amount_due ??
                                                confirmModal.transaction.grand_total ?? 0
                                        )}
                                    </span>
                                </div>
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
                        </div>

                        {/* Actions */}
                        <div className="px-6 pb-6 flex gap-3">
                            <button
                                onClick={() =>
                                    setConfirmModal({
                                        open: false,
                                        transaction: null,
                                    })
                                }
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
                                            confirmModal.transaction.id
                                        ),
                                        {},
                                        {
                                            onSuccess: () => {
                                                setConfirmModal({
                                                    open: false,
                                                    transaction: null,
                                                });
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
            )}
        </>
    );
};

History.layout = (page) => <DashboardLayout children={page} />;

export default History;
