import React, { useState } from "react";
import DashboardLayout from "@/Layouts/DashboardLayout";
import { Head, usePage } from "@inertiajs/react";
import { IconDatabaseOff, IconKey, IconSearch } from "@tabler/icons-react";
import { useTranslation } from "react-i18next";
import Input from "@/Components/Dashboard/Input";
import { groupByArea, matches, permissionLabel } from "@/Utils/accessLabels";

export default function Index() {
    const { t } = useTranslation();
    const { permissions } = usePage().props;
    const [search, setSearch] = useState("");
    const groups = groupByArea(
        permissions.filter((item) => matches(item.name, permissionLabel(item.name, t), search)),
        t
    );

    return (
        <>
            <Head title={t("access.permissionsTitle")} />

            {/* Header */}
            <div className="mb-6">
                <h1 className="text-2xl font-bold text-slate-900 dark:text-white flex items-center gap-2">
                    <IconKey size={28} className="text-primary-500" />
                    {t("access.permissionsTitle")}
                </h1>
                <p className="text-sm tabular-nums text-slate-500 dark:text-slate-400">
                    {t("access.permissionsTotal", { n: permissions.length })}
                </p>
            </div>

            {/* Search */}
            <div className="mb-4 w-full sm:w-80">
                <Input
                    type="search"
                    icon={<IconSearch size={18} />}
                    aria-label={t("access.searchPermissions")}
                    placeholder={t("access.searchPermissions")}
                    value={search}
                    onChange={(e) => setSearch(e.target.value)}
                />
            </div>

            {/* Permissions by area */}
            {groups.length > 0 ? (
                groups.map((group) => (
                    <section key={group.area} className="mb-6">
                        <h2 className="mb-2 text-base font-semibold text-slate-800 dark:text-slate-200">{group.label}</h2>
                        <ul className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4">
                            {group.items.map((permission) => (
                                <li
                                    key={permission.id}
                                    className="min-w-0 break-words rounded-xl border border-slate-200 bg-white p-4 dark:border-slate-800 dark:bg-slate-900"
                                >
                                    <span className="block text-sm font-medium text-slate-700 dark:text-slate-300">
                                        {permissionLabel(permission.name, t)}
                                    </span>
                                    <span className="block text-xs text-slate-500 dark:text-slate-400">
                                        {permission.name}
                                    </span>
                                </li>
                            ))}
                        </ul>
                    </section>
                ))
            ) : (
                <div className="flex flex-col items-center justify-center py-16 bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-800">
                    <div className="w-16 h-16 rounded-full bg-slate-100 dark:bg-slate-800 flex items-center justify-center mb-4">
                        <IconDatabaseOff size={32} className="text-slate-400" strokeWidth={1.5} />
                    </div>
                    <h3 className="text-lg font-medium text-slate-800 dark:text-slate-200 mb-1">
                        {permissions.length > 0 ? t("access.noPermissionFound") : t("access.noPermissions")}
                    </h3>
                    {permissions.length === 0 && (
                        <p className="text-sm text-slate-500 dark:text-slate-400">{t("access.noPermissionFound")}</p>
                    )}
                </div>
            )}
        </>
    );
}

Index.layout = (page) => <DashboardLayout children={page} />;
