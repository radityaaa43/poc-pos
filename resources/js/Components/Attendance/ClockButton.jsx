import React, { useState } from "react";
import { router, usePage } from "@inertiajs/react";
import { useTranslation } from "react-i18next";
import toast from "react-hot-toast";
import { IconClockCheck, IconClockOff } from "@tabler/icons-react";

// Clock in/out for the signed-in user at the current outlet (REQ-015). Hidden without the permission or an outlet.
export default function ClockButton({ compact = false }) {
    const { t } = useTranslation();
    const { auth } = usePage().props;
    const [sending, setSending] = useState(false);

    if (!auth?.attendance || !auth?.currentOutlet) return null;

    const open = auth.attendance.open;

    const send = (name) => {
        // The server decides the time, so a queued offline click would stamp the wrong moment.
        if (!navigator.onLine) {
            toast.error(t("attendance.offline"));
            return;
        }
        setSending(true);
        router.post(route(name), {}, {
            preserveScroll: true,
            // The layouts do not toast the session flash; this message has its own key so no page toasts it twice.
            onSuccess: (page) => {
                const result = page.props.flash?.attendance;
                if (result) toast[result.type](result.message);
            },
            onFinish: () => setSending(false),
        });
    };

    const buttonClass =
        "inline-flex min-h-[44px] min-w-[44px] items-center justify-center gap-1.5 rounded-lg px-3 text-xs font-semibold transition-colors disabled:cursor-not-allowed disabled:opacity-60 sm:text-sm";
    // A compact bar shows the icon only on a phone; the text stays for screen readers.
    const textClass = compact ? "sr-only sm:not-sr-only" : "";

    return (
        <div data-testid="attendance-clock" className="flex items-center gap-2">
            {open ? (
                <>
                    <span className={`text-xs text-slate-500 dark:text-slate-400 ${textClass}`}>
                        {t("attendance.inSince", { time: open.since })}
                    </span>
                    <button
                        type="button"
                        disabled={sending}
                        onClick={() => send("attendance.clock-out")}
                        className={`${buttonClass} bg-amber-100 text-amber-800 hover:bg-amber-200 dark:bg-amber-950/40 dark:text-amber-300 dark:hover:bg-amber-950/60`}
                    >
                        <IconClockOff size={16} />
                        <span className={textClass}>{t("attendance.clockOut")}</span>
                    </button>
                </>
            ) : (
                <button
                    type="button"
                    disabled={sending}
                    onClick={() => send("attendance.clock-in")}
                    className={`${buttonClass} bg-emerald-100 text-emerald-800 hover:bg-emerald-200 dark:bg-emerald-950/40 dark:text-emerald-300 dark:hover:bg-emerald-950/60`}
                >
                    <IconClockCheck size={16} />
                    <span className={textClass}>{t("attendance.clockIn")}</span>
                </button>
            )}
        </div>
    );
}
