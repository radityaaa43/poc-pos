import React from "react";
import { Head } from "@inertiajs/react";
import { IconCircleCheck, IconClock } from "@tabler/icons-react";
import useReadyScreenState from "@/Hooks/useReadyScreenState";
import i18n from "@/i18n";

const COLUMNS = [
    ["preparing", <IconClock key="icon" size={36} aria-hidden="true" />],
    ["ready", <IconCircleCheck key="icon" size={36} aria-hidden="true" />],
];

/** The order-ready screen a link opens on a TV (REQ-012). No login; it shows its own outlet only. */
export default function ReadyScreen({ state, language, outlet, screenName, stateUrl }) {
    const screen = useReadyScreenState(stateUrl, { state, outlet });
    // The screen's own language, whatever this TV's browser prefers. changeLanguage would store a choice on the TV.
    const t = i18n.getFixedT(language ?? "id");

    return (
        <main className="flex min-h-screen flex-col bg-slate-950 p-6 text-white">
            <Head title={screenName ?? t("readyScreen.admin.title")}>
                <meta name="robots" content="noindex,nofollow" />
            </Head>

            {screen.state === "inactive" ? (
                // A dead link has no known language, so the line is in both.
                <h1 className="m-auto text-center text-4xl font-bold">
                    {i18n.getFixedT("id")("readyScreen.public.inactive")} /{" "}
                    <span lang="en">{i18n.getFixedT("en")("readyScreen.public.inactive")}</span>
                </h1>
            ) : (
                <>
                    <header lang={language} className="flex items-baseline justify-between gap-4">
                        <h1 className="text-3xl font-bold">{screen.outlet}</h1>
                        {screen.clock && <p className="text-lg text-slate-300">{t("readyScreen.public.updated", { time: screen.clock })}</p>}
                    </header>
                    {screen.state === "disabled" ? (
                        <p lang={language} role="status" className="m-auto text-center text-4xl font-bold">
                            {t("readyScreen.public.disabled")}
                        </p>
                    ) : (
                        <div lang={language} className="mt-6 grid flex-1 grid-cols-2 gap-6">
                            {COLUMNS.map(([column, icon]) => (
                                <section key={column} aria-labelledby={`ready-screen-${column}`} className="rounded-2xl border border-slate-700 p-6">
                                    <h2 id={`ready-screen-${column}`} className="flex items-center gap-3 text-3xl font-semibold">
                                        {icon}
                                        {t(`readyScreen.public.${column}`)}
                                    </h2>
                                    {/* Screen readers hear the numbers as they change. */}
                                    <ul aria-live="polite" aria-labelledby={`ready-screen-${column}`} className="mt-6 flex flex-wrap gap-x-10 gap-y-4 text-5xl font-bold tabular-nums">
                                        {(screen[column] ?? []).map((number) => (
                                            <li key={number}>{number}</li>
                                        ))}
                                    </ul>
                                </section>
                            ))}
                        </div>
                    )}
                </>
            )}
        </main>
    );
}
