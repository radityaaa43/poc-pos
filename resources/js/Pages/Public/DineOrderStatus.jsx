import React, { useEffect, useRef, useState } from "react";
import { Head, router } from "@inertiajs/react";
import { useTranslation } from "react-i18next";
import { IconCheck, IconClock, IconX, IconRefresh } from "@tabler/icons-react";
import GuestPayPanel, { mergePayment } from "@/Components/Dine/GuestPayPanel";
import { includedTaxLabel, taxLabel } from "@/Utils/billTotals";

const fmt = (v) => Number(v || 0).toLocaleString("id-ID", { style: "currency", currency: "IDR", minimumFractionDigits: 0 });

const PROGRESS_STEPS = ["Diterima", "Menunggu Pembayaran", "Sedang dibuat", "Siap", "Disajikan", "Selesai"];

// Statuses that can still change, so the page keeps polling.
const ACTIVE = ["submitted", "accepted", "preparing", "ready", "served"];

// Accepted and not finished: an add-on can be made from the order (#251). A completed one: see add_on_open (BR-13).
const CAN_ADD_ON = ["accepted", "preparing", "ready", "served"];

const STATUS_CONFIG = {
    submitted: { label: "Menunggu Konfirmasi", color: "bg-amber-100 text-amber-700", icon: IconClock, desc: "Pesanan Anda sedang menunggu konfirmasi dari staff." },
    // payment comes first: the kitchen starts only on a paid bill
    waiting_payment: { label: "Menunggu Pembayaran", color: "bg-amber-100 text-amber-700", icon: IconClock, desc: "Pesanan diterima. Silakan menuju kasir untuk membayar, setelah itu pesanan mulai dibuat." },
    accepted: { label: "Diterima", color: "bg-primary-100 text-primary-700", icon: IconCheck, desc: "Pembayaran diterima. Pesanan akan segera dibuat." },
    // pay later: the kitchen has the order before it is paid; its text depends on whether the guest can pay online
    accepted_pay_later: { label: "Diterima", color: "bg-primary-100 text-primary-700", icon: IconCheck },
    preparing: { label: "Sedang dibuat", color: "bg-primary-100 text-primary-700", icon: IconClock, desc: "Pesanan Anda sedang dibuat." },
    ready: { label: "Siap", color: "bg-primary-100 text-primary-700", icon: IconCheck, desc: "Pesanan Anda sudah siap." },
    served: { label: "Disajikan", color: "bg-primary-100 text-primary-700", icon: IconCheck, desc: "Pesanan sudah disajikan." },
    completed: { label: "Selesai", color: "bg-emerald-100 text-emerald-700", icon: IconCheck, desc: "Pesanan sudah selesai." },
    rejected: { label: "Ditolak", color: "bg-rose-100 text-rose-700", icon: IconX, desc: "Pesanan ditolak oleh staff." },
    cancelled: { label: "Dibatalkan", color: "bg-slate-100 text-slate-500", icon: IconX, desc: "Pesanan dibatalkan." },
};

export default function DineOrderStatus({ order, table, storeName, payment: pagePayment, bill: pageBill }) {
    const { t } = useTranslation();
    const [currentOrder, setCurrentOrder] = useState(order);
    const [refreshing, setRefreshing] = useState(false);
    const [payment, setPayment] = useState(() => mergePayment(null, pagePayment));
    // The bill lines (REQ-010): the estimate from the page load, then the figures stored at accept. A null poll never clears them.
    const [bill, setBill] = useState(pageBill ?? null);
    // The attempt whose QR this page already received or asked for (the page load carries it).
    const qrAsked = useRef(pagePayment?.payment_url ? pagePayment.attempt : null);

    // A charge this page did not start (another tab, say) arrives through the poll, which has no QR: ask for it once.
    const qrMissing = payment?.state === "pending" && payment.charge === payment.attempt && !payment.qr;
    const attempt = payment?.attempt;
    useEffect(() => {
        if (qrMissing && qrAsked.current !== attempt) {
            qrAsked.current = attempt;
            router.reload({ only: ["payment"], onSuccess: (page) => setPayment((shown) => mergePayment(shown, page.props.payment)) });
        }
    }, [qrMissing, attempt]);

    useEffect(() => {
        if (ACTIVE.includes(currentOrder.status)) {
            const interval = setInterval(async () => {
                setRefreshing(true);
                try {
                    const res = await fetch(route("dine-order.status-check", currentOrder.access_token), {
                        headers: { Accept: "application/json" },
                    });
                    const data = await res.json();
                    if (data.order) {
                        // status-check returns minimal scalar fields — merge so items/product rows from the initial render are kept
                        setCurrentOrder((prev) => ({ ...prev, ...data.order }));
                        // The order moved to another table (#430): reload the table so the name and add-on link follow.
                        if (data.order.dine_table_id && data.order.dine_table_id !== table.id) {
                            router.reload({ only: ["table"] });
                        }
                        setPayment((shown) => mergePayment(shown, data.payment));
                        // The poll carries no bill before accept, so keep the page load's estimate; a rejected order
                        // must clear it, because the estimate is not shown under "Ditolak".
                        if (data.bill) setBill(data.bill);
                        else if (data.order.status === 'rejected') setBill(null);
                        if (!ACTIVE.includes(data.order.status)) {
                            clearInterval(interval);
                        }
                    }
                } catch (_) {}
                setRefreshing(false);
            }, 5000);
            return () => clearInterval(interval);
        }
    }, [currentOrder.status, currentOrder.access_token, table.id]);

    // progress shown once the order is accepted: Diterima, Menunggu Pembayaran, Sedang dibuat, Siap, Disajikan, Selesai
    const unpaid = currentOrder.status === "accepted" && !currentOrder.is_paid;
    const payLater = unpaid && payment?.pay_later && payment.state !== "paid";
    const statusKey = payLater ? "accepted_pay_later" : unpaid ? "waiting_payment" : currentOrder.status;
    const stepIndex = { waiting_payment: 1, accepted_pay_later: 1, accepted: 1, preparing: 2, ready: 3, served: 4, completed: 5 }[statusKey];
    const status = STATUS_CONFIG[statusKey] ?? { label: currentOrder.status, color: "bg-slate-100 text-slate-600", icon: IconClock, desc: "" };
    const StatusIcon = status.icon;
    // The pay panel says what to do instead, unless the guest has to pay at the counter.
    let desc = statusKey === "waiting_payment" && payment && payment.state !== "counter" ? "" : status.desc;
    // A pay-later order is already being made, so with nothing to pay (a fully returned bill) it gets no pay-first text.
    if (unpaid && !payment && currentOrder.payment_option === "pay_later") desc = "";
    // The same answer the panel reads ("counter": no online payment), so the banner never offers what the panel cannot do.
    if (payLater) desc = t(payment.state === "counter" ? "dine.pay.payLaterAcceptedCounter" : "dine.pay.payLaterAcceptedOnline");

    // A tax-inclusive price already holds its PPN: that part is reported, never added again (#576).
    const includedTax = Number(bill?.tax_included || 0);
    const addedTax = Number(bill?.tax_total || 0) - includedTax;

    return (
        <>
            <Head title={`Status Pesanan — ${storeName}`} />
            <div className="min-h-screen bg-slate-50 flex flex-col items-center justify-center px-4 py-8 tabular-nums">
                <div className="w-full max-w-md bg-white rounded-2xl shadow-sm border border-slate-200 overflow-hidden">
                    <div className="bg-gradient-to-r from-primary-500 to-primary-700 px-6 py-5 text-white text-center">
                        <p className="text-sm opacity-80">PESANAN DINE-IN</p>
                        <p className="text-lg font-bold mt-1">Meja {table.name}</p>
                        <p className="text-xs opacity-80 mt-1">{storeName}</p>
                    </div>

                    <div className="p-6">
                        <div className={`flex items-center gap-3 p-4 rounded-xl ${status.color} mb-6`}>
                            <StatusIcon size={24} />
                            <div>
                                <p className="font-semibold" data-testid="dine-status">{status.label}</p>
                                <p className="text-sm opacity-80">{desc}</p>
                            </div>
                        </div>

                        {stepIndex !== undefined && (
                            <ol className="mb-6 grid grid-cols-3 gap-x-1 gap-y-3 sm:grid-cols-6 text-center text-[11px] leading-tight" aria-label="Progres pesanan">
                                {PROGRESS_STEPS.map((step, index) => (
                                    <li
                                        key={step}
                                        aria-current={index === stepIndex ? "step" : undefined}
                                        className={index <= stepIndex ? "font-semibold text-primary-700" : "text-slate-500"}
                                    >
                                        <span className={`mx-auto mb-1 block h-1.5 rounded-full ${index <= stepIndex ? "bg-primary-500" : "bg-slate-200"}`} />
                                        {step}
                                    </li>
                                ))}
                            </ol>
                        )}

                        <div className="space-y-2 mb-4">
                            {(currentOrder.items ?? []).map((item) => (
                                <div key={item.id} className="flex justify-between items-center py-2 border-b border-slate-100 last:border-0">
                                    <div className="flex items-center gap-2">
                                        <span className="w-6 h-6 rounded-full bg-slate-100 flex items-center justify-center text-xs font-medium text-slate-600">
                                            {item.qty}
                                        </span>
                                        <span className="text-sm text-slate-700">{item.product?.title ?? "Produk"}</span>
                                    </div>
                                    <span className="text-sm text-slate-600">
                                        {fmt(item.price)}
                                    </span>
                                </div>
                            ))}
                        </div>

                        {bill ? (
                            <dl className="space-y-1 pt-3 border-t border-slate-200 text-sm">
                                <div className="flex justify-between">
                                    <dt className="text-slate-600">{t("dine.bill.subtotal")}</dt>
                                    <dd className="tabular-nums text-slate-700">{fmt(bill.subtotal)}</dd>
                                </div>
                                {bill.service_charge > 0 && (
                                    <div className="flex justify-between">
                                        <dt className="text-slate-600">{t("dine.bill.serviceCharge")}</dt>
                                        <dd className="tabular-nums text-slate-700">{fmt(bill.service_charge)}</dd>
                                    </div>
                                )}
                                {addedTax > 0 && (
                                    <div className="flex justify-between">
                                        <dt className="text-slate-600">{taxLabel(bill, t, { withPpnRate: true })}</dt>
                                        <dd className="tabular-nums text-slate-700">+ {fmt(addedTax)}</dd>
                                    </div>
                                )}
                                <div className="flex justify-between items-center pt-2">
                                    <dt className="font-semibold text-slate-700">{t("dine.bill.total")}</dt>
                                    <dd className="font-bold text-lg text-primary-600 tabular-nums">{fmt(bill.grand_total)}</dd>
                                </div>
                            </dl>
                        ) : (
                            <div className="flex justify-between items-center pt-3 border-t border-slate-200">
                                <span className="font-semibold text-slate-700">Total</span>
                                <span className="font-bold text-lg text-primary-600">{fmt(currentOrder.subtotal)}</span>
                            </div>
                        )}
                        {includedTax > 0 && (
                            <p className="mt-2 text-xs text-slate-500">
                                {includedTaxLabel(bill, t)}: {fmt(includedTax)}
                            </p>
                        )}
                        {bill?.estimated && <p className="mt-2 text-xs text-slate-500">{t("dine.bill.estimateNote")}</p>}

                        <GuestPayPanel
                            token={currentOrder.access_token}
                            payment={payment}
                            onChange={(next) => {
                                // The pay answer carries this charge's QR, if the gateway gave one.
                                if (next?.payment_url) qrAsked.current = next.attempt;
                                setPayment((shown) => mergePayment(shown, next));
                            }}
                        />

                        {currentOrder.notes && (
                            <div className="mt-4 p-3 bg-slate-50 rounded-lg">
                                <p className="text-xs text-slate-500 mb-1">Catatan:</p>
                                <p className="text-sm text-slate-700">{currentOrder.notes}</p>
                            </div>
                        )}

                        <div className="mt-4 flex flex-col gap-2">
                            {(CAN_ADD_ON.includes(currentOrder.status) || currentOrder.add_on_open) && (
                                <a
                                    href={route("dine.menu", { token: table.token, add_on_to: currentOrder.access_token })}
                                    className="flex min-h-[44px] items-center justify-center rounded-xl bg-primary-500 px-4 font-semibold text-white hover:bg-primary-600 focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-500 focus-visible:ring-offset-2"
                                >
                                    {t("addOn.add")}
                                </a>
                            )}
                            <div className="flex items-center justify-between text-xs text-slate-500">
                                <span>No. Pesanan: {currentOrder.id}</span>
                                <button
                                    onClick={() => window.location.reload()}
                                    className="flex min-h-11 min-w-11 items-center justify-end gap-1 hover:text-slate-600 transition-colors"
                                >
                                    <IconRefresh size={12} className={refreshing ? "animate-spin" : ""} />
                                    Refresh
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </>
    );
}
