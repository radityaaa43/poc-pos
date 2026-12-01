import React, { useEffect } from "react";
import { Head, router, useForm, usePage } from "@inertiajs/react";
import { useTranslation } from "react-i18next";
import toast from "react-hot-toast";
import DashboardLayout from "@/Layouts/DashboardLayout";
import Input from "@/Components/Dashboard/Input";
import Select from "@/Components/Dashboard/Select";
import { computeFee } from "@/Utils/paymentFee";

// The live example is the fee on this amount.
const EXAMPLE_AMOUNT = 100000;

const rupiah = (value) =>
    Number(value).toLocaleString("id-ID", { style: "currency", currency: "IDR", minimumFractionDigits: 0 });

// Indonesians type "0,7"; the server reads "0.7".
const dotted = (value) => String(value).trim().replace(",", ".");

function MethodCard({ method, current, history, outletId, today }) {
    const { t, i18n } = useTranslation();
    const locale = i18n.language === "en" ? "en-GB" : "id-ID";
    const percent = (value) => new Intl.NumberFormat(locale, { maximumFractionDigits: 2 }).format(Number(value));
    const day = (value) =>
        new Intl.DateTimeFormat(locale, { dateStyle: "medium", timeZone: "UTC" }).format(new Date(`${value}T00:00:00Z`));
    const rate = (row) => t("paymentFees.rate", { percent: percent(row.rate_percent), fixed: rupiah(row.fixed_amount) });

    const { data, setData, post, processing, errors, reset, transform } = useForm({
        outlet_id: outletId,
        method,
        rate_percent: "",
        fixed_amount: "",
        effective_from: today,
    });

    const typed = dotted(data.rate_percent);
    const example =
        typed !== "" && Number.isFinite(Number(typed)) && Number(typed) >= 0 && Number(data.fixed_amount) >= 0
            ? computeFee(EXAMPLE_AMOUNT, typed, data.fixed_amount)
            : null;

    const submit = (event) => {
        event.preventDefault();
        // A rate needs the server: nothing is queued, and the typed values stay.
        const offline = () => toast.error(t("paymentFees.offline"));
        if (navigator.onLine === false) return offline();
        transform((values) => ({ ...values, rate_percent: dotted(values.rate_percent) }));
        post(route("payment-fees.store"), {
            preserveScroll: true,
            onSuccess: () => reset("rate_percent", "fixed_amount"),
            onError: (messages) => toast.error(Object.values(messages)[0]),
            onNetworkError: offline,
        });
    };

    const field = (name) => ({
        id: `${method}-${name}`,
        label: t(`paymentFees.${name}`),
        errors: errors[name],
        value: data[name],
        onChange: (event) => setData(name, event.target.value),
        required: true,
    });

    return (
        <section
            aria-labelledby={`${method}-title`}
            className="space-y-4 rounded-2xl border border-slate-200 bg-white p-5 text-sm text-slate-700 dark:border-slate-800 dark:bg-slate-900 dark:text-slate-300"
        >
            <div>
                <h2 id={`${method}-title`} className="text-lg font-semibold text-slate-900 dark:text-white">
                    {t(`paymentFees.methods.${method}`)}
                </h2>
                <p data-testid="current-rate">{current ? rate(current) : t("paymentFees.notSet")}</p>
            </div>

            <form onSubmit={submit} className="space-y-3">
                <fieldset disabled={processing} className="grid min-w-0 gap-3 sm:grid-cols-3">
                    <Input {...field("rate_percent")} type="text" inputMode="decimal" />
                    <Input {...field("fixed_amount")} type="number" min="0" max="1000000" step="1" />
                    <Input {...field("effective_from")} type="date" min={today} />
                </fieldset>
                {(errors.outlet_id || errors.method) && (
                    <p role="alert" className="text-xs text-danger-500 dark:text-danger-400">
                        {errors.outlet_id || errors.method}
                    </p>
                )}
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <p aria-live="polite">
                        {example === null
                            ? ""
                            : t("paymentFees.example", { amount: rupiah(EXAMPLE_AMOUNT), fee: rupiah(example) })}
                    </p>
                    <button
                        type="submit"
                        disabled={processing}
                        className="min-h-11 rounded-xl bg-primary-600 px-5 text-sm font-medium text-white hover:bg-primary-700 disabled:opacity-50"
                    >
                        {t("common.buttons.save")}
                    </button>
                </div>
            </form>

            {history.length > 0 && (
                <div className="overflow-x-auto">
                    <table className="w-full text-left">
                        <caption className="mb-1 text-left font-medium">{t("paymentFees.history")}</caption>
                        <thead>
                            <tr>
                                <th scope="col" className="py-1 pr-3 font-medium">{t("paymentFees.effective_from")}</th>
                                <th scope="col" className="py-1 font-medium">{t("paymentFees.rateHeading")}</th>
                            </tr>
                        </thead>
                        <tbody>
                            {history.map((row) => (
                                <tr key={row.id} className="border-t border-slate-100 dark:border-slate-800">
                                    <td className="py-1 pr-3">{day(row.effective_from)}</td>
                                    <td className="py-1">{rate(row)}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
        </section>
    );
}

export default function Index({ outlets, outletId, methods, today }) {
    const { t } = useTranslation();
    const { flash } = usePage().props;

    useEffect(() => {
        if (flash?.success) toast.success(flash.success);
        if (flash?.error) toast.error(flash.error);
    }, [flash]);

    return (
        <>
            <Head title={t("paymentFees.title")} />
            <div className="mb-6">
                <h1 className="text-2xl font-bold text-slate-900 dark:text-white">{t("paymentFees.title")}</h1>
                <p className="text-sm text-slate-500 dark:text-slate-400">{t("paymentFees.subtitle")}</p>
            </div>

            {outlets.length === 0 ? (
                <p className="text-slate-600 dark:text-slate-300">{t("paymentFees.noOutlet")}</p>
            ) : (
                <>
                    <div className="mb-4 max-w-sm">
                        <Select
                            id="outlet_id"
                            label={t("paymentFees.outlet")}
                            value={outletId}
                            onChange={(event) => router.get(route("payment-fees.index"), { outlet_id: event.target.value })}
                        >
                            {outlets.map((outlet) => (
                                <option key={outlet.id} value={outlet.id}>{outlet.name}</option>
                            ))}
                        </Select>
                    </div>
                    <div className="grid gap-4 xl:grid-cols-2">
                        {methods.map((row) => (
                            // A fresh form per outlet: typed values never move to another outlet.
                            <MethodCard key={`${outletId}-${row.method}`} {...row} outletId={outletId} today={today} />
                        ))}
                    </div>
                </>
            )}
        </>
    );
}

Index.layout = (page) => <DashboardLayout children={page} />;
