import React, { useState } from "react";
import DashboardLayout from "@/Layouts/DashboardLayout";
import { Head, useForm, usePage } from "@inertiajs/react";
import Button from "@/Components/Dashboard/Button";
import Input from "@/Components/Dashboard/Input";
import PermissionPicker from "@/Components/Dashboard/PermissionPicker";
import Modal from "@/Components/Dashboard/Modal";
import { useAuthorization } from "@/Utils/authorization";
import {
    IconDatabaseOff,
    IconCirclePlus,
    IconTrash,
    IconUserShield,
    IconPencilCog,
    IconPencilCheck,
    IconShield,
    IconSearch,
} from "@tabler/icons-react";
import useConfirm from "@/Components/Dashboard/ConfirmDialog";
import { useTranslation } from "react-i18next";
import { matches, permissionLabel, roleLabel, splitRoles } from "@/Utils/accessLabels";

// Role Card Component
function RoleCard({ role, onEdit, onDelete, canUpdate, canDelete }) {
    const { t } = useTranslation();

    return (
        <div className="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-800 overflow-hidden hover:shadow-lg transition-all flex flex-col">
            {/* Header */}
            <div className="p-5 border-b border-slate-100 dark:border-slate-800">
                <div className="flex items-center gap-3">
                    <div className="w-12 h-12 rounded-xl bg-gradient-to-br from-primary-400 to-primary-600 flex items-center justify-center text-white">
                        <IconUserShield size={24} />
                    </div>
                    <div>
                        <h3 className="text-lg font-semibold text-slate-800 dark:text-slate-200">
                            {roleLabel(role.name, t)}
                        </h3>
                        <p className="text-sm text-slate-500 dark:text-slate-400">
                            {t("access.permissionCount", { n: role.permissions.length })}
                        </p>
                    </div>
                </div>
            </div>

            {/* Permissions */}
            <div className="flex-1 p-4 bg-slate-50 dark:bg-slate-800/50">
                <div className="flex flex-wrap gap-1.5">
                    {role.permissions.slice(0, 8).map((permission, index) => (
                        <span
                            key={index}
                            className="inline-flex items-center gap-1 px-2 py-0.5 text-xs font-medium rounded-full bg-accent-100 dark:bg-accent-900/50 text-accent-700 dark:text-accent-400"
                        >
                            <IconShield size={10} />
                            {permissionLabel(permission.name, t)}
                        </span>
                    ))}
                    {role.permissions.length > 8 && (
                        <span className="px-2 py-0.5 text-xs font-medium text-slate-500 dark:text-slate-400">
                            {t("access.more", { n: role.permissions.length - 8 })}
                        </span>
                    )}
                </div>
            </div>

            {/* Actions */}
            {(canUpdate || canDelete) && (
                <div className="flex border-t border-slate-100 dark:border-slate-800">
                    {canUpdate && (
                        <button
                            onClick={onEdit}
                            className="flex-1 flex items-center justify-center gap-1.5 py-3 text-warning-600 hover:bg-warning-50 dark:hover:bg-warning-950/50 text-sm font-medium transition-colors"
                        >
                            <IconPencilCog size={16} />
                            <span>{t("common.buttons.edit")}</span>
                        </button>
                    )}
                    {canUpdate && canDelete && (
                        <div className="w-px bg-slate-100 dark:bg-slate-800" />
                    )}
                    {canDelete && (
                        <button
                            onClick={onDelete}
                            className="flex-1 flex items-center justify-center gap-1.5 py-3 text-danger-600 hover:bg-danger-50 dark:hover:bg-danger-950/50 text-sm font-medium transition-colors"
                        >
                            <IconTrash size={16} />
                            <span>{t("common.buttons.delete")}</span>
                        </button>
                    )}
                </div>
            )}
        </div>
    );
}

export default function Index() {
    const { t } = useTranslation();
    const [confirm, confirmDialog] = useConfirm();
    const { roles, permissions, errors } = usePage().props;
    const { can } = useAuthorization();
    const canCreateRoles = can("roles-create");
    const canUpdateRoles = can("roles-update");
    const canDeleteRoles = can("roles-delete");
    const [search, setSearch] = useState("");
    const { work, modules } = splitRoles(roles, t);
    const groups = [
        { title: t("access.workRoles"), items: work },
        { title: t("access.moduleRoles"), items: modules },
    ]
        .map((group) => ({
            ...group,
            items: group.items.filter((role) => matches(role.name, roleLabel(role.name, t), search)),
        }))
        .filter((group) => group.items.length > 0);

    const {
        data,
        setData,
        transform,
        post,
        delete: destroy,
    } = useForm({
        id: "",
        name: "",
        selectedPermission: [],
        isUpdate: false,
        isOpen: false,
    });

    const setSelectedPermission = (value) =>
        setData("selectedPermission", value);

    transform((data) => ({
        ...data,
        selectedPermission: data.selectedPermission.map(
            (permission) => permission.id
        ),
        _method: data.isUpdate === true ? "put" : "post",
    }));

    const saveRole = async (e) => {
        e.preventDefault();
        post(route("roles.store"), {
            onSuccess: () =>
                setData({ selectedPermission: [], name: "", isOpen: false }),
        });
    };

    const updateRole = async (e) => {
        e.preventDefault();
        post(route("roles.update", data.id), {
            onSuccess: () =>
                setData({
                    id: "",
                    name: "",
                    selectedPermission: [],
                    isUpdate: false,
                    isOpen: false,
                }),
        });
    };

    const handleEdit = (role) => {
        setData({
            id: role.id,
            selectedPermission: role.permissions,
            name: role.name,
            isUpdate: true,
            isOpen: true,
        });
    };

    const handleDelete = async (roleId) => {
        const confirmed = await confirm({
            title: t("access.deleteGroup"),
            confirmText: t("common.buttons.delete"),
            cancelText: t("common.buttons.cancel"),
            danger: true,
        });
        if (!confirmed) return;
        destroy(route("roles.destroy", roleId));
    };

    return (
        <>
            <Head title={t("access.groupsTitle")} />

            {/* Header */}
            <div className="mb-6">
                <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-4">
                    <div>
                        <h1 className="text-2xl font-bold text-slate-900 dark:text-white flex items-center gap-2">
                            <IconUserShield
                                size={28}
                                className="text-primary-500"
                            />
                            {t("access.groupsTitle")}
                        </h1>
                        <p className="text-sm text-slate-500 dark:text-slate-400">
                            {t("access.groupsTotal", { n: roles.length })}
                        </p>
                    </div>
                    {canCreateRoles && (
                        <Button
                            type={"button"}
                            icon={
                                <IconCirclePlus
                                    size={18}
                                    strokeWidth={1.5}
                                />
                            }
                            className={
                                "bg-primary-500 hover:bg-primary-600 text-white shadow-lg shadow-primary-500/30"
                            }
                            label={t("access.addGroup")}
                            onClick={() => setData("isOpen", true)}
                        />
                    )}
                </div>
            </div>

            {/* Search */}
            <div className="mb-4 w-full sm:w-80">
                <Input
                    type="search"
                    icon={<IconSearch size={18} />}
                    aria-label={t("access.searchGroups")}
                    placeholder={t("access.searchGroups")}
                    value={search}
                    onChange={(e) => setSearch(e.target.value)}
                />
            </div>

            {/* Modal */}
            <Modal
                show={data.isOpen}
                onClose={() =>
                    setData({
                        isOpen: false,
                        id: "",
                        name: "",
                        selectedPermission: [],
                        isUpdate: false,
                    })
                }
                title={
                    data.isUpdate ? t("access.editGroupTitle") : t("access.addGroupTitle")
                }
                icon={<IconUserShield size={20} strokeWidth={1.5} />}
            >
                <form onSubmit={data.isUpdate ? updateRole : saveRole}>
                    <div className="mb-4">
                        <Input
                            label={t("access.groupName")}
                            type={"text"}
                            placeholder={t("access.groupNamePlaceholder")}
                            value={data.name}
                            onChange={(e) => setData("name", e.target.value)}
                            errors={errors.name}
                        />
                    </div>
                    <div className="mb-4">
                        <PermissionPicker
                            permissions={permissions}
                            selected={data.selectedPermission}
                            onChange={setSelectedPermission}
                            errors={errors.selectedPermission}
                        />
                    </div>
                    <Button
                        type={"submit"}
                        icon={<IconPencilCheck size={18} />}
                        className={
                            "bg-primary-500 hover:bg-primary-600 text-white w-full justify-center"
                        }
                        label={t("common.buttons.save")}
                    />
                </form>
            </Modal>

            {/* Content */}
            {groups.length > 0 ? (
                groups.map((group) => (
                    <section key={group.title} className="mb-8">
                        <h2 className="mb-3 text-lg font-semibold text-slate-800 dark:text-slate-200">{group.title}</h2>
                        <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4 gap-4">
                            {group.items.map((role) => (
                                <RoleCard
                                    key={role.id}
                                    role={role}
                                    onEdit={() => handleEdit(role)}
                                    onDelete={() => handleDelete(role.id)}
                                    canUpdate={canUpdateRoles}
                                    canDelete={canDeleteRoles}
                                />
                            ))}
                        </div>
                    </section>
                ))
            ) : (
                <div className="flex flex-col items-center justify-center py-16 bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-800">
                    <div className="w-16 h-16 rounded-full bg-slate-100 dark:bg-slate-800 flex items-center justify-center mb-4">
                        <IconDatabaseOff
                            size={32}
                            className="text-slate-400"
                            strokeWidth={1.5}
                        />
                    </div>
                    <h3 className="text-lg font-medium text-slate-800 dark:text-slate-200 mb-1">
                        {roles.length > 0 ? t("access.noGroupFound") : t("access.noGroups")}
                    </h3>
                    {roles.length === 0 && (
                        <>
                            <p className="text-sm text-slate-500 dark:text-slate-400 mb-4">
                                {t("access.noGroupsHint")}
                            </p>
                            <Button
                                type={"button"}
                                icon={<IconCirclePlus size={18} />}
                                className={
                                    "bg-primary-500 hover:bg-primary-600 text-white"
                                }
                                label={t("access.addGroup")}
                                onClick={() => setData("isOpen", true)}
                            />
                        </>
                    )}
                </div>
            )}

            {confirmDialog}
        </>
    );
}

Index.layout = (page) => <DashboardLayout children={page} />;
