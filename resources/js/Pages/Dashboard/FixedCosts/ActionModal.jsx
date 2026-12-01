import React from "react";
import { useForm } from "@inertiajs/react";
import { useTranslation } from "react-i18next";
import Input from "@/Components/Dashboard/Input";
import Modal from "@/Components/Dashboard/Modal";
import { PRIMARY, SECONDARY } from "./buttons";

// What each action sends to its route, `fixed-costs.<type>`.
const BLANK = {
    "change-amount": { monthly_amount: "", effective_month: "" },
    end: { end_month: "" },
    cancel: { reason: "" },
};

export const ACTION_LABELS = {
    "change-amount": "fixedCosts.changeAmount",
    end: "fixedCosts.end",
    cancel: "fixedCosts.cancel",
};

/** One row's Ubah nominal, Akhiri or Batalkan. The server holds the rules; `min` and `max` only guide the picker. */
export default function ActionModal({ type, cost, currentMonth, minStartMonth, onClose }) {
    const { t } = useTranslation();
    const form = useForm(BLANK[type]);
    const field = (key) => ({
        id: `fixed_cost_${key}`,
        value: form.data[key],
        onChange: (e) => form.setData(key, e.target.value),
        errors: form.errors[key],
    });
    const month = (key, min) => ({ ...field(key), type: "month", min, max: cost.end_month ?? undefined, placeholder: "YYYY-MM" });

    const submit = (event) => {
        event.preventDefault();
        form.post(route(`fixed-costs.${type}`, cost.id), { preserveScroll: true, onSuccess: onClose });
    };

    return (
        <Modal show onClose={onClose} title={`${t(ACTION_LABELS[type])}: ${cost.name}`}>
            {/* noValidate: the server's translated messages answer, not the browser's own bubbles. */}
            <form onSubmit={submit} noValidate className="space-y-4">
                {form.errors.fixed_cost && (
                    <p role="alert" className="rounded-xl bg-danger-50 p-3 text-sm text-danger-700 dark:bg-danger-900/40 dark:text-danger-300">
                        {form.errors.fixed_cost}
                    </p>
                )}
                {type === "change-amount" && (
                    <>
                        <Input {...field("monthly_amount")} label={t("fixedCosts.newAmount")} type="number" inputMode="numeric" min="1" max="1000000000" />
                        <Input
                            {...month("effective_month", cost.start_month >= minStartMonth ? cost.start_month : currentMonth)}
                            label={t("fixedCosts.effectiveMonth")}
                        />
                    </>
                )}
                {type === "end" && (
                    <Input
                        {...month("end_month", cost.start_month > currentMonth ? cost.start_month : currentMonth)}
                        label={t("fixedCosts.endUntil")}
                    />
                )}
                {type === "cancel" && <Input {...field("reason")} label={t("fixedCosts.reason")} type="text" maxLength={255} />}
                <div className="flex justify-end gap-2">
                    <button type="button" onClick={onClose} className={SECONDARY}>
                        {t("common.buttons.cancel")}
                    </button>
                    <button type="submit" disabled={form.processing} className={PRIMARY}>
                        {t("common.buttons.save")}
                    </button>
                </div>
            </form>
        </Modal>
    );
}
