// Whole days from today (in the app's time zone (APP_TIMEZONE), counted by the server) to the due date. Due today is not past due.
export const dueText = (t, days) => {
    if (days === 0) return t("notifications.dueToday");
    return days > 0 ? t("notifications.dueIn", { count: days }) : t("notifications.overdueBy", { count: -days });
};
