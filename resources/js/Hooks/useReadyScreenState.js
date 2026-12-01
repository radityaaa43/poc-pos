import { useEffect, useState } from "react";

export const POLL_MS = 5000;

/**
 * An order-ready screen's poll (REQ-012): one request at a time, the next 5 seconds after the last one answered.
 * A `{state: "inactive"}` answer means the link is dead, so it stops. Any other failure, a 404 without that body included,
 * keeps what is on screen and tries again.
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
                    signal: globalThis.AbortSignal?.timeout?.(10000),
                });
                const next = response.ok || response.status === 404 ? await response.json() : null;
                const dead = next?.state === "inactive";
                // A 404 from a proxy or a half-done deploy must not end the screen.
                if (!stopped && (response.ok || dead)) setScreen(next);
                if (dead) return;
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
