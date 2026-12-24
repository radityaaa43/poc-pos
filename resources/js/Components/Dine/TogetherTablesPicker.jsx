import React, { useState } from "react";
import { router } from "@inertiajs/react";
import { useTranslation } from "react-i18next";

/** Pick other tables that still owe, then reload the bill page with them (REQ-009 J4, AC-14). */
export default function TogetherTablesPicker({ table, otherTables = [], selected = [] }) {
    const { t } = useTranslation();
    const [checked, setChecked] = useState(selected);

    if (otherTables.length === 0) return null;

    const toggle = (id) =>
        setChecked((current) =>
            current.includes(id) ? current.filter((value) => value !== id) : current.length >= 9 ? current : [...current, id],
        );

    const apply = () => {
        if (checked.length === 0) return;
        router.get(route("dine.table-bill.show", table.id), { with: checked });
    };

    return (
        <section className="rounded-lg border border-slate-200 bg-white dark:border-slate-700 dark:bg-slate-900">
            <h2 className="border-b border-slate-200 px-4 py-3 font-semibold text-slate-700 dark:border-slate-700 dark:text-slate-200">
                {t("dine.together.pickTitle")}
            </h2>
            <ul className="space-y-2 px-4 py-3">
                {otherTables.map((candidate) => (
                    <li key={candidate.id}>
                        <label className="flex items-center gap-2 text-sm text-slate-700 dark:text-slate-200">
                            <input
                                type="checkbox"
                                data-testid={`together-table-${candidate.id}`}
                                checked={checked.includes(candidate.id)}
                                onChange={() => toggle(candidate.id)}
                                className="h-4 w-4 rounded border-slate-300"
                            />
                            <span className="font-medium">{candidate.name}</span>
                            {candidate.area_name ? <span className="text-xs text-slate-500 dark:text-slate-400">{candidate.area_name}</span> : null}
                            <span className="ml-auto text-xs text-slate-500 dark:text-slate-400">
                                {t("dine.together.openBills", { total: candidate.open_bills })}
                            </span>
                        </label>
                    </li>
                ))}
            </ul>
            <div className="flex justify-end border-t border-slate-100 px-4 py-3 dark:border-slate-800">
                <button
                    type="button"
                    data-testid="together-apply"
                    onClick={apply}
                    disabled={checked.length === 0}
                    className="rounded-lg bg-primary-600 px-4 py-2 text-sm font-semibold text-white hover:bg-primary-700 disabled:cursor-not-allowed disabled:opacity-60"
                >
                    {t("dine.together.pick")}
                </button>
            </div>
        </section>
    );
}
