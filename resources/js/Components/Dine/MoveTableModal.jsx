import React, { useEffect, useState } from "react";
import axios from "axios";
import { router } from "@inertiajs/react";
import { useTranslation } from "react-i18next";
import toast from "react-hot-toast";
import TableStatusBadge from "@/Components/Dine/TableStatusBadge";
import { useOnlineStatus } from "@/Context/OnlineStatusContext";

/** Move an order and its add-ons to another table (REQ-009 J4, AC-13, AC-21). */
export default function MoveTableModal({ order, onClose }) {
    const { t } = useTranslation();
    const online = useOnlineStatus();
    const [tables, setTables] = useState(null);
    const [failed, setFailed] = useState(false);
    const [target, setTarget] = useState(null);
    const [submitting, setSubmitting] = useState(false);

    const load = () => {
        let active = true;
        setTables(null);
        setFailed(false);
        axios
            .get(route("dine-orders.move-targets", order.id))
            .then(({ data }) => active && setTables(data.tables ?? []))
            .catch(() => active && setFailed(true));

        return () => {
            active = false;
        };
    };

    useEffect(load, [order.id]);

    const confirm = () => {
        if (submitting) return;
        if (!online) {
            toast.error(t("dine.move.offline"));
            return;
        }
        if (!target) return;

        setSubmitting(true);
        router.post(
            route("dine-orders.move", order.id),
            { table_id: target.id, from_table_id: order.dine_table_id },
            {
                preserveScroll: true,
                onSuccess: () => {
                    toast.success(t("dine.move.success", { table: target.name }));
                    onClose();
                },
                onError: (errors) => toast.error(Object.values(errors ?? {})[0] ?? t("dine.move.failed")),
                onFinish: () => setSubmitting(false),
            },
        );
    };

    return (
        <div className="fixed inset-0 z-50 flex items-end justify-center bg-slate-900/40 p-4 sm:items-center" role="dialog" aria-modal="true">
            <div className="w-full max-w-lg rounded-2xl bg-white shadow-xl dark:bg-slate-900">
                <div className="flex items-center justify-between border-b border-slate-200 px-4 py-3 dark:border-slate-700">
                    <h2 className="font-semibold text-slate-800 dark:text-slate-100">{t("dine.move.title")}</h2>
                    <button type="button" onClick={onClose} className="rounded-lg px-2 py-1 text-slate-500 dark:text-slate-400 hover:bg-slate-100 dark:hover:bg-slate-800">
                        {t("dine.move.cancel")}
                    </button>
                </div>

                <div className="max-h-[60vh] space-y-3 overflow-y-auto px-4 py-3">
                    <p className="text-sm text-slate-500 dark:text-slate-400">{t("dine.move.groupNote")}</p>

                    {failed && (
                        <div className="flex items-center justify-between rounded-lg bg-rose-50 px-3 py-2 text-sm text-rose-700 dark:bg-rose-900/30 dark:text-rose-300">
                            <span>{t("dine.move.loadFailed")}</span>
                            <button type="button" onClick={load} className="font-medium underline">
                                {t("dine.move.retry")}
                            </button>
                        </div>
                    )}

                    {tables === null && <p className="py-6 text-center text-sm text-slate-500 dark:text-slate-400">{t("dine.move.loading")}</p>}

                    {tables?.length === 0 && <p className="py-6 text-center text-sm text-slate-500 dark:text-slate-400">{t("dine.move.empty")}</p>}

                    <ul className="space-y-2">
                        {(tables ?? []).map((table) => (
                            <li key={table.id}>
                                <button
                                    type="button"
                                    data-testid={`move-target-${table.id}`}
                                    onClick={() => setTarget(table)}
                                    aria-pressed={target?.id === table.id}
                                    className={`w-full rounded-lg border px-3 py-2 text-left ${
                                        target?.id === table.id
                                            ? "border-primary-500 bg-primary-50 dark:bg-primary-900/30"
                                            : "border-slate-200 dark:border-slate-700"
                                    }`}
                                >
                                    <span className="flex items-center justify-between gap-2">
                                        <span className="text-sm font-medium text-slate-800 dark:text-slate-100">
                                            {table.name}
                                            {table.area_name ? <span className="ml-2 text-xs text-slate-600 dark:text-slate-400">{table.area_name}</span> : null}
                                        </span>
                                    </span>
                                    <TableStatusBadge status={table.status} openBills={table.open_bills} />
                                    {table.status === "occupied" && (
                                        <span className="mt-1 block text-xs text-slate-500 dark:text-slate-400">{t("dine.move.occupiedNote")}</span>
                                    )}
                                    {table.reservation && (
                                        <span className="mt-1 block text-xs text-amber-700 dark:text-amber-300">
                                            {t("dine.move.reserved", { name: table.reservation.guest_name })}
                                        </span>
                                    )}
                                </button>
                            </li>
                        ))}
                    </ul>
                </div>

                <div className="flex justify-end gap-2 border-t border-slate-200 px-4 py-3 dark:border-slate-700">
                    <button type="button" onClick={onClose} className="rounded-lg border border-slate-200 px-4 py-2 text-sm font-medium text-slate-600 dark:border-slate-700 dark:text-slate-300">
                        {t("dine.move.cancel")}
                    </button>
                    <button
                        type="button"
                        data-testid="move-confirm"
                        onClick={confirm}
                        disabled={!target || submitting}
                        className="rounded-lg bg-primary-600 px-4 py-2 text-sm font-semibold text-white hover:bg-primary-700 disabled:cursor-not-allowed disabled:opacity-60"
                    >
                        {t("dine.move.confirm")}
                    </button>
                </div>
            </div>
        </div>
    );
}
