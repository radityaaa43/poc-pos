import { act, cleanup, renderHook } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import useReadyScreenState, { FLASH_MS, RECONNECT_SILENT_MS, STALE_MS } from "./useReadyScreenState";

const first = { state: "active", outlet: "Malabar" };
const answer = (status, body) => ({ status, ok: status >= 200 && status < 300, json: async () => body });
const wait = (ms) => act(() => vi.advanceTimersByTimeAsync(ms));

describe("useReadyScreenState", () => {
    let fetch;

    beforeEach(() => {
        vi.useFakeTimers();
        fetch = vi.fn().mockResolvedValue(answer(200, { ...first, clock: "10:00" }));
        vi.stubGlobal("fetch", fetch);
    });
    afterEach(() => {
        cleanup();
        vi.useRealTimers();
        vi.unstubAllGlobals();
    });

    it("asks at once, then every 5 seconds, without caching", async () => {
        const { result, unmount } = renderHook(() => useReadyScreenState("/layar/x/state", first));
        await wait(0);

        expect(result.current.clock).toBe("10:00");
        expect(fetch).toHaveBeenCalledWith("/layar/x/state", expect.objectContaining({ cache: "no-store" }));

        await wait(4999);
        expect(fetch).toHaveBeenCalledTimes(1);
        await wait(1);
        expect(fetch).toHaveBeenCalledTimes(2);

        unmount();
        await wait(20000);
        expect(fetch).toHaveBeenCalledTimes(2);
    });

    it("never has two requests in flight", async () => {
        fetch.mockReturnValue(new Promise(() => {}));
        renderHook(() => useReadyScreenState("/s", first));

        await wait(30000);

        expect(fetch).toHaveBeenCalledTimes(1);
    });

    it("keeps asking on a TV browser without AbortSignal", async () => {
        vi.stubGlobal("AbortSignal", undefined);
        const { result } = renderHook(() => useReadyScreenState("/s", first));
        await wait(5000);
        expect(result.current.clock).toBe("10:00");
        expect(fetch).toHaveBeenCalledTimes(2);
    });
    it("stops for good on the dead-link answer", async () => {
        fetch.mockResolvedValue(answer(404, { state: "inactive" }));
        const { result } = renderHook(() => useReadyScreenState("/s", first));

        await wait(20000);

        expect(result.current).toEqual({ state: "inactive", stale: expect.any(Boolean), fresh: expect.any(Set) });
        expect(fetch).toHaveBeenCalledTimes(1);
    });

    it.each([
        ["a 404 that is not the app's answer", () => Promise.resolve(answer(404, { message: "Not Found" }))],
        ["a network error", () => Promise.reject(new TypeError("offline"))],
        ["a server error", () => Promise.resolve(answer(500, {}))],
        ["a throttled answer", () => Promise.resolve(answer(429, { message: "wait" }))],
    ])("keeps the last answer through %s and tries again", async (_, failure) => {
        const { result } = renderHook(() => useReadyScreenState("/s", first));
        await wait(0);
        fetch.mockImplementationOnce(failure);

        await wait(5000);
        expect(result.current.clock).toBe("10:00");
        await wait(5000);
        expect(fetch).toHaveBeenCalledTimes(3);
    });

    describe("what is new", () => {
        const lists = (ready, state = "active") => answer(200, { state, ready });
        const open = () => {
            const onReady = vi.fn();
            const hook = renderHook(() => useReadyScreenState("/s", first, { onReady }));
            return { ...hook, onReady, fresh: () => [...hook.result.current.fresh] };
        };

        it("takes the first answer as what is already there", async () => {
            fetch.mockResolvedValue(lists(["A001"]));
            const { onReady, fresh } = open();
            await wait(10000);

            expect(onReady).not.toHaveBeenCalled();
            expect(fresh()).toEqual([]);
        });

        it("marks the numbers that turned ready, once per answer, for 5 seconds", async () => {
            fetch.mockResolvedValue(lists(["A001", "A002", "A003"]));
            fetch.mockResolvedValueOnce(lists(["A001"]));
            const { onReady, fresh } = open();
            await wait(5000);

            expect(onReady).toHaveBeenCalledTimes(1);
            expect(onReady).toHaveBeenCalledWith(["A002", "A003"], { state: "active", ready: ["A001", "A002", "A003"] });
            await wait(FLASH_MS - 1);
            expect(fresh()).toEqual(["A002", "A003"]);
            await wait(1);
            expect(fresh()).toEqual([]);
            expect(onReady).toHaveBeenCalledTimes(1);
        });

        const cut = (ready) => answer(200, { state: "active", ready, ready_more: 1 });

        it("counts only the numbers ahead of the first one already shown when the column is cut", async () => {
            fetch.mockResolvedValue(cut(["A004", "A002", "A005", "A001"]));
            fetch.mockResolvedValueOnce(cut(["A003", "A002"])).mockResolvedValueOnce(cut(["A002", "A001"]));
            const { onReady } = open();

            await wait(5000);
            expect(onReady).not.toHaveBeenCalled();
            await wait(5000);
            expect(onReady).toHaveBeenCalledTimes(1);
            expect(onReady.mock.calls[0][0]).toEqual(["A004"]);
        });

        it("marks nothing when a cut column keeps no number already shown", async () => {
            fetch.mockResolvedValue(cut(["A004", "A003"]));
            fetch.mockResolvedValueOnce(lists(["A002", "A001"]));
            const { onReady, fresh } = open();
            await wait(10000);

            expect(onReady).not.toHaveBeenCalled();
            expect(fresh()).toEqual([]);
        });

        it("counts every new number of an uncut column, wherever it stands", async () => {
            fetch.mockResolvedValue(lists(["A003", "A002", "A001"]));
            fetch.mockResolvedValueOnce(lists(["A002"]));
            const { onReady } = open();
            await wait(5000);

            expect(onReady.mock.calls[0][0]).toEqual(["A003", "A001"]);
        });

        it("does not take the numbers of a screen switched back on as new", async () => {
            fetch.mockResolvedValue(lists(["A001"]));
            fetch.mockResolvedValueOnce(lists(["A001"])).mockResolvedValueOnce(lists([], "disabled"));
            const { onReady } = open();
            await wait(15000);

            expect(onReady).not.toHaveBeenCalled();
        });

        it("says it is out of date after 20 seconds without a good answer, and recovers by itself", async () => {
            fetch.mockRejectedValue(new TypeError("offline"));
            fetch.mockResolvedValueOnce(lists([]));
            const { result, onReady } = open();

            await wait(STALE_MS - 1);
            expect(result.current.stale).toBe(false);
            await wait(1);
            expect(result.current.stale).toBe(true);
            expect(result.current.ready).toEqual([]);

            fetch.mockResolvedValue(lists(["A001"]));
            await wait(5000);
            expect(result.current.stale).toBe(false);
            expect(result.current.ready).toEqual(["A001"]);
            // Away for less than a minute, so the number is news.
            expect(onReady).toHaveBeenCalledTimes(1);
        });

        it("counts a request that never answers", async () => {
            fetch.mockReturnValue(new Promise(() => {}));
            const { result } = open();
            await wait(STALE_MS);

            expect(result.current.stale).toBe(true);
        });

        it("comes back silently after more than a minute away", async () => {
            fetch.mockRejectedValue(new TypeError("offline"));
            fetch.mockResolvedValueOnce(lists([]));
            const { result, onReady, fresh } = open();
            await wait(RECONNECT_SILENT_MS);

            fetch.mockResolvedValue(lists(["A001"]));
            await wait(5000);
            expect(result.current.ready).toEqual(["A001"]);
            expect(onReady).not.toHaveBeenCalled();
            expect(fresh()).toEqual([]);

            fetch.mockResolvedValue(lists(["A001", "A002"]));
            await wait(5000);
            expect(onReady).toHaveBeenCalledTimes(1);
            expect(fresh()).toEqual(["A002"]);
        });
    });

    it("never asks for a link that was dead on arrival", async () => {
        renderHook(() => useReadyScreenState("/s", { state: "inactive", outlet: null }));

        await wait(20000);

        expect(fetch).not.toHaveBeenCalled();
    });
});
