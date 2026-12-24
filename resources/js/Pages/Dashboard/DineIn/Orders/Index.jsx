import React, { useState } from "react";
import DashboardLayout from "@/Layouts/DashboardLayout";
import { Head, usePage, router } from "@inertiajs/react";
import { useTranslation } from "react-i18next";
import Button from "@/Components/Dashboard/Button";
import {
    IconClock,
    IconCheck,
    IconX,
    IconEye,
    IconCash,
    IconDatabaseOff,
    IconRefresh,
    IconArrowsExchange,
} from "@tabler/icons-react";
import Table from "@/Components/Dashboard/Table";
import { useAuthorization } from "@/Utils/authorization";
import MoveTableModal from "@/Components/Dine/MoveTableModal";
import Modal from "@/Components/Dashboard/Modal";
import Input from "@/Components/Dashboard/Input";
import toast from "react-hot-toast";
import useConfirm from "@/Components/Dashboard/ConfirmDialog";

const STATUS_CONFIG = {
    submitted: { label: "Menunggu", color: "bg-warning-100 text-warning-700 dark:bg-warning-900/50 dark:text-warning-400", icon: IconClock },
    accepted: { label: "Diterima", color: "bg-primary-100 text-primary-700 dark:bg-primary-900/50 dark:text-primary-400", icon: IconCheck },
    waiting_payment: { label: "Menunggu Pembayaran", color: "bg-warning-100 text-warning-700 dark:bg-warning-900/50 dark:text-warning-400", icon: IconClock },
    preparing: { label: "Sedang dibuat", color: "bg-primary-100 text-primary-700 dark:bg-primary-900/50 dark:text-primary-400", icon: IconClock },
    ready: { label: "Siap", color: "bg-success-100 text-success-700 dark:bg-success-900/50 dark:text-success-400", icon: IconCheck },
    served: { label: "Disajikan", color: "bg-success-100 text-success-700 dark:bg-success-900/50 dark:text-success-400", icon: IconCheck },
    completed: { label: "Selesai", color: "bg-success-100 text-success-700 dark:bg-success-900/50 dark:text-success-400", icon: IconCheck },
    rejected: { label: "Ditolak", color: "bg-danger-100 text-danger-700 dark:bg-danger-900/50 dark:text-danger-400", icon: IconX },
    cancelled: { label: "Dibatalkan", color: "bg-slate-100 text-slate-500 dark:bg-slate-800 dark:text-slate-400", icon: IconX },
};

// Payment comes first: the kitchen only sees an accepted order once its bill is paid (a pending transfer or gateway is not paid).
const isPaid = (order) => order.transaction?.payment_status === "paid";
const isWaitingForPayment = (order) => order.status === "accepted" && !isPaid(order);

// Queue views: the kitchen works paid accepted and preparing orders, the handover desk works ready ones.
const VIEWS = [
    { key: "all", label: "Semua", match: () => true },
    { key: "new", label: "Baru", match: (order) => order.status === "submitted" },
    { key: "waiting", label: "Menunggu Pembayaran", match: isWaitingForPayment },
    { key: "kitchen", label: "Dapur", match: (order) => (order.status === "accepted" && isPaid(order)) || order.status === "preparing" },
    { key: "handover", label: "Penyerahan", match: (order) => order.status === "ready" },
];

const PAY_CONFIG = {
    pay_at_counter: { label: "Bayar di Kasir", color: "text-slate-600 dark:text-slate-400" },
    pay_later: { label: "Bayar Belakangan", color: "text-slate-600 dark:text-slate-400" },
};

export default function Index({ orders }) {
    const { auth } = usePage().props;
    const { t, i18n } = useTranslation();
    const { can } = useAuthorization();
    const canProcess = can("dine-orders-process");
    const canPrepare = can("dine-orders-prepare");
    const canHandover = can("dine-orders-handover");
    const canMove = can("dine-orders-move");
    const [view, setView] = useState("all");
    const [moveOrder, setMoveOrder] = useState(null);
    const [rejecting, setRejecting] = useState(null); // { open, order, reason }; kept while the dialog closes
    const closeReject = () => setRejecting((form) => form && { ...form, open: false });
    const [confirm, confirmDialog] = useConfirm();
    const visibleOrders = orders.filter(VIEWS.find((item) => item.key === view).match);

    const handleAccept = async (order) => {
        // #443 AC-17: a reserved table is warned about, and accepting is still allowed.
        const reservation = order.table?.reservation;
        const warning = reservation
            ? `${reservation.name
                ? t("dine.reservationWarning.own", { name: reservation.name, time: reservation.time })
                : t("dine.reservationWarning.outlet", { outlet: reservation.outlet, time: reservation.time })}`
            : "";
        const confirmed = await confirm({
            title: "Terima pesanan ini dan lanjutkan ke kasir?",
            text: warning,
            confirmText: t("common.buttons.accept"),
            cancelText: t("common.buttons.cancel"),
        });
        if (!confirmed) return;
        router.post(
            route("dine-orders.accept", order.id),
            {},
            {
                onSuccess: () => toast.success("Pesanan diterima."),
                // An add-on to a cancelled order (#251) and an order already processed (#438) are refused with their own message.
                onError: (errors) => toast.error(errors?.add_on_to ?? errors?.order ?? errors?.modifiers ?? errors?.stock ?? "Gagal menerima pesanan."),
            }
        );
    };

    // Order-level steps (Mulai Buat, Siap, Serahkan) are only for an order the kitchen display does not track (no kitchen items:
    // placed before the display, or nothing to make); a tracked order moves on the display, one item at a time.
    const handleStep = (order, routeName, successMessage) => {
        router.post(
            route(routeName, order.id),
            {},
            {
                preserveScroll: true,
                onSuccess: () => toast.success(successMessage),
                onError: (errors) => toast.error(Object.values(errors)[0] ?? "Gagal menandai pesanan."),
            }
        );
    };

    const submitReject = (e) => {
        e.preventDefault();
        if (!rejecting?.open) return;
        const { order, reason } = rejecting;
        closeReject();
        router.post(
            route("dine-orders.reject", order.id),
            { reason },
            {
                onSuccess: () => toast.success("Pesanan ditolak."),
                onError: (errors) => toast.error(errors?.order ?? "Gagal menolak pesanan."),
            }
        );
    };

    return (
        <>
            <Head title="Pesanan Dine-In" />

            <div className="mb-6">
                <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-4">
                    <div>
                        <h1 className="text-2xl font-bold text-slate-900 dark:text-white">
                            Pesanan Dine-In
                        </h1>
                        <p className="text-sm text-slate-500 dark:text-slate-400">
                            {orders.length} pesanan
                        </p>
                    </div>
                </div>
            </div>

            <div className="mb-4 flex flex-wrap gap-2" role="group" aria-label="Tampilan antrean">
                {VIEWS.map((item) => (
                    <button
                        key={item.key}
                        type="button"
                        onClick={() => setView(item.key)}
                        aria-pressed={view === item.key}
                        className={`h-9 rounded-full px-4 text-sm font-medium ${
                            view === item.key
                                ? "bg-primary-500 text-white"
                                : "bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-300"
                        }`}
                    >
                        {item.label}
                    </button>
                ))}
            </div>

            {visibleOrders.length > 0 ? (
                <div className="space-y-4 tabular-nums">
                    {visibleOrders.map((order) => {
                        const status = (isWaitingForPayment(order) ? STATUS_CONFIG.waiting_payment : STATUS_CONFIG[order.status]) ?? { label: order.status, color: "bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-400", icon: IconClock };
                        const StatusIcon = status.icon;
                        const pay = PAY_CONFIG[order.payment_option] ?? { label: order.payment_option, color: "text-slate-500 dark:text-slate-400" };

                        return (
                            <div
                                key={order.id}
                                data-testid="dine-order-card"
                                className="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-800 overflow-hidden"
                            >
                                <div className="p-4 border-b border-slate-100 dark:border-slate-800">
                                    <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-3">
                                        <div>
                                            <div className="flex items-center gap-2 mb-1">
                                                <span className="font-semibold text-slate-800 dark:text-slate-200">
                                                    {order.table?.name ?? "Meja"}
                                                </span>
                                                <span className={`inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full text-xs font-medium ${status.color}`}>
                                                    <StatusIcon size={12} />
                                                    {status.label}
                                                </span>
                                            </div>
                                            <div className="flex flex-wrap items-center gap-x-4 gap-y-1 text-sm text-slate-500 dark:text-slate-400">
                                                <span>{order.item_count} item</span>
                                                <span>Subtotal: Rp {Number(order.subtotal ?? 0).toLocaleString("id-ID")}</span>
                                                <span className={pay.color}>{pay.label}</span>
                                                {order.status !== "submitted" && (
                                                    <span className={order.transaction?.payment_status === "paid" ? "font-medium text-success-600 dark:text-success-400" : "font-medium text-warning-600 dark:text-warning-400"}>
                                                        {order.transaction?.payment_status === "paid" ? "Lunas" : "Belum Lunas"}
                                                    </span>
                                                )}
                                            </div>
                                        </div>
                                        <div className="flex flex-wrap gap-2">
                                            {canMove && (
                                                <Button
                                                    type={"button"}
                                                    label={t("dine.move.button")}
                                                    icon={<IconArrowsExchange size={16} strokeWidth={1.5} />}
                                                    className={"border border-slate-200 text-slate-600 hover:bg-slate-50 dark:border-slate-700 dark:text-slate-300"}
                                                    onClick={() => setMoveOrder(order)}
                                                />
                                            )}
                                            {canPrepare && order.status === "accepted" && isPaid(order) && !order.has_kitchen_items && (
                                                <Button
                                                    type={"button"}
                                                    label={"Mulai Buat"}
                                                    icon={<IconClock size={16} strokeWidth={1.5} />}
                                                    className={"bg-primary-500 hover:bg-primary-600 text-white"}
                                                    onClick={() => handleStep(order, "dine-orders.prepare", "Pesanan mulai dibuat.")}
                                                />
                                            )}
                                            {canPrepare && order.status === "preparing" && !order.has_kitchen_items && (
                                                <Button
                                                    type={"button"}
                                                    label={"Siap"}
                                                    icon={<IconCheck size={16} strokeWidth={1.5} />}
                                                    className={"bg-success-500 hover:bg-success-600 text-white"}
                                                    onClick={() => handleStep(order, "dine-orders.ready", "Pesanan ditandai siap.")}
                                                />
                                            )}
                                            {canHandover && order.status === "ready" && !order.has_kitchen_items && (
                                                <Button
                                                    type={"button"}
                                                    label={"Serahkan"}
                                                    icon={<IconCheck size={16} strokeWidth={1.5} />}
                                                    className={"bg-primary-500 hover:bg-primary-600 text-white"}
                                                    onClick={() => handleStep(order, "dine-orders.serve", "Pesanan ditandai diserahkan.")}
                                                />
                                            )}
                                            {canProcess && order.status === "submitted" && (
                                                <>
                                                    <Button
                                                        type={"button"}
                                                        label={"Terima"}
                                                        icon={<IconCheck size={16} strokeWidth={1.5} />}
                                                        className={
                                                            "bg-success-500 hover:bg-success-600 text-white"
                                                        }
                                                        onClick={() => handleAccept(order)}
                                                    />
                                                    <Button
                                                        type={"button"}
                                                        label={"Tolak"}
                                                        icon={<IconX size={16} strokeWidth={1.5} />}
                                                        className={
                                                            "border border-danger-200 text-danger-600 hover:bg-danger-50 dark:border-danger-800 dark:text-danger-400"
                                                        }
                                                        onClick={() => setRejecting({ open: true, order, reason: "" })}
                                                    />
                                                </>
                                            )}
                                            {/* #427 AC-06 (A8): the cashier's way into a table's bill, from the queue row. */}
                                            {canProcess && order.table?.id && (
                                                <Button
                                                    type={"button"}
                                                    label={isPaid(order) ? t("dine.orders.viewBill") : t("dine.tableBill.pay")}
                                                    icon={<IconCash size={16} strokeWidth={1.5} />}
                                                    className={"border border-primary-200 text-primary-600 hover:bg-primary-50 dark:border-primary-800 dark:text-primary-400"}
                                                    onClick={() => router.visit(route("dine.table-bill.show", order.table.id))}
                                                />
                                            )}
                                        </div>
                                    </div>
                                </div>

                                <div className="p-4">
                                    <div className="space-y-2">
                                        {(order.items ?? []).map((item) => (
                                            <div key={item.id} className="flex justify-between items-center py-2 border-b border-slate-50 dark:border-slate-800 last:border-0">
                                                <div>
                                                    <p className="text-sm font-medium text-slate-700 dark:text-slate-300">
                                                        {item.product?.title ?? "Produk"}
                                                    </p>
                                                    {item.note && (
                                                        <p className="text-xs text-slate-500 dark:text-slate-400 mt-0.5">Catatan: {item.note}</p>
                                                    )}
                                                </div>
                                                <div className="text-right">
                                                    <p className="text-sm text-slate-700 dark:text-slate-300">
                                                        {item.qty}x Rp {Number(item.price).toLocaleString("id-ID")}
                                                    </p>
                                                </div>
                                            </div>
                                        ))}
                                    </div>

                                    {order.notes && (
                                        <div className="mt-3 pt-3 border-t border-slate-100 dark:border-slate-800">
                                            <p className="text-sm text-slate-500 dark:text-slate-400">
                                                <span className="font-medium">Catatan:</span> {order.notes}
                                            </p>
                                        </div>
                                    )}

                                    <div className="mt-3 pt-3 border-t border-slate-100 dark:border-slate-800 flex justify-between items-center">
                                        <span className="text-xs text-slate-500 dark:text-slate-400">
                                            {new Date(order.created_at).toLocaleString(i18n.language, { day: "numeric", month: "short", year: "numeric", hour: "2-digit", minute: "2-digit" })}
                                        </span>
                                        <span className="text-sm font-semibold text-slate-800 dark:text-slate-200">
                                            Total: Rp {Number(order.subtotal ?? 0).toLocaleString("id-ID")}
                                        </span>
                                    </div>
                                </div>
                            </div>
                        );
                    })}
                </div>
            ) : (
                <div className="flex flex-col items-center justify-center py-16 bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-800">
                    <div className="w-16 h-16 rounded-full bg-slate-100 dark:bg-slate-800 flex items-center justify-center mb-4">
                        <IconDatabaseOff size={32} className="text-slate-400" strokeWidth={1.5} />
                    </div>
                    <h3 className="text-lg font-medium text-slate-800 dark:text-slate-200 mb-1">
                        Tidak Ada Pesanan
                    </h3>
                    <p className="text-sm text-slate-500 dark:text-slate-400">
                        Pesanan dari pelanggan akan muncul di sini.
                    </p>
                </div>
            )}

            {moveOrder && <MoveTableModal order={moveOrder} onClose={() => setMoveOrder(null)} />}
            <Modal show={Boolean(rejecting?.open)} title={t("dine.reject.title")} maxWidth="md" onClose={closeReject}>
                <form onSubmit={submitReject} className="space-y-4">
                    <Input
                        label={t("dine.reject.reason")}
                        value={rejecting?.reason ?? ""}
                        onChange={(e) => setRejecting({ ...rejecting, reason: e.target.value })}
                    />
                    <div className="flex justify-end gap-2">
                        <button type="button" onClick={closeReject} className="inline-flex items-center justify-center rounded-xl px-4 py-2.5 text-sm font-medium transition-colors border border-slate-200 text-slate-700 hover:bg-slate-100 dark:border-slate-700 dark:text-slate-300 dark:hover:bg-slate-800">{t("common.buttons.cancel")}</button>
                        <button type="submit" className="inline-flex items-center justify-center rounded-xl px-4 py-2.5 text-sm font-medium transition-colors bg-danger-600 text-white hover:bg-danger-700">{t("dine.reject.confirm")}</button>
                    </div>
                </form>
            </Modal>
            {confirmDialog}
        </>
    );
}

Index.layout = (page) => <DashboardLayout children={page} />;
