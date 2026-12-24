import React, { useEffect, useState } from "react";
import { Head, router, useForm, usePage } from "@inertiajs/react";
import { useTranslation } from "react-i18next";
import toast from "react-hot-toast";
import { IconChevronLeft, IconChevronRight } from "@tabler/icons-react";
import DashboardLayout from "@/Layouts/DashboardLayout";
import Input from "@/Components/Dashboard/Input";
import Modal from "@/Components/Dashboard/Modal";
import { PRIMARY, SECONDARY } from "../FixedCosts/buttons";

const DAY_KEYS = ["mon", "tue", "wed", "thu", "fri", "sat", "sun"];

// Dates arrive as Y-m-d (WIB). Everything here works in UTC so no browser time zone moves a day.
const shiftWeek = (week, days) => {
    const date = new Date(`${week}T00:00:00Z`);
    date.setUTCDate(date.getUTCDate() + days);

    return date.toISOString().slice(0, 10);
};

/** One cell's form: the start and end time, Simpan, and Hapus when the day already has a schedule. */
function CellModal({ target, onClose }) {
    const { t } = useTranslation();
    const form = useForm({
        user_id: target.user_id,
        work_date: target.date,
        start: target.cell?.start ?? "",
        end: target.cell?.end ?? "",
    });
    const options = { preserveScroll: true, onSuccess: onClose };
    const refusal = form.errors.work_date || form.errors.user_id;

    return (
        <Modal show onClose={onClose} title={t("attendanceRoster.editTitle", { name: target.name, date: target.label })} maxWidth="md">
            {/* noValidate: the server's translated messages answer, not the browser's own bubbles. */}
            <form
                noValidate
                className="space-y-4"
                onSubmit={(event) => {
                    event.preventDefault();
                    form.put(route("attendance.roster.save"), options);
                }}
            >
                {refusal && (
                    <p role="alert" className="rounded-xl bg-danger-50 p-3 text-sm text-danger-700 dark:bg-danger-900/40 dark:text-danger-300">
                        {refusal}
                    </p>
                )}
                <Input id="roster_start" label={t("attendanceRoster.startsAt")} type="time" value={form.data.start} onChange={(e) => form.setData("start", e.target.value)} errors={form.errors.start} />
                <Input id="roster_end" label={t("attendanceRoster.endsAt")} type="time" value={form.data.end} onChange={(e) => form.setData("end", e.target.value)} errors={form.errors.end} />
                <div className="flex justify-end gap-2">
                    <button type="button" onClick={onClose} className={SECONDARY}>
                        {t("common.buttons.cancel")}
                    </button>
                    {target.cell && (
                        <button type="button" disabled={form.processing} onClick={() => form.delete(route("attendance.roster.clear"), options)} className={SECONDARY}>
                            {t("common.buttons.delete")}
                        </button>
                    )}
                    <button type="submit" disabled={form.processing} className={PRIMARY}>
                        {t("common.buttons.save")}
                    </button>
                </div>
            </form>
        </Modal>
    );
}

export default function Roster({ outlet, week, days, today, canEdit, rows }) {
    const { t, i18n } = useTranslation();
    const { flash } = usePage().props;
    const [target, setTarget] = useState(null);
    const dayLabel = new Intl.DateTimeFormat(i18n.language === "en" ? "en-GB" : "id-ID", { day: "numeric", month: "short", timeZone: "UTC" });
    const label = (day) => dayLabel.format(new Date(`${day}T00:00:00Z`));

    useEffect(() => {
        if (flash?.success) toast.success(flash.success);
        if (flash?.error) toast.error(flash.error);
    }, [flash]);

    const go = (offset) => router.get(route("attendance.roster.index"), { week: shiftWeek(week, offset) }, { preserveState: true, replace: true });
    const text = (cell) => (cell ? `${cell.start}–${cell.end}${cell.next_day ? ` ${t("attendanceRoster.nextDay")}` : ""}` : "-");

    return (
        <>
            <Head title={t("attendanceRoster.title")} />
            <div className="mb-6 flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h1 className="text-2xl font-bold text-slate-900 dark:text-white">{t("attendanceRoster.title")}</h1>
                    {outlet && <p className="text-sm text-slate-600 dark:text-slate-300">{outlet.name}</p>}
                </div>
                <div className="flex items-center gap-2">
                    <button type="button" aria-label={t("attendanceRoster.previousWeek")} onClick={() => go(-7)} className={SECONDARY}>
                        <IconChevronLeft size={18} />
                    </button>
                    <span className="text-sm font-medium text-slate-700 dark:text-slate-200">
                        {label(days[0])} – {label(days[6])}
                    </span>
                    <button type="button" aria-label={t("attendanceRoster.nextWeek")} onClick={() => go(7)} className={SECONDARY}>
                        <IconChevronRight size={18} />
                    </button>
                </div>
            </div>

            {rows.length === 0 ? (
                <div className="rounded-2xl border border-slate-200 bg-white p-10 text-center text-slate-600 dark:border-slate-800 dark:bg-slate-900 dark:text-slate-300">
                    {t("attendanceRoster.empty")}
                </div>
            ) : (
                <div className="overflow-x-auto rounded-2xl border border-slate-200 bg-white dark:border-slate-800 dark:bg-slate-900">
                    <table className="w-full min-w-[720px] text-left text-sm text-slate-700 dark:text-slate-300">
                        <thead>
                            <tr className="border-b border-slate-200 dark:border-slate-800">
                                <th scope="col" className="px-4 py-3 font-semibold">{t("attendanceRoster.staff")}</th>
                                {days.map((day, index) => (
                                    <th key={day} scope="col" className="px-3 py-3 font-semibold">
                                        {t(`attendanceRoster.days.${DAY_KEYS[index]}`)} <span className="block text-xs font-normal text-slate-500 dark:text-slate-400">{label(day)}</span>
                                    </th>
                                ))}
                            </tr>
                        </thead>
                        <tbody>
                            {rows.map((row) => (
                                <tr key={row.user_id} className="border-b border-slate-100 last:border-0 dark:border-slate-800">
                                    <th scope="row" className="px-4 py-3 font-medium">{row.name}</th>
                                    {days.map((day) => (
                                        <td key={day} className="px-3 py-2">
                                            {/* A past day has no control: the server refuses it as well. */}
                                            {canEdit && day >= today ? (
                                                <button
                                                    type="button"
                                                    onClick={() => setTarget({ user_id: row.user_id, name: row.name, date: day, label: label(day), cell: row.cells[day] })}
                                                    className="rounded-lg px-2 py-1 hover:bg-slate-100 dark:hover:bg-slate-800"
                                                >
                                                    {text(row.cells[day])}
                                                </button>
                                            ) : (
                                                text(row.cells[day])
                                            )}
                                        </td>
                                    ))}
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}

            {target && <CellModal key={`${target.user_id}-${target.date}`} target={target} onClose={() => setTarget(null)} />}
        </>
    );
}

Roster.layout = (page) => <DashboardLayout children={page} />;
