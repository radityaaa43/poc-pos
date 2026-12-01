import { act, cleanup, renderHook } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import useReadyScreenState from "./useReadyScreenState";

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

        expect(result.current).toEqual({ state: "inactive" });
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

    it("never asks for a link that was dead on arrival", async () => {
        renderHook(() => useReadyScreenState("/s", { state: "inactive", outlet: null }));

        await wait(20000);

        expect(fetch).not.toHaveBeenCalled();
    });
});
