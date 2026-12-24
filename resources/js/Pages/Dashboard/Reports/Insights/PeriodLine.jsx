const day = (value) => {
    const date = new Date(`${value}T00:00:00`);

    // The filter comes from the URL: show a value that is no date as it is instead of crashing on it.
    return Number.isNaN(date.getTime())
        ? value
        : new Intl.DateTimeFormat("id-ID", { dateStyle: "medium" }).format(date);
};

const periodText = (start, end) => {
    if (start && end) return `${day(start)} – ${day(end)}`;
    if (start) return `sejak ${day(start)}`;
    if (end) return `sampai ${day(end)}`;

    return "semua waktu";
};

// The period the server applied to the figures on the page.
export default function PeriodLine({ filters }) {
    return (
        <p className="text-sm text-slate-500 dark:text-slate-400">
            Periode: {periodText(filters?.start_date, filters?.end_date)}
        </p>
    );
}
