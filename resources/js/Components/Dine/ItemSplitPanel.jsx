import React, { useEffect, useState } from "react";
import axios from "axios";
import { router } from "@inertiajs/react";
import toast from "react-hot-toast";
import { useTranslation } from "react-i18next";

const fmt = (value) => Number(value || 0).toLocaleString("id-ID", { style: "currency", currency: "IDR", minimumFractionDigits: 0 });

const SOURCE_LABELS = { qr: "sourceQr", pos: "sourcePos", add_on: "sourceAddOn" };

// The request body: whole units per line, one entry per part; the server computes every amount.
const assignmentBody = (parts) => ({
    type: "item",
    parts: parts.map((part) => ({
        items: Object.entries(part)
            .filter(([, qty]) => qty > 0)
            .map(([id, qty]) => ({ transaction_detail_id: Number(id), qty })),
    })),
});

/** Assign every owed unit to a part, and show the server's preview of the amounts (#428, AC-07). */
export default function ItemSplitPanel({ table, lines = [], onClose }) {
    const { t } = useTranslation();
    const [parts, setParts] = useState([{}, {}]);
    const [active, setActive] = useState(0);
    const [preview, setPreview] = useState(null);
    const [loading, setLoading] = useState(false);
    const [busy, setBusy] = useState(false);

    const owed = (id) => lines.find((line) => line.transaction_detail_id === id)?.qty ?? 0;
    const assigned = (id) => parts.reduce((sum, part) => sum + (part[id] ?? 0), 0);
    const inPart = (part) => Object.entries(part).filter(([, qty]) => qty > 0);
    const unassigned = lines.reduce((sum, line) => sum + Math.max(0, line.qty - assigned(line.transaction_detail_id)), 0);
    const emptyPart = parts.some((part) => inPart(part).length === 0);
    // The preview needs a non-empty part for each assignment; an empty part would only be refused.
    const canPreview = lines.length > 0 && !emptyPart;

    useEffect(() => {
        if (!canPreview) {
            setPreview(null);
            setLoading(false);
            return undefined;
        }

        let stopped = false;
        setLoading(true);
        // 250 ms after the last tap; the shown numbers stay until the answer replaces them.
        const timer = setTimeout(() => {
            axios
                .post(route("dine.table-bill.preview-items", table.id), assignmentBody(parts))
                .then(({ data }) => !stopped && setPreview(data))
                .catch(({ response }) => {
                    if (!stopped) toast.error(Object.values(response?.data?.errors ?? {})[0] ?? t("dine.tableBill.payFailed"));
                })
                .finally(() => !stopped && setLoading(false));
        }, 250);

        return () => {
            stopped = true;
            clearTimeout(timer);
        };
    }, [parts, canPreview, table.id, t]);

    const assign = (id, next) => {
        const current = parts[active][id] ?? 0;
        const max = Math.max(0, owed(id) - (assigned(id) - current));
        const qty = Math.min(Math.max(Number(next) || 0, 0), max);
        setParts((prev) => prev.map((part, index) => (index === active ? { ...part, [id]: qty } : part)));
    };

    const addPart = () => {
        if (parts.length >= 20) return;
        setParts((prev) => [...prev, {}]);
        setActive(parts.length);
    };

    const removePart = (index) => {
        if (parts.length <= 2 || inPart(parts[index]).length > 0) return;
        setParts((prev) => prev.filter((_, at) => at !== index));
        setActive((at) => (at > index ? at - 1 : Math.min(at, parts.length - 2)));
    };

    const canCreate = !emptyPart && unassigned === 0 && lines.length > 0;
    const reason = unassigned > 0 ? "reasonIncomplete" : emptyPart ? "reasonEmptyPart" : null;

    const create = () => {
        if (!canCreate || busy) return;
        setBusy(true);
        router.post(route("dine.table-bill.split", table.id), assignmentBody(parts), {
            preserveScroll: true,
            onError: (errors) => toast.error(Object.values(errors ?? {})[0] ?? t("dine.tableBill.payFailed")),
            onSuccess: () => onClose?.(),
            onFinish: () => setBusy(false),
        });
    };

    return (
        <section data-testid="item-split-panel" className="space-y-4 p-4 text-sm">
            <div className="flex items-center justify-between">
                <h2 className="text-base font-semibold text-slate-800 dark:text-slate-100">{t("dine.tableBill.itemSplit.title")}</h2>
                <button
                    type="button"
                    onClick={onClose}
                    className="rounded-lg border border-slate-200 px-3 py-1 text-sm text-slate-600 dark:border-slate-700 dark:text-slate-300"
                >
                    {t("dine.tableBill.cancel")}
                </button>
            </div>

            <div className="flex flex-wrap items-center gap-2">
                {parts.map((part, index) => (
                    <span key={index} className="flex items-center">
                        <button
                            type="button"
                            data-testid={`part-chip-${index + 1}`}
                            aria-pressed={index === active}
                            onClick={() => setActive(index)}
                            className={`min-h-11 rounded-lg px-3 font-medium ${
                                index === active
                                    ? "bg-primary-600 text-white"
                                    : "border border-slate-200 text-slate-600 dark:border-slate-700 dark:text-slate-300"
                            }`}
                        >
                            {t("dine.tableBill.part", { number: index + 1 })}
                        </button>
                        {parts.length > 2 && inPart(part).length === 0 && (
                            <button
                                type="button"
                                data-testid={`remove-part-${index + 1}`}
                                aria-label={`${t("dine.tableBill.part", { number: index + 1 })} ×`}
                                onClick={() => removePart(index)}
                                className="min-h-11 min-w-6 text-slate-500 dark:text-slate-400"
                            >
                                ×
                            </button>
                        )}
                    </span>
                ))}
                <button
                    type="button"
                    data-testid="add-part"
                    aria-label={t("dine.tableBill.itemSplit.addGuest")}
                    disabled={parts.length >= 20}
                    onClick={addPart}
                    className="min-h-11 min-w-11 rounded-lg border border-slate-300 text-lg text-slate-600 disabled:opacity-40 dark:border-slate-700 dark:text-slate-300"
                >
                    +
                </button>
            </div>

            <p className="font-medium text-slate-600 dark:text-slate-300">
                {t("dine.tableBill.itemSplit.activePart", { number: active + 1 })}
            </p>

            <ul className="divide-y divide-slate-100 dark:divide-slate-800">
                {lines.map((line) => {
                    const id = line.transaction_detail_id;
                    const qty = parts[active][id] ?? 0;
                    const left = Math.max(0, line.qty - assigned(id));
                    const max = Math.max(0, line.qty - (assigned(id) - qty));

                    return (
                        <li key={id} data-testid={`line-${id}`} className="flex flex-wrap items-center gap-2 py-2">
                            <span className="font-medium text-slate-700 dark:text-slate-200">{line.name}</span>
                            {line.source && (
                                <span className="rounded-full bg-slate-100 px-2 py-0.5 text-xs text-slate-600 dark:bg-slate-800 dark:text-slate-300">
                                    {SOURCE_LABELS[line.source] ? t(`dine.tableBill.itemSplit.${SOURCE_LABELS[line.source]}`) : line.source}
                                </span>
                            )}
                            <span className="text-slate-500 dark:text-slate-400">{line.qty}</span>

                            <span className="flex items-center gap-1">
                                <button
                                    type="button"
                                    data-testid={`qty-minus-${id}`}
                                    aria-label={`− ${line.name}`}
                                    disabled={qty === 0}
                                    onClick={() => assign(id, qty - 1)}
                                    className="min-h-11 min-w-11 rounded-lg border border-slate-200 text-slate-600 disabled:opacity-40 dark:border-slate-700 dark:text-slate-300"
                                >
                                    −
                                </button>
                                <span data-testid={`qty-${id}`} className="min-w-6 text-center font-semibold text-slate-800 dark:text-slate-100">
                                    {qty}
                                </span>
                                <button
                                    type="button"
                                    data-testid={`qty-plus-${id}`}
                                    aria-label={`+ ${line.name}`}
                                    disabled={qty >= max}
                                    onClick={() => assign(id, qty + 1)}
                                    className="min-h-11 min-w-11 rounded-lg border border-slate-200 text-slate-600 disabled:opacity-40 dark:border-slate-700 dark:text-slate-300"
                                >
                                    +
                                </button>
                            </span>

                            <span data-testid={`left-${id}`} className="text-xs text-slate-500 dark:text-slate-400">
                                {left > 0 ? t("dine.tableBill.itemSplit.unassigned", { n: left }) : t("dine.tableBill.itemSplit.allAssigned")}
                            </span>
                            {left > 0 && (
                                <button
                                    type="button"
                                    data-testid={`assign-rest-${id}`}
                                    onClick={() => assign(id, max)}
                                    className="rounded-lg border border-primary-500 px-2 py-1 text-xs font-medium text-primary-700 dark:text-primary-300"
                                >
                                    {t("dine.tableBill.itemSplit.remainingToPart")}
                                </button>
                            )}
                        </li>
                    );
                })}
            </ul>

            {preview?.parts?.length > 0 && (
                <div
                    data-testid="item-split-preview"
                    aria-busy={loading}
                    className={`space-y-3 transition-opacity ${loading ? "opacity-60" : ""}`}
                >
                    {preview.parts.map((part) => (
                        <div key={part.position} data-testid={`part-card-${part.position}`} className="rounded-lg border border-slate-200 p-3 dark:border-slate-700">
                            <p className="font-medium text-slate-700 dark:text-slate-200">{t("dine.tableBill.part", { number: part.position })}</p>
                            <ul className="text-slate-600 dark:text-slate-300">
                                {part.items.map((item) => (
                                    <li key={item.transaction_detail_id}>
                                        {item.qty} × {item.name}
                                    </li>
                                ))}
                            </ul>
                            <div className="mt-2 flex justify-between text-slate-600 dark:text-slate-300">
                                <span>{t("dine.tableBill.itemSplit.subtotal")}</span>
                                <span>{fmt(part.subtotal)}</span>
                            </div>
                            {part.discount_share !== 0 && (
                                <div data-testid="bill-discount" className="flex justify-between text-slate-600 dark:text-slate-300">
                                    {/* A negative share is a bill-level discount; a positive one is a service charge or tax. */}
                                    <span>
                                        {part.discount_share > 0
                                            ? t("dine.tableBill.itemSplit.billDiscount")
                                            : t("dine.tableBill.itemSplit.charges")}
                                    </span>
                                    <span>{fmt(Math.abs(part.discount_share))}</span>
                                </div>
                            )}
                            <div className="flex justify-between font-semibold text-slate-800 dark:text-slate-100">
                                <span>{t("dine.tableBill.itemSplit.total")}</span>
                                <span>{fmt(part.total)}</span>
                            </div>
                        </div>
                    ))}
                </div>
            )}

            <div className="flex flex-col items-end gap-1">
                <button
                    type="button"
                    data-testid="create-item-split"
                    disabled={!canCreate || busy}
                    onClick={create}
                    className="min-h-11 rounded-lg bg-primary-600 px-4 font-semibold text-white hover:bg-primary-700 disabled:cursor-not-allowed disabled:opacity-60"
                >
                    {t("dine.tableBill.itemSplit.create")}
                </button>
                {reason && <p className="text-xs text-rose-700">{t(`dine.tableBill.itemSplit.${reason}`)}</p>}
            </div>
        </section>
    );
}
