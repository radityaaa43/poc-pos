import React, { useState } from "react";
import { Head, router, useForm } from "@inertiajs/react";
import { useTranslation } from "react-i18next";
import { IconCalendarEvent, IconPlus } from "@tabler/icons-react";
import toast from "react-hot-toast";
import useConfirm from "@/Components/Dashboard/ConfirmDialog";
import DashboardLayout from "@/Layouts/DashboardLayout";
import Input from "@/Components/Dashboard/Input";
import Modal from "@/Components/Dashboard/Modal";
import Select from "@/Components/Dashboard/Select";

const MARKS = ["arrived", "no_show", "cancelled"];
const rowButton =
    "inline-flex items-center px-3 min-h-11 rounded-xl border border-slate-200 dark:border-slate-700 text-sm font-medium text-slate-700 dark:text-slate-200 hover:bg-slate-100 dark:hover:bg-slate-800 transition-colors";

const emptyForm = (date) => ({
    guest_name: "", phone: "", party_size: "", reserved_date: date, reserved_time: "", dine_table_id: "", note: "",
});

const tableLabel = (name, area) => (area ? `${name} (${area})` : name);

function Detail({ label, children }) {
    return (
        <div className="flex min-w-0 items-center gap-1">
            <dt className="shrink-0 text-slate-500 dark:text-slate-400">{label}:</dt>
            <dd className="min-w-0 break-words">{children}</dd>
        </div>
    );
}

function Stat({ label, value, title }) {
    return (
        <div>
            <dt className="text-sm text-slate-500 dark:text-slate-400">{label}</dt>
            <dd className="text-xl font-semibold text-slate-900 dark:text-white" title={title}>
                {value}
            </dd>
        </div>
    );
}

// Reachable only with dine-reservations-manage (the route middleware), so nothing here checks it again.
export default function Index({ reservations = [], tables = [], date, summary = null }) {
    const { t, i18n } = useTranslation();
    const [day, setDay] = useState(date);
    const [modalOpen, setModalOpen] = useState(false);
    const [editing, setEditing] = useState(null);
    const { data, setData, post, patch, processing, errors, clearErrors } = useForm(emptyForm(date));

    // The server sends Y-m-d; the time part keeps the browser from reading it as UTC.
    const formatDate = (value) =>
        new Date(`${value}T00:00:00`).toLocaleDateString(i18n.language, { day: "numeric", month: "short", year: "numeric" });

    const showDay = (value) => {
        setDay(value);
        if (value) {
            router.get(route("dine-reservations.index"), { date: value }, { preserveState: true, replace: true });
        }
    };

    const openForm = (reservation) => {
        setEditing(reservation);
        clearErrors();
        setData(
            reservation
                ? {
                      guest_name: reservation.guest_name,
                      phone: reservation.phone,
                      party_size: reservation.party_size,
                      reserved_date: reservation.date,
                      reserved_time: reservation.time,
                      dine_table_id: reservation.dine_table_id ?? "",
                      note: reservation.note ?? "",
                  }
                : emptyForm(date),
        );
        setModalOpen(true);
    };

    const submit = (e) => {
        e.preventDefault();
        const options = {
            preserveScroll: true,
            onSuccess: () => {
                toast.success(t("dineReservations.saved"));
                setModalOpen(false);
            },
            onError: (errs) => {
                // `status`: someone marked it meanwhile. The form has no field for that.
                toast.error(errs.status ?? t("dineReservations.failed"));
                if (errs.status) setModalOpen(false);
            },
        };

        if (editing) patch(route("dine-reservations.update", editing.id), options);
        else post(route("dine-reservations.store"), options);
    };

    const [confirm, confirmDialog] = useConfirm();

    const mark = async (reservation, status) => {
        const confirmed = await confirm({
            title: t("dineReservations.markTitle", {
                name: reservation.guest_name,
                status: t(`dineReservations.statuses.${status}`),
            }),
            text: t("dineReservations.markConfirm"),
            danger: status === "cancelled", // cancelling cannot be undone; arrived and no-show are not destructive
            confirmText: t(`dineReservations.actions.${status}`),
            // Not the common "cancel": in Indonesian that is "Batal", which here is one of the marks.
            cancelText: t("common.buttons.back"),
        });
        if (!confirmed) return;

        router.post(route("dine-reservations.mark", reservation.id), { status }, {
            preserveScroll: true,
            onSuccess: () => toast.success(t("dineReservations.marked")),
            onError: (errs) => toast.error(errs.status ?? t("dineReservations.failed")),
        });
    };

    // The booked table may have moved to another outlet since: keep it selectable, or the form cannot be saved.
    const moved = editing?.dine_table_id && !tables.some((table) => table.id === editing.dine_table_id);
    const choices = moved ? [...tables, { id: editing.dine_table_id, name: editing.table_name, area_name: editing.area_name }] : tables;

    const field = (name, label, props = {}) => (
        <Input
            label={t(`dineReservations.${label}`)}
            value={data[name]}
            onChange={(e) => setData(name, e.target.value)}
            errors={errors[name]}
            {...props}
        />
    );

    // The server sends Y-m; the time part keeps the browser from reading it as UTC.
    const monthLabel =
        summary &&
        new Date(`${summary.month}-01T00:00:00`).toLocaleDateString(i18n.language, { month: "long", year: "numeric" });
    const percent = summary?.no_show_percent;

    return (
        <>
            <Head title={t("dineReservations.title")} />
            {confirmDialog}

            <div className="mb-6 flex flex-col sm:flex-row justify-between items-start sm:items-end gap-4">
                <h1 className="text-2xl font-bold text-slate-900 dark:text-white flex items-center gap-2">
                    <IconCalendarEvent size={28} className="text-primary-500" aria-hidden="true" />
                    {t("dineReservations.title")}
                </h1>
                <div className="flex flex-wrap items-end gap-3">
                    <Input
                        type="date"
                        label={t("dineReservations.date")}
                        value={day}
                        onChange={(e) => showDay(e.target.value)}
                    />
                    <button
                        type="button"
                        onClick={() => openForm(null)}
                        className="inline-flex items-center gap-2 px-4 py-2.5 min-h-11 rounded-xl bg-primary-500 hover:bg-primary-600 text-white text-sm font-medium transition-colors"
                    >
                        <IconPlus size={18} aria-hidden="true" />
                        {t("dineReservations.add")}
                    </button>
                </div>
            </div>

            {summary && (
                <section
                    aria-labelledby="reservation-summary"
                    className="mb-6 rounded-2xl border border-slate-200 bg-white p-4 dark:border-slate-800 dark:bg-slate-900"
                >
                    <h2 id="reservation-summary" className="mb-3 font-semibold text-slate-700 dark:text-slate-200">
                        {t("dineReservations.summary.title", { month: monthLabel })}
                    </h2>
                    {/* BR-4: every reservation made that month, above the per-status counts. */}
                    <dl className="mb-3">
                        <Stat label={t("dineReservations.summary.made")} value={summary.made} />
                    </dl>
                    <dl className="grid grid-cols-2 gap-4 sm:grid-cols-5">
                        <Stat label={t("dineReservations.statuses.arrived")} value={summary.arrived} />
                        <Stat label={t("dineReservations.statuses.cancelled")} value={summary.cancelled} />
                        <Stat label={t("dineReservations.statuses.no_show")} value={summary.no_show} />
                        <Stat label={t("dineReservations.summary.open")} value={summary.open} />
                        <Stat
                            label={t("dineReservations.summary.noShowRate")}
                            value={
                                percent === null
                                    ? "—"
                                    : `${percent.toLocaleString(i18n.language, { maximumFractionDigits: 1 })}%`
                            }
                            title={percent === null ? t("dineReservations.summary.noShowRateNone") : undefined}
                        />
                    </dl>
                </section>
            )}

            {/* A card per booking, not a table: eight columns clipped the actions even at 1280 px. */}
            <h2 className="mb-2 font-semibold text-slate-700 dark:text-slate-200">{formatDate(date)}</h2>
            <div className="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-800">
                {reservations.length > 0 ? (
                    <ul className="divide-y divide-slate-200 dark:divide-slate-800">
                        {reservations.map((reservation) => (
                            <li key={reservation.id} className="flex flex-wrap items-center justify-between gap-3 p-4">
                                <div className="min-w-0 flex-1 basis-64 text-sm text-slate-700 dark:text-slate-300">
                                    <p className="flex flex-wrap items-baseline gap-x-3 text-base font-semibold text-slate-900 dark:text-white">
                                        <span>{reservation.time}</span>
                                        {reservation.date !== date && (
                                            <span className="text-sm font-normal">{formatDate(reservation.date)}</span>
                                        )}
                                        <span className="min-w-0 break-words">{reservation.guest_name}</span>
                                    </p>
                                    <dl className="flex flex-wrap items-center gap-x-4">
                                        <Detail label={t("dineReservations.status")}>
                                            {t(`dineReservations.statuses.${reservation.status}`)}
                                        </Detail>
                                        <Detail label={t("dineReservations.phone")}>
                                            <a
                                                href={`tel:${reservation.phone.replace(/[^0-9+]/g, "")}`}
                                                className="inline-flex items-center min-h-11 underline text-primary-700 dark:text-primary-400"
                                            >
                                                {reservation.phone}
                                            </a>
                                        </Detail>
                                        <Detail label={t("dineReservations.partySize")}>{reservation.party_size}</Detail>
                                        <Detail label={t("dineReservations.table")}>
                                            {reservation.table_name
                                                ? tableLabel(reservation.table_name, reservation.area_name)
                                                : t("dineReservations.removedTable")}
                                        </Detail>
                                        {reservation.note && (
                                            <Detail label={t("dineReservations.note")}>{reservation.note}</Detail>
                                        )}
                                    </dl>
                                </div>
                                {reservation.status === "booked" && (
                                    <div className="flex flex-wrap gap-2">
                                        {MARKS.map((status) => (
                                            <button
                                                key={status}
                                                type="button"
                                                onClick={() => mark(reservation, status)}
                                                aria-label={`${t(`dineReservations.actions.${status}`)}: ${reservation.guest_name}`}
                                                className={rowButton}
                                            >
                                                {t(`dineReservations.actions.${status}`)}
                                            </button>
                                        ))}
                                        <button
                                            type="button"
                                            onClick={() => openForm(reservation)}
                                            aria-label={`${t("dineReservations.edit")}: ${reservation.guest_name}`}
                                            className={rowButton}
                                        >
                                            {t("dineReservations.edit")}
                                        </button>
                                    </div>
                                )}
                            </li>
                        ))}
                    </ul>
                ) : (
                    <p className="p-8 text-center text-slate-500 dark:text-slate-400">{t("dineReservations.empty")}</p>
                )}
            </div>

            <Modal
                show={modalOpen}
                onClose={() => setModalOpen(false)}
                title={editing ? t("dineReservations.editTitle") : t("dineReservations.add")}
                maxWidth="lg"
            >
                <form onSubmit={submit} className="space-y-4">
                    {field("guest_name", "guestName", { maxLength: 100, required: true, autoFocus: true })}
                    <div className="grid gap-4 sm:grid-cols-2">
                        {field("phone", "phone", { type: "tel", maxLength: 30, required: true })}
                        {field("party_size", "partySize", { type: "number", min: 1, max: 100, required: true })}
                        {field("reserved_date", "date", { type: "date", required: true })}
                        {field("reserved_time", "time", { type: "time", required: true })}
                    </div>
                    <Select
                        id="dine_table_id"
                        label={t("dineReservations.table")}
                        value={data.dine_table_id}
                        onChange={(e) => setData("dine_table_id", e.target.value)}
                        error={errors.dine_table_id}
                        required
                    >
                        <option value="">{t("dineReservations.chooseTable")}</option>
                        {choices.map((table) => (
                            <option key={table.id} value={table.id}>
                                {tableLabel(table.name, table.area_name)}
                            </option>
                        ))}
                    </Select>
                    {field("note", "note", { maxLength: 500 })}
                    <div className="flex items-center gap-3">
                        <button
                            type="submit"
                            disabled={processing}
                            className="inline-flex items-center px-4 py-2.5 min-h-11 rounded-xl bg-primary-500 hover:bg-primary-600 disabled:opacity-60 text-white text-sm font-semibold transition-colors"
                        >
                            {t("common.buttons.save")}
                        </button>
                        <button type="button" onClick={() => setModalOpen(false)} className={rowButton}>
                            {t("common.buttons.close")}
                        </button>
                    </div>
                </form>
            </Modal>
        </>
    );
}

Index.layout = (page) => <DashboardLayout children={page} />;
