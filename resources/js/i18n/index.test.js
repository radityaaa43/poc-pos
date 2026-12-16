import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

// One screen, one language (#761): the client takes the locale the server resolved and rendered as
// <html lang>, never the browser's own language or a value cached in localStorage.
const loadI18n = async ({ htmlLang, browserLang }) => {
    document.documentElement.lang = htmlLang;
    vi.spyOn(window.navigator, "language", "get").mockReturnValue(browserLang);
    vi.resetModules();

    return (await import("./index.js")).default;
};

afterEach(() => {
    document.documentElement.lang = "";
    vi.restoreAllMocks();
});

describe("i18n init", () => {
    it("is Indonesian for a server locale of id, in an English browser", async () => {
        const i18n = await loadI18n({ htmlLang: "id", browserLang: "en-US" });

        expect(i18n.language).toBe("id");
        expect(i18n.t("transactions.cartEmpty")).toBe("Keranjang kosong");
        expect(i18n.t("attendance.clockIn")).toBe("Absen masuk");
        expect(i18n.t("pos.payLater.hint")).toBe("Diproses sekarang, dibayar nanti. Ditandai Belum lunas.");
    });

    it("is English for a server locale of en, in an Indonesian browser", async () => {
        const i18n = await loadI18n({ htmlLang: "en", browserLang: "id-ID" });

        expect(i18n.language).toBe("en");
        expect(i18n.t("transactions.cartEmpty")).toBe("Cart is empty");
        expect(i18n.t("attendance.clockIn")).toBe("Clock in");
        expect(i18n.t("pos.payLater.hint")).toBe("Prepared now, paid later. Marked Unpaid.");
    });

    it("ignores a language cached in localStorage by an earlier visit", async () => {
        localStorage.setItem("i18nextLng", "en");
        const i18n = await loadI18n({ htmlLang: "id", browserLang: "en-US" });
        localStorage.clear();

        expect(i18n.language).toBe("id");
    });

    it("falls back to Indonesian when the page has no usable language", async () => {
        const i18n = await loadI18n({ htmlLang: "", browserLang: "en-US" });

        expect(i18n.language).toBe("id");
    });
});

describe("followServerLocale", () => {
    const reload = vi.fn();

    beforeEach(() => {
        reload.mockClear();
        vi.stubGlobal("location", { ...window.location, reload });
    });

    afterEach(() => vi.unstubAllGlobals());

    it("reloads when a visit brings another locale than the page was rendered in", async () => {
        await loadI18n({ htmlLang: "en", browserLang: "en-US" });
        const { followServerLocale } = await import("./index.js");

        followServerLocale({ props: { locale: { current: "id" } } });

        expect(reload).toHaveBeenCalledTimes(1);
    });

    it("stays put when the locale is the one the page was rendered in", async () => {
        await loadI18n({ htmlLang: "id", browserLang: "en-US" });
        const { followServerLocale } = await import("./index.js");

        followServerLocale({ props: { locale: { current: "id" } } });
        followServerLocale({ props: {} });

        expect(reload).not.toHaveBeenCalled();
    });
});
