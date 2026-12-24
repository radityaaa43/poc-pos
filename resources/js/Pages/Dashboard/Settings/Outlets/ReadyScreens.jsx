import { useEffect, useRef, useState } from "react";
import { Head, Link, router, useForm, usePage } from "@inertiajs/react";
import { useTranslation } from "react-i18next";
import toast from "react-hot-toast";
import DashboardLayout from "@/Layouts/DashboardLayout";
import Input from "@/Components/Dashboard/Input";

const button = "min-h-11 rounded-xl px-4 text-sm font-medium disabled:cursor-not-allowed disabled:opacity-50";
const primary = `${button} bg-primary-500 text-white hover:bg-primary-600`;
const quiet = `${button} border border-slate-200 text-slate-700 hover:bg-slate-50 dark:border-slate-700 dark:text-slate-200 dark:hover:bg-slate-800`;
const card = "rounded-2xl border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900";

/** An outlet's order-ready screens (REQ-012 AC-03). A screen's link is shown once, right after it is made. */
export default function ReadyScreens({ outlet, screens = [], feature_enabled: enabled = false, uptime = null }) {
    const { flash, errors: pageErrors } = usePage().props;
    const { t, i18n } = useTranslation();
    const [adding, setAdding] = useState(false);
    const [busy, setBusy] = useState(false);
    const linkInput = useRef(null);
    const { data, setData, post, processing, errors, reset } = useForm({ name: "", language: "id" });

    useEffect(() => {
        if (flash?.success) toast.success(flash.success);
    }, [flash]);

    const create = (event) => {
        event.preventDefault();
        post(route("settings.outlets.ready-screens.store", outlet.id), {
            preserveScroll: true,
            onSuccess: () => {
                reset();
                setAdding(false);
            },
        });
    };

    const change = (method, name, screen) => {
        setBusy(true);
        // visit, not router[method]: post takes data before options, delete does not.
        router.visit(route(name, [outlet.id, screen.id]), {
            method,
            preserveState: true,
            preserveScroll: true,
            onError: (failed) => toast.error(failed.screen ?? t("readyScreen.admin.failed")),
            onFinish: () => setBusy(false),
        });
    };

    const regenerate = (screen) => change("post", "settings.outlets.ready-screens.regenerate", screen);
    const revoke = (screen) => change("delete", "settings.outlets.ready-screens.revoke", screen);

    const copy = async () => {
        try {
            await navigator.clipboard.writeText(flash.readyScreenLink);
            toast.success(t("readyScreen.admin.copied"));
        } catch {
            // No clipboard (an http TV network, a refused permission): leave the link selected to copy by hand.
            linkInput.current?.select();
        }
    };

    return (
        <DashboardLayout>
            <Head title={t("readyScreen.admin.title")} />
            <div className="max-w-3xl space-y-6">
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <div>
                        <h1 className="text-2xl font-bold text-slate-900 dark:text-white">{t("readyScreen.admin.title")}</h1>
                        <p className="mt-1 text-sm text-slate-500 dark:text-slate-400">{outlet.name}</p>
                    </div>
                    <div className="flex gap-2">
                        <Link href={route("settings.outlets.index")} className={`${quiet} inline-flex items-center`}>{t("readyScreen.admin.back")}</Link>
                        <button type="button" className={primary} disabled={!enabled} onClick={() => setAdding(true)}>{t("readyScreen.admin.add")}</button>
                    </div>
                </div>

                {!enabled && <p className="rounded-xl bg-warning-50 p-3 text-sm text-warning-700 dark:bg-warning-950/30 dark:text-warning-300">{t("readyScreen.admin.off")}</p>}
                {/* A refusal also reaches a closed form, for example when the feature was just turned off. */}
                {!adding && pageErrors?.name && <p className="text-sm text-danger-500" role="alert">{pageErrors.name}</p>}

                {flash?.readyScreenLink && (
                    <section role="status" className={`${card} space-y-3`}>
                        <label htmlFor="screen-link" className="block font-semibold text-slate-800 dark:text-white">{t("readyScreen.admin.linkTitle")}</label>
                        <div className="flex flex-wrap gap-2">
                            <input id="screen-link" ref={linkInput} readOnly value={flash.readyScreenLink} onFocus={(event) => event.target.select()} className="h-11 min-w-0 flex-1 rounded-xl border border-slate-200 bg-slate-50 px-4 text-sm dark:border-slate-700 dark:bg-slate-800 dark:text-slate-200" />
                            <button type="button" className={primary} onClick={copy}>{t("readyScreen.admin.copy")}</button>
                        </div>
                        <p className="text-sm text-slate-500 dark:text-slate-400">{t("readyScreen.admin.linkHint")}</p>
                    </section>
                )}

                {adding && enabled && (
                    <form onSubmit={create} className={`${card} space-y-4`}>
                        <Input label={t("readyScreen.admin.name")} maxLength={60} value={data.name} errors={errors.name} onChange={(event) => setData("name", event.target.value)} autoFocus />
                        <div>
                            <label htmlFor="screen-language" className="mb-2 block text-sm font-medium text-slate-700 dark:text-slate-300">{t("readyScreen.admin.language")}</label>
                            <select id="screen-language" value={data.language} onChange={(event) => setData("language", event.target.value)} className="h-11 w-full rounded-xl border border-slate-200 bg-slate-50 px-4 text-sm dark:border-slate-700 dark:bg-slate-800 dark:text-slate-200">
                                <option value="id">Indonesia</option>
                                <option value="en">English</option>
                            </select>
                            {errors.language && <p className="mt-1 text-xs text-danger-500">{errors.language}</p>}
                        </div>
                        <button type="submit" className={primary} disabled={processing}>{t("readyScreen.admin.create")}</button>
                    </form>
                )}

                {uptime && (
                    <div className={card}>
                        <p className="font-semibold text-slate-800 dark:text-white">
                            {uptime.percent === null ? t("readyScreen.uptime.figureNone") : t("readyScreen.uptime.figure", { percent: uptime.percent })}
                        </p>
                        <p className="mt-1 text-sm text-slate-500 dark:text-slate-400">{t("readyScreen.uptime.note")}</p>
                    </div>
                )}

                <div className={card}>
                    {screens.length === 0 && <p className="text-center text-sm text-slate-500 dark:text-slate-400">{t("readyScreen.admin.empty")}</p>}
                    <ul className="divide-y divide-slate-100 dark:divide-slate-800">
                        {screens.map((screen) => (
                            <li key={screen.id} className="flex flex-wrap items-center justify-between gap-3 py-3 first:pt-0 last:pb-0">
                                <div>
                                    <p className="font-semibold text-slate-800 dark:text-white">{screen.name}</p>
                                    <p className="text-sm text-slate-500 dark:text-slate-400">
                                        {screen.language === "en" ? "English" : "Indonesia"} · <span>{t(`readyScreen.admin.${screen.status}`)}</span>
                                    </p>
                                    <p className="text-sm text-slate-500 dark:text-slate-400">
                                        {t("readyScreen.admin.lastSeen")}: {screen.last_seen_at ? new Date(screen.last_seen_at).toLocaleString(i18n.language) : t("readyScreen.admin.never")}
                                    </p>
                                </div>
                                {screen.status === "active" && (
                                    <div className="flex gap-2">
                                        <button type="button" className={quiet} disabled={busy} onClick={() => regenerate(screen)}>{t("readyScreen.admin.regenerate")}</button>
                                        <button type="button" className={`${button} border border-danger-300 text-danger-600 hover:bg-danger-50`} disabled={busy} onClick={() => revoke(screen)}>{t("readyScreen.admin.revoke")}</button>
                                    </div>
                                )}
                            </li>
                        ))}
                    </ul>
                </div>
            </div>
        </DashboardLayout>
    );
}
