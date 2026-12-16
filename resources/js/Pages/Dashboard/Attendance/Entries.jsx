import React, { useEffect, useState } from "react";
import { Head, router, useForm, usePage } from "@inertiajs/react";
import { useTranslation } from "react-i18next";
import toast from "react-hot-toast";
import { IconClockEdit } from "@tabler/icons-react";
import DashboardLayout from "@/Layouts/DashboardLayout";
import Input from "@/Components/Dashboard/Input";
import Select from "@/Components/Dashboard/Select";
import Textarea from "@/Components/Dashboard/TextArea";
import Modal from "@/Components/Dashboard/Modal";
import { PRIMARY, SECONDARY } from "../FixedCosts/buttons";

const STATUSES = ["open", "done", "missed", "voided"];
const cardClass = "bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-800";
const thClass = "px-4 py-4 text-left text-xs font-semibold text-slate-500 dark:text-slate-400 uppercase whitespace-nowrap";
const tdClass = "px-4 py-4 text-sm text-slate-600 dark:text-slate-400";
const tagClass = "ml-2 inline-block rounded-full bg-slate-100 px-2 py-0.5 text-xs text-slate-600 dark:bg-slate-800 dark:text-slate-300";

/** Every refusal of the server except the reason's own, which sits under its field. */
function Refusals({ errors }) {
    const messages = Object.entries(errors).filter(([field]) => field !== "reason").map(([, message]) => message);

    return messages.length > 0 ? (
        <p role="alert" className="rounded-xl bg-danger-50 p-3 text-sm text-danger-700 dark:bg-danger-900/40 dark:text-danger-300">
            {messages.join(" ")}
        </p>
    ) : null;
}

/** Add an entry (no `entry`) or correct one: times and a reason. */
function EntryModal({ entry, staff, onClose }) {
    const { t } = useTranslation();
    const form = useForm({
        user_id: entry ? entry.user_id : "",
        clock_in_at: entry?.in_at ?? "",
        clock_out_at: entry?.out_at ?? "",
        reason: "",
    });
    const options = { preserveScroll: true, onSuccess: onClose };

    return (
        <Modal show onClose={onClose} title={entry ? t("attendance.entries.editTitle", { name: entry.name }) : t("attendance.entries.addTitle")} maxWidth="md">
            {/* noValidate: the server's translated messages answer, not the browser's own bubbles. */}
            <form
                noValidate
                className="space-y-4"
                onSubmit={(event) => {
                    event.preventDefault();
                    if (entry) form.put(route("attendance.entries.update", entry.id), options);
                    else form.post(route("attendance.entries.store"), options);
                }}
            >
                <Refusals errors={form.errors} />
                {!entry && (
                    <Select id="entry_user" label={t("attendance.entries.staff")} value={form.data.user_id} onChange={(e) => form.setData("user_id", e.target.value)}>
                        <option value="">{t("attendance.entries.chooseStaff")}</option>
                        {staff.map((person) => (
                            <option key={person.id} value={person.id}>
                                {person.name}
                            </option>
                        ))}
                    </Select>
                )}
                <Input id="entry_in" label={t("attendance.entries.in")} type="datetime-local" value={form.data.clock_in_at} onChange={(e) => form.setData("clock_in_at", e.target.value)} />
                <Input id="entry_out" label={t("attendance.entries.out")} type="datetime-local" value={form.data.clock_out_at} onChange={(e) => form.setData("clock_out_at", e.target.value)} />
                <Textarea id="entry_reason" rows={3} label={t("attendance.entries.reason")} value={form.data.reason} onChange={(e) => form.setData("reason", e.target.value)} errors={form.errors.reason} />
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

function VoidModal({ entry, onClose }) {
    const { t } = useTranslation();
    const form = useForm({ reason: "" });

    return (
        <Modal show onClose={onClose} title={t("attendance.entries.voidTitle", { name: entry.name, date: entry.date })} maxWidth="md">
            <form
                noValidate
                className="space-y-4"
                onSubmit={(event) => {
                    event.preventDefault();
                    form.post(route("attendance.entries.void", entry.id), { preserveScroll: true, onSuccess: onClose });
                }}
            >
                <Refusals errors={form.errors} />
                <Textarea id="void_reason" rows={3} label={t("attendance.entries.reason")} value={form.data.reason} onChange={(e) => form.setData("reason", e.target.value)} errors={form.errors.reason} />
                <div className="flex justify-end gap-2">
                    <button type="button" onClick={onClose} className={SECONDARY}>
                        {t("common.buttons.cancel")}
                    </button>
                    <button type="submit" disabled={form.processing} className={PRIMARY}>
                        {t("attendance.entries.void")}
                    </button>
                </div>
            </form>
        </Modal>
    );
}

export default function Entries({ outlet, filters, entries = [], staff = [] }) {
    const { t } = useTranslation();
    const { flash } = usePage().props;
    // `{ kind: "add" | "edit" | "void", entry }`: one dialog at a time.
    const [dialog, setDialog] = useState(null);

    useEffect(() => {
        if (flash?.success) toast.success(flash.success);
        if (flash?.error) toast.error(flash.error);
    }, [flash]);

    const filter = (key, value) => {
        const query = Object.fromEntries(Object.entries({ ...filters, [key]: value }).filter(([, kept]) => kept));
        router.get(route("attendance.entries.index"), query, { preserveScroll: true, preserveState: true, replace: true });
    };
    const close = () => setDialog(null);

    return (
        <>
            <Head title={t("attendance.entries.title")} />
            <div className="space-y-6">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <h1 className="text-2xl font-bold text-slate-900 dark:text-white flex items-center gap-2">
                            <IconClockEdit size={28} className="text-primary-500" />
                            {t("attendance.entries.title")}
                        </h1>
                        {outlet && <p className="text-sm text-slate-600 dark:text-slate-300">{outlet.name}</p>}
                    </div>
                    {outlet && (
                        <button type="button" onClick={() => setDialog({ kind: "add" })} className={PRIMARY}>
                            {t("attendance.entries.add")}
                        </button>
                    )}
                </div>
                <div className={`${cardClass} grid gap-4 p-5 md:grid-cols-4`}>
                    <Input id="filter_from" label={t("attendance.entries.from")} type="date" value={filters.from} onChange={(e) => e.target.value && filter("from", e.target.value)} />
                    <Input id="filter_to" label={t("attendance.entries.to")} type="date" value={filters.to} onChange={(e) => e.target.value && filter("to", e.target.value)} />
                    <Select id="filter_staff" label={t("attendance.entries.staff")} value={filters.user_id ?? ""} onChange={(e) => filter("user_id", e.target.value)}>
                        <option value="">{t("attendance.entries.allStaff")}</option>
                        {staff.map((person) => (
                            <option key={person.id} value={person.id}>
                                {person.name}
                            </option>
                        ))}
                    </Select>
                    <Select id="filter_status" label={t("attendance.entries.status")} value={filters.status ?? ""} onChange={(e) => filter("status", e.target.value)}>
                        <option value="">{t("attendance.entries.allStatuses")}</option>
                        {STATUSES.map((status) => (
                            <option key={status} value={status}>
                                {t(`attendance.status.${status}`)}
                            </option>
                        ))}
                    </Select>
                </div>
                {entries.length === 0 ? (
                    <p role="status" className={`${cardClass} py-12 text-center text-slate-600 dark:text-slate-400`}>
                        {t("attendance.entries.empty")}
                    </p>
                ) : (
                    <div className={`${cardClass} overflow-hidden`}>
                        <div className="overflow-x-auto">
                            <table className="w-full">
                                <thead>
                                    <tr className="border-b border-slate-100 dark:border-slate-800">
                                        {["staff", "date", "in", "out", "duration", "status", "reason"].map((column) => (
                                            <th key={column} scope="col" className={thClass}>
                                                {t(`attendance.entries.${column}`)}
                                            </th>
                                        ))}
                                        <th scope="col" className={thClass}>
                                            <span className="sr-only">{t("attendance.entries.actions")}</span>
                                        </th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
                                    {entries.map((entry) => (
                                        <tr key={entry.id}>
                                            <td className={tdClass}>{entry.name}</td>
                                            <td className={tdClass}>{entry.date}</td>
                                            <td className={tdClass}>{entry.in}</td>
                                            <td className={tdClass}>{entry.out ?? "-"}</td>
                                            <td className={tdClass}>
                                                {entry.minutes === null
                                                    ? "-"
                                                    : t("attendance.duration", { h: Math.floor(entry.minutes / 60), m: entry.minutes % 60 })}
                                            </td>
                                            <td className={`${tdClass} whitespace-nowrap`}>
                                                {t(`attendance.status.${entry.status}`)}
                                                {entry.corrected && <span className={tagClass}>{t("attendance.tags.corrected")}</span>}
                                                {entry.added && <span className={tagClass}>{t("attendance.tags.added")}</span>}
                                            </td>
                                            <td className={tdClass}>{entry.reason ?? "-"}</td>
                                            <td className={`${tdClass} whitespace-nowrap`}>
                                                {/* A voided entry is final: no control, and the server refuses it as well. */}
                                                {entry.status !== "voided" && (
                                                    <div className="flex gap-2">
                                                        <button type="button" onClick={() => setDialog({ kind: "edit", entry })} className={SECONDARY}>
                                                            {t("common.buttons.edit")}
                                                        </button>
                                                        <button type="button" onClick={() => setDialog({ kind: "void", entry })} className={SECONDARY}>
                                                            {t("attendance.entries.void")}
                                                        </button>
                                                    </div>
                                                )}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    </div>
                )}
            </div>
            {dialog?.kind === "add" && <EntryModal staff={staff} onClose={close} />}
            {dialog?.kind === "edit" && <EntryModal key={dialog.entry.id} entry={dialog.entry} staff={staff} onClose={close} />}
            {dialog?.kind === "void" && <VoidModal key={dialog.entry.id} entry={dialog.entry} onClose={close} />}
        </>
    );
}

Entries.layout = (page) => <DashboardLayout children={page} />;
