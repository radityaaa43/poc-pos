import React, { useState } from "react";
import { useTranslation } from "react-i18next";
import { IconShield } from "@tabler/icons-react";
import Checkbox from "@/Components/Dashboard/Checkbox";
import InputError from "@/Components/Dashboard/InputError";
import { roleLabel, splitRoles } from "@/Utils/accessLabels";

// The role section of the add and edit user forms. `selected` holds role names; a name that is
// not in `roles` is never touched, so it survives the save.
export default function RolePicker({ roles, selected, onChange, errors }) {
    const { t } = useTranslation();
    const { work, modules } = splitRoles(roles, t);
    // Decided once: ticking or unticking must not fold the section under the user.
    const [open] = useState(() => modules.some((role) => selected.includes(role.name)));

    const option = (role) => (
        <label
            key={role.id}
            className={`flex items-center gap-2.5 px-4 py-3 rounded-xl border cursor-pointer transition-all ${
                selected.includes(role.name)
                    ? "border-primary-500 bg-primary-50 dark:bg-primary-950/50"
                    : "border-slate-200 dark:border-slate-700 hover:border-primary-300"
            }`}
        >
            <Checkbox value={role.name} onChange={onChange} checked={selected.includes(role.name)} />
            <span className="text-sm font-medium text-slate-700 dark:text-slate-300">{roleLabel(role.name, t)}</span>
        </label>
    );

    return (
        <div className="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-800 p-6">
            <fieldset>
                <legend className="mb-4">
                    <h3 className="text-sm font-semibold text-slate-700 dark:text-slate-300 flex items-center gap-2">
                        <IconShield size={16} />
                        {t("access.userRoles")}
                    </h3>
                </legend>
                <div className="flex flex-wrap gap-4">{work.map(option)}</div>
                {modules.length > 0 && (
                    <details open={open} className="mt-4">
                        <summary className="cursor-pointer rounded-lg py-1 text-sm font-medium text-slate-700 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary-500 dark:text-slate-300">
                            {t("access.extraRoles")}
                        </summary>
                        <div className="mt-3 flex flex-wrap gap-4">{modules.map(option)}</div>
                    </details>
                )}
            </fieldset>
            <InputError message={errors} />
        </div>
    );
}
