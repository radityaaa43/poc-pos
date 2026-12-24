import { useTranslation } from "react-i18next";

const day = (value) => {
    const date = new Date(`${value}T00:00:00`);

    // The filter comes from the URL: show a value that is no date as it is instead of crashing on it.
    return Number.isNaN(date.getTime())
        ? value
        : new Intl.DateTimeFormat("id-ID", { dateStyle: "medium" }).format(date);
};

const periodText = (t, start, end) => {
    if (start && end) return t("reportFigures.periodRange", { start: day(start), end: day(end) });
    if (start) return t("reportFigures.periodSince", { date: day(start) });
    if (end) return t("reportFigures.periodUntil", { date: day(end) });

    return t("reportFigures.periodAll");
};

// The period the server applied to the figures on the page.
export default function PeriodLine({ filters }) {
    const { t } = useTranslation();

    return (
        <p className="text-sm text-slate-500 dark:text-slate-400">
            {t("reportFigures.period", { period: periodText(t, filters?.start_date, filters?.end_date) })}
        </p>
    );
}
