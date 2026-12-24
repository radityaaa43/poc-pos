import React, { useState } from "react";
import { useTranslation } from "react-i18next";
import Checkbox from "@/Components/Dashboard/Checkbox";
import Input from "@/Components/Dashboard/Input";
import InputError from "@/Components/Dashboard/InputError";
import { groupByArea, matches, permissionLabel } from "@/Utils/accessLabels";

// Permission check boxes by area. `selected` and `onChange` carry the permission objects themselves.
export default function PermissionPicker({ permissions, selected, onChange, errors }) {
    const { t } = useTranslation();
    const [search, setSearch] = useState("");
    const chosen = new Set(selected.map((permission) => permission.id));

    // Only the given permissions change; whatever else is picked stays.
    const toggle = (items, on) => {
        const ids = new Set(items.map((permission) => permission.id));
        const rest = selected.filter((permission) => !ids.has(permission.id));
        onChange(on ? [...rest, ...items] : rest);
    };

    const groups = groupByArea(permissions, t)
        .map((group) => ({
            ...group,
            shown: group.items.filter((item) => matches(item.name, permissionLabel(item.name, t), search)),
        }))
        .filter((group) => group.shown.length > 0);

    return (
        <fieldset>
            <legend className="mb-2 text-sm font-medium text-slate-700 dark:text-slate-300">
                {t("access.pickPermissions")}
            </legend>
            <Input
                type="search"
                aria-label={t("access.searchPermissions")}
                placeholder={t("access.searchPermissions")}
                value={search}
                onChange={(e) => setSearch(e.target.value)}
                // Enter must not save the role.
                onKeyDown={(e) => e.key === "Enter" && e.preventDefault()}
            />
            <p aria-live="polite" className="my-2 text-sm tabular-nums text-slate-500 dark:text-slate-400">
                {t("access.selected", { n: selected.length })}
            </p>
            <div className="max-h-[45vh] space-y-3 overflow-y-auto rounded-xl border border-slate-200 p-3 dark:border-slate-700">
                {groups.map(({ area, label, shown }) => {
                    // Only what is on screen: a search must not grant what it hides.
                    const picked = shown.filter((item) => chosen.has(item.id)).length;

                    return (
                        <div key={area}>
                            <Checkbox
                                label={<span className="inline-block py-0.5 font-semibold">{label}</span>}
                                aria-label={t("access.selectArea", { area: label })}
                                checked={picked === shown.length}
                                ref={(input) => {
                                    if (input) input.indeterminate = picked > 0 && picked < shown.length;
                                }}
                                onChange={(e) => toggle(shown, e.target.checked)}
                            />
                            <div className="grid grid-cols-1 gap-x-4 pl-6 sm:grid-cols-2">
                                {shown.map((item) => (
                                    <div key={item.id} className="min-w-0 py-1">
                                        <Checkbox
                                            label={
                                                <span className="block min-w-0 break-words">
                                                    {permissionLabel(item.name, t)}
                                                    <span className="block text-xs text-slate-500 dark:text-slate-400">
                                                        {item.name}
                                                    </span>
                                                </span>
                                            }
                                            checked={chosen.has(item.id)}
                                            onChange={(e) => toggle([item], e.target.checked)}
                                        />
                                    </div>
                                ))}
                            </div>
                        </div>
                    );
                })}
                {groups.length === 0 && (
                    <p className="text-sm text-slate-500 dark:text-slate-400">{t("access.noPermissionFound")}</p>
                )}
            </div>
            <InputError message={errors} />
        </fieldset>
    );
}
