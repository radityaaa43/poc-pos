import React, { useLayoutEffect, useRef, useState } from "react";
import { Head } from "@inertiajs/react";
import { IconBellRinging, IconCircleCheck, IconClock, IconVolume } from "@tabler/icons-react";
import useReadyScreenState from "@/Hooks/useReadyScreenState";
import i18n from "@/i18n";
import playChime from "@/Utils/readyChime";

const COLUMNS = [
    ["preparing", <IconClock key="icon" size={36} aria-hidden="true" />],
    ["ready", <IconCircleCheck key="icon" size={36} aria-hidden="true" />],
];

/**
 * One column: as many numbers as fit whole, and beside the title how many are not shown (the server's `cut` beyond 30
 * included), because nobody scrolls a TV (REQ-012 BR-3).
 */
function Column({ id, icon, title, numbers, fresh, cut, more, stale }) {
    const list = useRef(null);
    const [hidden, setHidden] = useState(0);

    // After every render: the numbers, the marks and the banner all move what fits.
    useLayoutEffect(() => {
        const fit = () => {
            const box = list.current;
            let outside = 0;
            for (const item of box.children) {
                const out = item.offsetTop + item.offsetHeight > box.clientHeight;
                // Keeps its place, so what fits does not change by hiding it.
                item.style.visibility = out ? "hidden" : "";
                if (out) outside++;
            }
            setHidden(outside);
        };
        fit();
        window.addEventListener("resize", fit);
        return () => window.removeEventListener("resize", fit);
    });

    return (
        <section aria-labelledby={id} className={`flex min-h-0 flex-col rounded-2xl border border-slate-700 p-6 ${stale ? "opacity-50" : ""}`}>
            <div className="flex items-center justify-between gap-4 text-3xl font-semibold">
                <h2 id={id} className="flex items-center gap-3">
                    {icon}
                    {title}
                </h2>
                {hidden + cut > 0 && <p>{more(hidden + cut)}</p>}
            </div>
            {/* Screen readers hear the numbers as they change. The padding keeps the mark's frame inside the clipped box. */}
            <ul ref={list} aria-live="polite" aria-labelledby={id} className="relative mt-4 flex min-h-0 flex-1 flex-wrap content-start gap-x-10 gap-y-4 overflow-hidden p-1 text-[clamp(3rem,7vw,7rem)] font-bold leading-none tabular-nums">
                {numbers.map((number) => {
                    const isNew = Boolean(fresh?.has(number));

                    // Marked by a bell and a frame, not by colour or movement alone.
                    return (
                        <li key={number} data-new={isNew || undefined} className={`flex items-center gap-2 ${isNew ? "animate-pulse rounded-xl ring-4 ring-amber-300 motion-reduce:animate-none" : ""}`}>
                            {isNew && <IconBellRinging className="h-[0.7em] w-[0.7em] shrink-0" aria-hidden="true" />}
                            {number}
                        </li>
                    );
                })}
            </ul>
        </section>
    );
}

/** The order-ready screen a link opens on a TV (REQ-012). No login; it shows its own outlet only. */
export default function ReadyScreen({ state, language, outlet, screenName, stateUrl, chime }) {
    // A browser plays sound only after a tap. Kept for this page load only: nothing is stored on the TV.
    const audio = useRef(null);
    const [unlocked, setUnlocked] = useState(false);
    const Audio = globalThis.AudioContext ?? globalThis.webkitAudioContext;
    const screen = useReadyScreenState(
        stateUrl,
        { state, outlet, chime },
        {
            onReady: (_, answer) => {
                if (answer.chime && audio.current) playChime(audio.current);
            },
        },
    );
    // The screen's own language, whatever this TV's browser prefers. changeLanguage would store a choice on the TV.
    const t = i18n.getFixedT(language ?? "id");
    const active = screen.state === "active";

    const unlock = () => {
        audio.current = new Audio();
        audio.current.resume();
        setUnlocked(true);
    };

    return (
        <main className="flex h-screen flex-col overflow-hidden bg-slate-950 p-6 text-white">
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
                    <header lang={language} className="flex items-center justify-between gap-4">
                        <h1 className="text-3xl font-bold">{screen.outlet}</h1>
                        <div className="flex items-center gap-4">
                            {screen.clock && <p className="text-lg text-slate-300">{t("readyScreen.public.updated", { time: screen.clock })}</p>}
                            {active && screen.chime && Audio && !unlocked && (
                                <button type="button" onClick={unlock} className="inline-flex min-h-[44px] items-center gap-2 rounded-lg bg-white px-4 text-lg font-semibold text-slate-950">
                                    <IconVolume size={24} aria-hidden="true" />
                                    {t("readyScreen.public.soundOn")}
                                </button>
                            )}
                        </div>
                    </header>
                    {screen.state === "disabled" ? (
                        <p lang={language} role="status" className="m-auto text-center text-4xl font-bold">
                            {t("readyScreen.public.disabled")}
                        </p>
                    ) : (
                        <>
                            {screen.stale && (
                                <p lang={language} role="alert" className="mt-4 rounded-lg bg-amber-500 p-4 text-center text-2xl font-semibold text-slate-950">
                                    {t("readyScreen.public.disconnected")}
                                </p>
                            )}
                            <div lang={language} className="mt-6 grid min-h-0 flex-1 grid-cols-2 grid-rows-1 gap-6">
                                {COLUMNS.map(([column, icon]) => (
                                    <Column
                                        key={column}
                                        id={`ready-screen-${column}`}
                                        icon={icon}
                                        title={t(`readyScreen.public.${column}`)}
                                        numbers={screen[column] ?? []}
                                        fresh={column === "ready" ? screen.fresh : undefined}
                                        cut={screen[`${column}_more`] ?? 0}
                                        more={(count) => t("readyScreen.public.more", { count })}
                                        stale={screen.stale}
                                    />
                                ))}
                            </div>
                        </>
                    )}
                </>
            )}
        </main>
    );
}
