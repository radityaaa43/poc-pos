import { useId } from "react";
import { useTranslation } from "react-i18next";
import Input from "@/Components/Dashboard/Input";

const hintClass = "mt-1 text-xs text-slate-500 dark:text-slate-400";

// The first number of a day, as the server prints it (QueueNumberSettingsService::format).
const formatQueueNumber = (prefix, digits, number = 1) => `${prefix}${String(number).padStart(Number(digits), "0")}`;

// The Layar Pesanan Siap section of the outlet edit form (REQ-012 AC-01). Like Tagihan, the inputs carry no min/max:
// the server refuses a wrong value, so its message appears under the field in the app's language.
export default function OutletQueueSettings({ value, onChange, errors = {} }) {
    const { t } = useTranslation();
    const id = useId();
    const toggle = (field, key) => (
        <label className="flex items-center gap-2 text-sm text-slate-700 dark:text-slate-300">
            <input type="checkbox" checked={Boolean(value[field])} onChange={(event) => onChange(field, event.target.checked)} className="rounded border-slate-300 text-primary-600" />
            {t(`outlets.queue.${key}`)}
        </label>
    );

    return (
        <section aria-labelledby={`${id}-title`} className="space-y-4 border-t border-slate-200 pt-4 dark:border-slate-800">
            <h3 id={`${id}-title`} className="font-semibold text-slate-800 dark:text-white">{t("outlets.queue.title")}</h3>
            {toggle("queue_enabled", "enabled")}
            <div className="grid gap-4 sm:grid-cols-2">
                <div>
                    <Input maxLength={2} label={t("outlets.queue.prefix")} value={value.queue_prefix} onChange={(event) => onChange("queue_prefix", event.target.value.toUpperCase())} errors={errors.queue_prefix} aria-describedby={`${id}-prefix-hint`} />
                    <p id={`${id}-prefix-hint`} className={hintClass}>{t("outlets.queue.prefixHint")}</p>
                </div>
                <div className="flex flex-col gap-2">
                    <label htmlFor={`${id}-digits`} className="text-sm font-medium text-slate-700 dark:text-slate-300">{t("outlets.queue.digits")}</label>
                    <select id={`${id}-digits`} value={value.queue_digits} onChange={(event) => onChange("queue_digits", event.target.value)} aria-invalid={errors.queue_digits ? true : undefined} aria-describedby={errors.queue_digits ? `${id}-digits-error` : undefined} className="h-11 w-full rounded-xl border border-slate-200 bg-slate-50 pl-4 pr-10 text-sm text-slate-800 dark:border-slate-700 dark:bg-slate-800 dark:text-slate-200">
                        {[2, 3, 4].map((digits) => <option key={digits} value={digits}>{digits}</option>)}
                    </select>
                    {errors.queue_digits && <small id={`${id}-digits-error`} className="block text-xs text-danger-500 dark:text-danger-400">{errors.queue_digits}</small>}
                </div>
                <Input type="time" required label={t("outlets.queue.resetTime")} value={value.queue_reset_time} onChange={(event) => onChange("queue_reset_time", event.target.value)} errors={errors.queue_reset_time} />
                <Input type="number" inputMode="numeric" required label={t("outlets.queue.readyMinutes")} value={value.queue_ready_minutes} onChange={(event) => onChange("queue_ready_minutes", event.target.value)} errors={errors.queue_ready_minutes} />
            </div>
            {toggle("queue_chime", "chime")}
            <p aria-live="polite" className="text-sm font-semibold text-slate-800 dark:text-white">
                {t("outlets.queue.preview", { number: formatQueueNumber(value.queue_prefix, value.queue_digits) })}
            </p>
        </section>
    );
}
