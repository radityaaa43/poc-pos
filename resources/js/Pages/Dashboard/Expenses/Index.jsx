import React, { useEffect, useState } from "react";
import { Head, router, useForm, usePage } from "@inertiajs/react";
import { useTranslation } from "react-i18next";
import toast from "react-hot-toast";
import DashboardLayout from "@/Layouts/DashboardLayout";
import Button from "@/Components/Dashboard/Button";
import Input from "@/Components/Dashboard/Input";
import Modal from "@/Components/Dashboard/Modal";
import Pagination from "@/Components/Dashboard/Pagination";
import Select from "@/Components/Dashboard/Select";
import { SkeletonTable } from "@/Components/Dashboard/Skeleton";
import { formatCurrency } from "@/Pages/Dashboard/Reports/Insights/format";
import { useAuthorization } from "@/Utils/authorization";

const STATUSES = ["recorded", "voided"];
const CARD = "rounded-2xl border border-slate-200 bg-white p-4 text-slate-700 dark:border-slate-800 dark:bg-slate-900 dark:text-slate-300";

// The field components print the message under the field; the role makes a screen reader announce it.
const announced = (message) => message && <span role="alert">{message}</span>;

function RecordForm({ outletId, categories, today, minDate, loading }) {
    const { t } = useTranslation();
    // One key per record, kept across refusals and retries, so a double submit records once.
    const [firstKey] = useState(() => crypto.randomUUID());
    const { data, setData, transform, post, processing, errors } = useForm({
        expense_date: today,
        category: "",
        amount: "",
        note: "",
        client_key: firstKey,
    });
    transform((values) => ({ ...values, outlet_id: outletId }));

    const submit = (event) => {
        event.preventDefault();
        post(route("expenses.store"), {
            preserveScroll: true,
            onSuccess: (page) => {
                // A redirect that only flashes an error lands here too: the next record starts after a saved one.
                if (!page.props.flash?.success) return;
                setData((values) => ({ ...values, category: "", amount: "", note: "", client_key: crypto.randomUUID() }));
            },
        });
    };

    return (
        <form onSubmit={submit} noValidate className={`${CARD} mb-4 space-y-4`}>
            <h2 className="text-lg font-semibold text-slate-900 dark:text-white">{t("expenses.formTitle")}</h2>
            {(errors.outlet_id || errors.client_key) && (
                <p role="alert" className="text-sm text-danger-600 dark:text-danger-400">{errors.outlet_id || errors.client_key}</p>
            )}
            <div className="grid gap-4 md:grid-cols-2">
                <Input type="date" label={t("expenses.date")} min={minDate} max={today} errors={announced(errors.expense_date)} value={data.expense_date} onChange={(e) => setData("expense_date", e.target.value)} />
                <Select id="expense_category" label={t("expenses.category")} error={announced(errors.category)} value={data.category} onChange={(e) => setData("category", e.target.value)}>
                    <option value="">{t("expenses.chooseCategory")}</option>
                    {categories.map((category) => (
                        <option key={category} value={category}>{t(`expenses.categories.${category}`)}</option>
                    ))}
                </Select>
                <Input type="number" inputMode="numeric" min="1" max="1000000000" step="1" label={t("expenses.amount")} errors={announced(errors.amount)} value={data.amount} onChange={(e) => setData("amount", e.target.value)} />
                <Input type="text" maxLength={255} label={t("expenses.note")} errors={announced(errors.note)} value={data.note} onChange={(e) => setData("note", e.target.value)} />
            </div>
            <p className="text-sm text-slate-600 dark:text-slate-400">{t("expenses.notice")}</p>
            {/* Blocked while the outlet changes too, else the record would go to the outlet just left. */}
            <Button type="submit" label={t("expenses.submit")} disabled={processing || loading} aria-busy={processing} className="min-h-11 bg-primary-500 text-white hover:bg-primary-600 disabled:opacity-60" />
        </form>
    );
}

// A record is never edited or deleted: it is voided with a reason (AC-04).
function VoidModal({ expense, onClose }) {
    const { t } = useTranslation();
    const { data, setData, post, processing, errors } = useForm({ reason: "" });

    const submit = (event) => {
        event.preventDefault();
        // A refusal (someone else voided it first) keeps the modal open; the list behind it reloads.
        post(route("expenses.void", expense.id), { preserveScroll: true, onSuccess: onClose });
    };

    return (
        <Modal show onClose={onClose} title={t("expenses.voidTitle")}>
            <form onSubmit={submit} noValidate className="space-y-4">
                <div>
                    <label htmlFor="void_reason" className="block text-sm font-medium text-slate-700 dark:text-slate-300">{t("expenses.reason")}</label>
                    <textarea id="void_reason" aria-invalid={Boolean(errors.reason)} aria-describedby={errors.reason || errors.expense ? "void_reason_error" : undefined} value={data.reason} maxLength={500} onChange={(e) => setData("reason", e.target.value)} className="mt-1 w-full rounded-xl border border-slate-300 px-3 py-2 dark:border-slate-600 dark:bg-slate-800 dark:text-white" />
                </div>
                {(errors.reason || errors.expense) && (
                    <p id="void_reason_error" role="alert" className="text-sm text-danger-700 dark:text-danger-400">{errors.expense || errors.reason}</p>
                )}
                <div className="flex justify-end gap-2">
                    <button type="button" onClick={onClose} className="min-h-11 rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 dark:border-slate-600 dark:text-slate-200">{t("common.buttons.cancel")}</button>
                    <button type="submit" disabled={processing || !data.reason.trim()} aria-busy={processing} className="min-h-11 rounded-lg bg-primary-500 px-4 py-2 text-sm font-medium text-white hover:bg-primary-600 disabled:opacity-50">{t("expenses.voidConfirm")}</button>
                </div>
            </form>
        </Modal>
    );
}

export default function Index({ expenses, total, outlets, outletId, month, filters, categories, today, minDate }) {
    const { t, i18n } = useTranslation();
    const { flash } = usePage().props;
    const { can } = useAuthorization();
    const [loading, setLoading] = useState(false);
    // The record being voided; the modal's own state starts empty for each one.
    const [voiding, setVoiding] = useState(null);
    const locale = i18n.language === "en" ? "en-GB" : "id-ID";
    // A plain day (Y-m-d) is formatted in UTC, so the browser zone never shifts it.
    const day = new Intl.DateTimeFormat(locale, { dateStyle: "medium", timeZone: "UTC" });
    const moment = new Intl.DateTimeFormat(locale, { dateStyle: "medium", timeStyle: "short" });

    useEffect(() => {
        if (flash?.success) toast.success(flash.success);
        if (flash?.error) toast.error(flash.error);
    }, [flash]);

    const filter = (key, value) =>
        router.get(route("expenses.index"), { outlet_id: outletId, month, ...filters, [key]: value }, {
            preserveState: true,
            replace: true,
            onStart: () => setLoading(true),
            onFinish: () => setLoading(false),
        });

    return (
        <>
            <Head title={t("expenses.title")} />
            <div className="mb-6">
                <h1 className="text-2xl font-bold text-slate-900 dark:text-white">{t("expenses.title")}</h1>
                <p className="text-sm text-slate-500 dark:text-slate-400">{t("expenses.subtitle")}</p>
            </div>

            {outlets.length === 0 ? (
                <p className={CARD}>{t("expenses.noOutlet")}</p>
            ) : (
                <>
                    <div className={`${CARD} mb-4 grid gap-3 md:grid-cols-2 xl:grid-cols-4`}>
                        <Select id="outlet_id" label={t("expenses.outlet")} value={outletId} onChange={(e) => filter("outlet_id", e.target.value)}>
                            {outlets.map((outlet) => (
                                <option key={outlet.id} value={outlet.id}>{outlet.name}</option>
                            ))}
                        </Select>
                        {/* Uncontrolled: a half-typed month must not snap back while the list reloads. */}
                        <Input type="month" label={t("expenses.month")} defaultValue={month} onChange={(e) => e.target.value && filter("month", e.target.value)} />
                        <Select id="category" label={t("expenses.category")} value={filters.category ?? ""} onChange={(e) => filter("category", e.target.value)}>
                            <option value="">{t("expenses.allCategories")}</option>
                            {categories.map((category) => (
                                <option key={category} value={category}>{t(`expenses.categories.${category}`)}</option>
                            ))}
                        </Select>
                        <Select id="status" label={t("expenses.status")} value={filters.status ?? ""} onChange={(e) => filter("status", e.target.value)}>
                            <option value="">{t("expenses.allStatuses")}</option>
                            {STATUSES.map((status) => (
                                <option key={status} value={status}>{t(`expenses.statuses.${status}`)}</option>
                            ))}
                        </Select>
                    </div>

                    <dl className={`${CARD} mb-4`}>
                        <dt className="text-sm">{t("expenses.total")}</dt>
                        <dd className="text-2xl font-bold text-slate-900 dark:text-white">{formatCurrency(total)}</dd>
                    </dl>

                    {can("expenses-record") && (
                        <RecordForm outletId={outletId} categories={categories} today={today} minDate={minDate} loading={loading} />
                    )}

                    {loading ? (
                        <SkeletonTable rows={5} cols={5} />
                    ) : expenses.data.length === 0 ? (
                        <p className={`${CARD} text-center`}>{t("expenses.empty")}</p>
                    ) : (
                        <ul className="space-y-3">
                            {expenses.data.map((expense) => (
                                <li key={expense.id} className={`${CARD} space-y-1 text-sm`}>
                                    <div className="flex flex-wrap items-center gap-x-4 gap-y-1">
                                        <span className="font-semibold">{day.format(new Date(expense.expense_date))}</span>
                                        <span>{t(`expenses.categories.${expense.category}`)}</span>
                                        <span className="font-semibold">{formatCurrency(expense.amount)}</span>
                                        <span className="rounded-full bg-slate-100 px-2 py-0.5 text-xs font-medium text-slate-700 dark:bg-slate-800 dark:text-slate-300">{t(`expenses.statuses.${expense.status}`)}</span>
                                    </div>
                                    {expense.note && <p className="break-words">{expense.note}</p>}
                                    <p className="text-xs text-slate-500 dark:text-slate-400">
                                        {t("expenses.recordedBy", { name: expense.creator?.name ?? "-" })} · {moment.format(new Date(expense.created_at))}
                                    </p>
                                    {expense.status === "voided" && (
                                        <p className="break-words">
                                            {t("expenses.voidedBy", { date: day.format(new Date(expense.voided_on)), name: expense.voider?.name ?? "-", reason: expense.void_reason })}
                                        </p>
                                    )}
                                    {expense.status === "recorded" && can("expenses-void") && (
                                        <button type="button" onClick={() => setVoiding(expense)} className="min-h-11 rounded-lg border border-danger-300 px-3 py-2 text-sm font-medium text-danger-700 hover:bg-danger-50 dark:border-danger-700 dark:text-danger-400">
                                            {t("expenses.void")}
                                        </button>
                                    )}
                                </li>
                            ))}
                        </ul>
                    )}
                    {/* Mounted only with pages: Pagination calls a hook after its early return. */}
                    {expenses.links.length > 3 && <Pagination links={expenses.links} />}
                    {voiding && <VoidModal expense={voiding} onClose={() => setVoiding(null)} />}
                </>
            )}
        </>
    );
}

Index.layout = (page) => <DashboardLayout children={page} />;
