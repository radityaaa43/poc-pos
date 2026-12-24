import React, { useEffect, useState } from "react";
import { Head, useForm, usePage, router } from "@inertiajs/react";
import DashboardLayout from "@/Layouts/DashboardLayout";
import { IconBuildingStore, IconPencil, IconTrash, IconPlus } from "@tabler/icons-react";
import toast from "react-hot-toast";
import { useAuthorization } from "@/Utils/authorization";
import useConfirm from "@/Components/Dashboard/ConfirmDialog";
import Modal from "@/Components/Dashboard/Modal";
import Input from "@/Components/Dashboard/Input";
import Textarea from "@/Components/Dashboard/TextArea";
import { useTranslation } from "react-i18next";

const blank = { name: "", phone: "", email: "", address: "" };

export default function SuppliersIndex({ suppliers = [] }) {
    const { t } = useTranslation();
    const [confirm, confirmDialog] = useConfirm();
    const { flash } = usePage().props;
    const { can } = useAuthorization();
    const [open, setOpen] = useState(false);
    const [editing, setEditing] = useState(null);
    const canManageSuppliers = can("suppliers-access");
    const { data, setData, errors, post, put, delete: destroy, processing, clearErrors } = useForm(blank);

    useEffect(() => {
        if (flash?.success) toast.success(flash.success);
        if (flash?.error) toast.error(flash.error);
    }, [flash]);

    const startEdit = (supplier) => {
        setEditing(supplier.id);
        setData({
            name: supplier.name || "",
            phone: supplier.phone || "",
            email: supplier.email || "",
            address: supplier.address || "",
        });
        clearErrors();
        setOpen(true);
    };

    const startAdd = () => {
        setEditing(null);
        // Not reset(): after a save useForm makes the sent values its defaults.
        setData(blank);
        clearErrors();
        setOpen(true);
    };

    // The fields stay as they are while the dialog fades out; opening it sets them again.
    const close = () => setOpen(false);

    const submit = (e) => {
        e.preventDefault();
        if (editing) {
            put(route("suppliers.update", editing), { onSuccess: close });
        } else {
            post(route("suppliers.store"), { onSuccess: close });
        }
    };

    const remove = async (id) => {
        const confirmed = await confirm({
            title: "Hapus supplier ini?",
            confirmText: t("common.buttons.delete"),
            cancelText: t("common.buttons.cancel"),
            danger: true,
        });
        if (!confirmed) return;
        destroy(route("suppliers.destroy", id));
    };

    return (
        <>
            <Head title="Supplier" />
            <div className="space-y-6">
                <div className="flex items-center justify-between">
                    <div>
                        <h1 className="text-2xl font-bold text-slate-900 dark:text-white flex items-center gap-2">
                            <IconBuildingStore size={26} className="text-primary-500" />
                            Supplier
                        </h1>
                        <p className="text-sm text-slate-500 dark:text-slate-400">
                            Data pemasok untuk pencatatan hutang.
                        </p>
                    </div>
                    {canManageSuppliers && (
                        <button
                            type="button"
                            onClick={startAdd}
                            className="inline-flex items-center gap-2 px-3 py-2 rounded-xl bg-primary-500 text-white text-sm font-semibold"
                        >
                            <IconPlus size={16} />
                            {t("suppliers.add")}
                        </button>
                    )}
                </div>

                <div className="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-2xl divide-y divide-slate-100 dark:divide-slate-800">
                    {suppliers.length ? (
                        suppliers.map((sup) => (
                            <div
                                key={sup.id}
                                className="p-4 flex items-center justify-between"
                            >
                                <div>
                                    <p className="text-sm font-semibold text-slate-800 dark:text-white">
                                        {sup.name}
                                    </p>
                                    <p className="text-xs text-slate-500 dark:text-slate-400">
                                        {sup.phone || "-"} • {sup.email || "-"}
                                    </p>
                                    {sup.address && (
                                        <p className="text-xs text-slate-500 dark:text-slate-400">
                                            {sup.address}
                                        </p>
                                    )}
                                </div>
                                <div className="flex items-center gap-2">
                                    {canManageSuppliers && (
                                        <>
                                            <button
                                                type="button"
                                                aria-label={`${t("common.buttons.edit")} ${sup.name}`}
                                                onClick={() => startEdit(sup)}
                                                className="p-2 rounded-lg text-slate-500 hover:bg-slate-100 dark:hover:bg-slate-800"
                                            >
                                                <IconPencil size={16} />
                                            </button>
                                            <button
                                                type="button"
                                                aria-label={`${t("common.buttons.delete")} ${sup.name}`}
                                                onClick={() => remove(sup.id)}
                                                className="p-2 rounded-lg text-danger-500 hover:bg-danger-50 dark:hover:bg-danger-900/30"
                                            >
                                                <IconTrash size={16} />
                                            </button>
                                        </>
                                    )}
                                </div>
                            </div>
                        ))
                    ) : (
                        <div className="p-6 text-center text-slate-500 dark:text-slate-400">
                            Belum ada supplier.
                        </div>
                    )}
                </div>
            </div>
            <Modal show={open} onClose={close} title={editing ? t("suppliers.edit") : t("suppliers.add")} maxWidth="lg">
                <form onSubmit={submit} className="space-y-3">
                    <Input label="Nama" value={data.name} errors={errors.name} onChange={(e) => setData("name", e.target.value)} required />
                    <Input label="Telepon" value={data.phone} errors={errors.phone} onChange={(e) => setData("phone", e.target.value)} />
                    <Input label="Email" type="email" value={data.email} errors={errors.email} onChange={(e) => setData("email", e.target.value)} />
                    <Textarea id="supplier-address" label="Alamat" rows={2} value={data.address} errors={errors.address} onChange={(e) => setData("address", e.target.value)} />
                    <div className="flex justify-end gap-2 pt-1">
                        <button
                            type="button"
                            onClick={close}
                            className="px-4 py-2 rounded-xl border border-slate-200 dark:border-slate-700 text-slate-600 dark:text-slate-300 text-sm font-semibold"
                        >
                            {t("common.buttons.cancel")}
                        </button>
                        <button
                            type="submit"
                            disabled={processing}
                            className="px-4 py-2 rounded-xl bg-primary-500 text-white text-sm font-semibold disabled:opacity-50"
                        >
                            {t("common.buttons.save")}
                        </button>
                    </div>
                </form>
            </Modal>
            {confirmDialog}
        </>
    );
}

SuppliersIndex.layout = (page) => <DashboardLayout children={page} />;
