import React from "react";
import { act, cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import toast from "react-hot-toast";
import i18n from "@/i18n";
import Index from "./Index";

const post = vi.fn();
const get = vi.fn();
let errors = {};
let sent;

vi.mock("@inertiajs/react", async () => {
    const { useState } = await import("react");
    return {
        Head: () => null,
        router: { get: (...args) => get(...args) },
        usePage: () => ({ props: { flash: {} } }),
        useForm: (initial) => {
            const [data, set] = useState(initial);
            let shape = (values) => values;
            return {
                data,
                setData: (key, value) => set((current) => ({ ...current, [key]: value })),
                transform: (next) => {
                    shape = next;
                },
                post: (url, options) => {
                    sent = shape(data);
                    post(url, options);
                },
                reset: () => {},
                processing: false,
                errors,
            };
        },
    };
});
vi.mock("react-hot-toast", () => ({ default: { success: vi.fn(), error: vi.fn() } }));
vi.mock("@/Layouts/DashboardLayout", () => ({ default: ({ children }) => children }));

const rate = { id: 1, method: "qris", rate_percent: "0.70", fixed_amount: 0, effective_from: "2026-12-01" };
const methods = ["cash", "bank_transfer", "midtrans", "xendit", "qris"].map((method) =>
    method === "qris" ? { method, current: rate, history: [rate] } : { method, current: null, history: [] },
);
const page = () =>
    render(<Index outlets={[{ id: 3, name: "Malabar" }]} outletId={3} methods={methods} today="2026-12-01" />);
const card = (name) => within(screen.getByRole("region", { name }));
const text = (element) => element.textContent.replace(/\s/g, " ");

describe("payment fee rates", () => {
    beforeEach(async () => {
        globalThis.route = (name) => name;
        errors = {};
        sent = undefined;
        await i18n.changeLanguage("id");
    });
    afterEach(() => {
        cleanup();
        vi.clearAllMocks();
    });

    it("shows the current rate with its history, and Belum diatur with no number otherwise", () => {
        page();

        expect(text(card("QRIS").getByTestId("current-rate"))).toBe("0,7 % + Rp 0");
        expect(text(card("QRIS").getByRole("table"))).toContain("1 Des 2026");
        expect(card("Tunai").getByTestId("current-rate").textContent).toBe("Belum diatur");
        expect(card("Tunai").queryByRole("table")).toBeNull();
    });

    it("works out the example while typing and sends a comma percent as a dot", () => {
        page();
        const qris = card("QRIS");
        fireEvent.change(qris.getByLabelText("Persen"), { target: { value: "0,7" } });
        fireEvent.change(qris.getByLabelText("Biaya tetap per pembayaran (Rp)"), { target: { value: "0" } });

        expect(text(qris.getByText(/→ biaya/))).toBe("Rp 100.000 → biaya Rp 700");
        expect(qris.getByLabelText("Berlaku mulai").getAttribute("min")).toBe("2026-12-01");

        fireEvent.click(qris.getByRole("button", { name: "Simpan" }));
        expect(post).toHaveBeenCalledWith("payment-fees.store", expect.anything());
        expect(sent).toMatchObject({ outlet_id: 3, method: "qris", rate_percent: "0.7", effective_from: "2026-12-01" });
    });

    it("says there is no connection when the save cannot reach the server", () => {
        page();
        const qris = card("QRIS");
        fireEvent.change(qris.getByLabelText("Persen"), { target: { value: "1" } });
        fireEvent.submit(qris.getByRole("button", { name: "Simpan" }).closest("form"));

        act(() => post.mock.lastCall[1].onNetworkError(new Error("Network Error")));

        expect(toast.error).toHaveBeenCalledWith("Tidak ada koneksi. Tarif belum disimpan.");
        expect(qris.getByLabelText("Persen").value).toBe("1");
    });

    it("shows a refusal beside its field, and speaks English", async () => {
        errors = { rate_percent: "The percent must be 0 to 100, with at most two decimals." };
        await i18n.changeLanguage("en");
        page();

        expect(card("QRIS").getByText(errors.rate_percent)).toBeTruthy();
        expect(card("Cash").getByTestId("current-rate").textContent).toBe("Not set");
        expect(screen.getByRole("heading", { level: 1 }).textContent).toBe("Payment fees");
    });
});
