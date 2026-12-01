import { useEffect, useState } from "react";

export const POLL_MS = 5000;

/**
 * An order-ready screen's poll (REQ-012): one request at a time, the next 5 seconds after the last one answered.
 * A 404 means the link is dead, so it stops. Any other failure keeps what is on screen and tries again.
 */
export default function useReadyScreenState(stateUrl, initial) {
    const [screen, setScreen] = useState(initial);
    const dead = screen.state === "inactive";

    useEffect(() => {
        if (dead) return undefined;

        let timer;
        let stopped = false;
        const poll = async () => {
            try {
                const response = await fetch(stateUrl, {
                    cache: "no-store",
                    headers: { Accept: "application/json" },
                    // A request that never answers would end the loop; old TV browsers have no timeout signal.
                    signal: AbortSignal.timeout?.(10000),
                });
                const next = response.status === 404 ? { state: "inactive" } : response.ok ? await response.json() : null;
                if (!stopped && next) setScreen(next);
                if (next?.state === "inactive") return;
            } catch {
                // Offline or an unreadable answer: keep the last one.
            }
            if (!stopped) timer = setTimeout(poll, POLL_MS);
        };
        poll();

        return () => {
            stopped = true;
            clearTimeout(timer);
        };
    }, [stateUrl, dead]);

    return screen;
}
