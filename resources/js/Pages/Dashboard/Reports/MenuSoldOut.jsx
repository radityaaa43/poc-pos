import React, { useState } from "react";
import { Head, router } from "@inertiajs/react";
import { useTranslation } from "react-i18next";
import { IconSearch, IconToolsKitchen2 } from "@tabler/icons-react";
import DashboardLayout from "@/Layouts/DashboardLayout";
import Input from "@/Components/Dashboard/Input";

const cardClass =
    "rounded-2xl border border-slate-200 bg-white p-5 text-sm text-slate-600 dark:border-slate-800 dark:bg-slate-900 dark:text-slate-300";
const thClass = "px-4 py-3 text-xs font-semibold uppercase text-slate-500 dark:text-slate-400";
const tdClass = "px-4 py-3 text-right";
const rowClass = "border-t border-slate-100 dark:border-slate-800";

// The value is a plain `Y-m-d`: UTC keeps a browser west of UTC from showing the day before.
const formatDate = (value, language) =>
    new Intl.DateTimeFormat(language === "en" ? "en-GB" : "id-ID", {
        day: "numeric",
        month: "long",
        year: "numeric",
        timeZone: "UTC",
    }).format(new Date(value));

function Usage({ usage }) {
    const { t } = useTranslation();

    return (
        <section data-testid="sold-out-usage" className={`${cardClass} space-y-3`}>
            <p className="text-lg font-semibold text-slate-900 dark:text-white">
                {t("reports.menuSoldOut.marks", { count: usage.marks })}
            </p>
            {usage.marks === 0 ? (
                <p>{t("reports.menuSoldOut.noMarks")}</p>
            ) : (
                <div className="overflow-x-auto">
                    <table className="w-full">
                        <caption className="pb-2 text-left">{t("reports.menuSoldOut.topCaption")}</caption>
                        <thead>
                            <tr>
                                <th scope="col" className={`${thClass} text-left`}>{t("reports.menuSoldOut.menu")}</th>
                                <th scope="col" className={`${thClass} text-right`}>{t("reports.menuSoldOut.markCount")}</th>
                            </tr>
                        </thead>
                        <tbody>
                            {usage.top.map((row, index) => (
                                // Two menus can carry one name.
                                <tr key={`${index}-${row.menu}`} className={rowClass}>
                                    <th scope="row" className="break-words px-4 py-3 text-left font-medium">{row.menu}</th>
                                    <td className={tdClass}>{row.marks}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
        </section>
    );
}

function Rejections({ rejections }) {
    const { t, i18n } = useTranslation();

    if (rejections.state === "never") {
        return (
            <section data-testid="sold-out-rejections" className={cardClass}>
                <p>{t("reports.menuSoldOut.never")}</p>
            </section>
        );
    }

    return (
        <section data-testid="sold-out-rejections" className={`${cardClass} space-y-3`}>
            <p className="text-lg font-semibold text-slate-900 dark:text-white">
                {t("reports.menuSoldOut.startedOn", { date: formatDate(rejections.started_on, i18n.language) })}
            </p>
            {rejections.after_days < 30 && <p>{t("reports.menuSoldOut.shortAfter", { count: rejections.after_days })}</p>}
            <div className="overflow-x-auto">
                <table className="w-full">
                    <thead>
                        <tr>
                            <td />
                            <th scope="col" className={`${thClass} text-right`}>{t("reports.menuSoldOut.before")}</th>
                            <th scope="col" className={`${thClass} text-right`}>{t("reports.menuSoldOut.after")}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr className={rowClass}>
                            <th scope="row" className="px-4 py-3 text-left font-medium">{t("reports.menuSoldOut.rejectedRow")}</th>
                            <td className={tdClass}>{rejections.before}</td>
                            <td className={tdClass}>{rejections.after}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>
    );
}

/** REQ-014 success metrics (#709). Read only: the active outlet and one month. */
const MenuSoldOut = ({ filters, outlet = null, usage = null, rejections = null, errors = {} }) => {
    const { t } = useTranslation();
    const [month, setMonth] = useState(filters?.month ?? "");
    const [processing, setProcessing] = useState(false);

    const applyFilters = (event) => {
        event.preventDefault();
        setProcessing(true);
        router.get(route("reports.menu-sold-out.index"), month ? { month } : {}, {
            preserveScroll: true,
            preserveState: true,
            onFinish: () => setProcessing(false),
        });
    };

    return (
        <>
            <Head title={t("reports.menuSoldOut.title")} />

            <div className="space-y-6">
                <div>
                    <h1 className="flex items-center gap-2 text-2xl font-bold text-slate-900 dark:text-white">
                        <IconToolsKitchen2 size={28} className="text-primary-500" />
                        {t("reports.menuSoldOut.title")}
                    </h1>
                    {outlet && <p className="text-sm text-slate-500 dark:text-slate-400">{outlet.name}</p>}
                </div>

                {!outlet ? (
                    <p role="status" className={cardClass}>{t("reports.menuSoldOut.noOutlet")}</p>
                ) : (
                    <>
                        <form onSubmit={applyFilters} className={cardClass}>
                            <div className="grid items-end gap-4 md:grid-cols-3">
                                <Input
                                    type="month"
                                    label={t("reports.menuSoldOut.month")}
                                    value={month}
                                    onChange={(event) => setMonth(event.target.value)}
                                    errors={errors.month}
                                />
                                <button
                                    type="submit"
                                    disabled={processing}
                                    className="inline-flex h-11 items-center justify-center gap-2 rounded-xl bg-primary-500 px-6 font-medium text-white transition-colors hover:bg-primary-600 disabled:cursor-not-allowed disabled:opacity-60"
                                >
                                    <IconSearch size={18} />
                                    {t("reports.menuSoldOut.apply")}
                                </button>
                            </div>
                        </form>
                        <div className="space-y-6" aria-busy={processing}>
                            <Usage usage={usage} />
                            <Rejections rejections={rejections} />
                        </div>
                    </>
                )}
            </div>
        </>
    );
};

MenuSoldOut.layout = (page) => <DashboardLayout children={page} />;

export default MenuSoldOut;
