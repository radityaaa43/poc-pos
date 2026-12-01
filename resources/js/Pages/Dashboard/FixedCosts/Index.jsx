import React, { useEffect, useState } from "react";
import { Head, router, useForm, usePage } from "@inertiajs/react";
import { useTranslation } from "react-i18next";
import toast from "react-hot-toast";
import { IconPlus } from "@tabler/icons-react";
import DashboardLayout from "@/Layouts/DashboardLayout";
import Input from "@/Components/Dashboard/Input";
import Modal from "@/Components/Dashboard/Modal";
import Pagination from "@/Components/Dashboard/Pagination";
import Select from "@/Components/Dashboard/Select";
import { SkeletonTable } from "@/Components/Dashboard/Skeleton";
import ActionModal, { ACTION_LABELS } from "./ActionModal";
import { PRIMARY, SECONDARY } from "./buttons";

const TONES = {
    active: "bg-success-100 text-success-700 dark:bg-success-900/40 dark:text-success-300",
    ended: "bg-slate-100 text-slate-700 dark:bg-slate-800 dark:text-slate-300",
    cancelled: "bg-danger-100 text-danger-700 dark:bg-danger-900/40 dark:text-danger-300",
};

const BLANK = { outlet_id: "", name: "", monthly_amount: "", start_month: "", end_month: "" };

// Which row flag allows which action.
const ALLOWED = { "change-amount": "can_change", end: "can_end", cancel: "can_cancel" };

const rupiah = (value) => Number(value).toLocaleString("id-ID", { style: "currency", currency: "IDR", minimumFractionDigits: 0 });

export default function Index({ costs, filters, outlets, minStartMonth, currentMonth }) {
    const { t, i18n } = useTranslation();
    const { flash } = usePage().props;
    const [loading, setLoading] = useState(false);
    const [adding, setAdding] = useState(false);
    const [action, setAction] = useState(null);
    const form = useForm(BLANK);
    // Months arrive as Y-m; formatted in UTC so no time zone moves them to the month before.
    const monthName = new Intl.DateTimeFormat(i18n.language === "en" ? "en-GB" : "id-ID", { month: "long", year: "numeric", timeZone: "UTC" });
    const month = (value) => monthName.format(new Date(`${value}-01T00:00:00Z`));

    useEffect(() => {
        if (flash?.success) toast.success(flash.success);
        if (flash?.error) toast.error(flash.error);
    }, [flash]);

    const filter = (key, value) =>
        router.get(route("fixed-costs.index"), { ...filters, [key]: value }, {
            preserveState: true,
            replace: true,
            onStart: () => setLoading(true),
            onFinish: () => setLoading(false),
        });

    const close = () => {
        setAdding(false);
        form.reset();
        form.clearErrors();
    };
    const submit = (event) => {
        event.preventDefault();
        form.post(route("fixed-costs.store"), { preserveScroll: true, onSuccess: close });
    };
    const field = (key) => ({
        id: `fixed_cost_${key}`,
        value: form.data[key],
        onChange: (e) => form.setData(key, e.target.value),
    });

    const addButton = (
        <button type="button" onClick={() => setAdding(true)} className={PRIMARY}>
            <IconPlus size={18} /> {t("fixedCosts.add")}
        </button>
    );

    return (
        <>
            <Head title={t("fixedCosts.title")} />
            <div className="mb-6 flex flex-wrap items-center justify-between gap-3">
                <h1 className="text-2xl font-bold text-slate-900 dark:text-white">{t("fixedCosts.title")}</h1>
                {costs.data.length > 0 && addButton}
            </div>

            <div className="mb-4 grid gap-3 rounded-2xl border border-slate-200 bg-white p-4 dark:border-slate-800 dark:bg-slate-900 md:grid-cols-2">
                <Select id="outlet_id" label={t("fixedCosts.outlet")} value={filters.outlet_id ?? ""} onChange={(e) => filter("outlet_id", e.target.value)}>
                    <option value="">{t("fixedCosts.allOutlets")}</option>
                    {outlets.map((outlet) => (
                        <option key={outlet.id} value={outlet.id}>{outlet.code} — {outlet.name}</option>
                    ))}
                </Select>
                <Select id="status" label={t("fixedCosts.status")} value={filters.status ?? ""} onChange={(e) => filter("status", e.target.value)}>
                    <option value="">{t("fixedCosts.allStatuses")}</option>
                    {Object.keys(TONES).map((status) => (
                        <option key={status} value={status}>{t(`fixedCosts.statuses.${status}`)}</option>
                    ))}
                </Select>
            </div>

            {loading ? (
                <SkeletonTable rows={5} cols={5} />
            ) : costs.data.length === 0 ? (
                <div className="flex flex-col items-center gap-4 rounded-2xl border border-slate-200 bg-white p-10 text-slate-600 dark:border-slate-800 dark:bg-slate-900 dark:text-slate-300">
                    <p>{t("fixedCosts.empty")}</p>
                    {addButton}
                </div>
            ) : (
                <ul className="space-y-3">
                    {costs.data.map((cost) => (
                        <li key={cost.id} className="flex flex-wrap items-center gap-x-4 gap-y-1 rounded-2xl border border-slate-200 bg-white p-4 text-sm text-slate-700 dark:border-slate-800 dark:bg-slate-900 dark:text-slate-300">
                            <span className="font-semibold">{cost.name}</span>
                            <span>{cost.outlet}</span>
                            <span className="font-semibold">{t("fixedCosts.perMonth", { amount: rupiah(cost.monthly_amount) })}</span>
                            <span>
                                {cost.end_month
                                    ? t("fixedCosts.period", { start: month(cost.start_month), end: month(cost.end_month) })
                                    : t("fixedCosts.periodOpen", { start: month(cost.start_month) })}
                            </span>
                            <span className={`rounded-full px-2 py-0.5 text-xs font-medium ${TONES[cost.status]}`}>{t(`fixedCosts.statuses.${cost.status}`)}</span>
                            {cost.cancel_reason && <span>{t("fixedCosts.reasonShown", { reason: cost.cancel_reason })}</span>}
                            <span className="ml-auto flex flex-wrap gap-2">
                                {Object.entries(ALLOWED)
                                    .filter(([, flag]) => cost[flag])
                                    .map(([type]) => (
                                        <button key={type} type="button" onClick={() => setAction({ type, cost })} className={SECONDARY}>
                                            {t(ACTION_LABELS[type])}
                                        </button>
                                    ))}
                            </span>
                        </li>
                    ))}
                </ul>
            )}

            <Modal show={adding} onClose={close} title={t("fixedCosts.add")}>
                {/* noValidate: the server's translated messages answer, not the browser's own bubbles. */}
                <form onSubmit={submit} noValidate className="space-y-4">
                    <Input {...field("name")} label={t("fixedCosts.name")} type="text" maxLength={100} errors={form.errors.name} />
                    <Select {...field("outlet_id")} label={t("fixedCosts.outlet")} error={form.errors.outlet_id}>
                        <option value="">{t("fixedCosts.chooseOutlet")}</option>
                        {outlets.map((outlet) => (
                            <option key={outlet.id} value={outlet.id}>{outlet.code} — {outlet.name}</option>
                        ))}
                    </Select>
                    <Input {...field("monthly_amount")} label={t("fixedCosts.amount")} type="number" inputMode="numeric" min="1" max="1000000000" errors={form.errors.monthly_amount} />
                    <Input {...field("start_month")} label={t("fixedCosts.startMonth")} type="month" min={minStartMonth} placeholder="YYYY-MM" errors={form.errors.start_month} />
                    <Input {...field("end_month")} label={t("fixedCosts.endMonth")} type="month" min={form.data.start_month || minStartMonth} placeholder="YYYY-MM" errors={form.errors.end_month} />
                    <div className="flex justify-end gap-2">
                        <button type="button" onClick={close} className={SECONDARY}>
                            {t("common.buttons.cancel")}
                        </button>
                        <button type="submit" disabled={form.processing} className={PRIMARY}>
                            {t("common.buttons.save")}
                        </button>
                    </div>
                </form>
            </Modal>
            {action && (
                <ActionModal {...action} currentMonth={currentMonth} minStartMonth={minStartMonth} onClose={() => setAction(null)} />
            )}
            <Pagination links={costs.links} />
        </>
    );
}

Index.layout = (page) => <DashboardLayout children={page} />;
