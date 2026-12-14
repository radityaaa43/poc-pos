import { useEffect, useRef, useState } from "react";

export const POLL_MS = 5000;
/** How long a number that just turned ready stays marked. */
export const FLASH_MS = 5000;
/** Without a good answer for this long, what is on screen may be out of date. */
export const STALE_MS = 20_000;
/** An answer this long after the last good one only says what is there: nothing in it is news. */
export const RECONNECT_SILENT_MS = 60_000;

const NOTHING = new Set();

/**
 * An order-ready screen's poll (REQ-012): one request at a time, the next 5 seconds after the last one answered.
 * A `{state: "inactive"}` answer means the link is dead, so it stops. Any other failure, a 404 without that body included,
 * keeps what is on screen and tries again.
 *
 * Adds `stale` (no good answer for 20 seconds) and `fresh`, the numbers that turned ready with the last answer, for 5
 * seconds. `onReady(numbers, answer)` is called once for each answer that brings any.
 */
export default function useReadyScreenState(stateUrl, initial, { onReady } = {}) {
    const [screen, setScreen] = useState(initial);
    const [fresh, setFresh] = useState(NOTHING);
    // The page itself is a server answer, but it lists no numbers (`ready: null`, nothing to compare the first poll with).
    const [answeredAt, setAnsweredAt] = useState(() => Date.now());
    const [staleSince, setStaleSince] = useState(null);
    const last = useRef({ at: answeredAt, ready: null, cut: false });
    const announce = useRef(onReady);
    const dead = screen.state === "inactive";

    useEffect(() => {
        announce.current = onReady;
    });

    // Timed from the last good answer, not from a failure, so a request that hangs counts too.
    useEffect(() => {
        const timer = setTimeout(() => setStaleSince(answeredAt), STALE_MS);
        return () => clearTimeout(timer);
    }, [answeredAt]);

    useEffect(() => {
        if (!fresh.size) return undefined;
        const timer = setTimeout(() => setFresh(NOTHING), FLASH_MS);
        return () => clearTimeout(timer);
    }, [fresh]);

    useEffect(() => {
        if (dead) return undefined;

        let timer;
        let stopped = false;
        const take = (next) => {
            const now = Date.now();
            const { at, ready, cut } = last.current;
            let added = [];
            if (ready && now - at <= RECONNECT_SILENT_MS) {
                const numbers = next.ready ?? [];
                // The list is the newest 30 only. With a cut one, a number behind a shown one may have slid in from beyond the cap.
                added =
                    cut || next.ready_more > 0
                        ? numbers.slice(0, Math.max(numbers.findIndex((number) => ready.has(number)), 0))
                        : numbers.filter((number) => !ready.has(number));
            }
            // A switched-off screen lists nothing, so whatever it lists when it comes back is not news either.
            last.current = { at: now, ready: next.state === "active" ? new Set(next.ready) : null, cut: next.ready_more > 0 };
            setScreen(next);
            setAnsweredAt(now);
            if (added.length) {
                setFresh(new Set(added));
                announce.current?.(added, next);
            }
        };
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
                if (!stopped && (response.ok || dead)) take(next);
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

    return { ...screen, stale: staleSince === answeredAt, fresh };
}
