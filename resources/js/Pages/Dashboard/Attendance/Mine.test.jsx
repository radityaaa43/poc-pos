import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { fireEvent, render, screen, within } from "@testing-library/react";
import { router } from "@inertiajs/react";
import i18n from "@/i18n";
import Mine from "./Mine";

vi.mock("@inertiajs/react", async (importActual) => ({
    ...(await importActual()),
    Head: () => null,
}));
vi.mock("@/Layouts/DashboardLayout", () => ({ default: ({ children }) => children }));

const entry = (over = {}) => ({
    id: 1,
    date: "2026-12-14",
    outlet: "Pusat",
    in: "08:02",
    out: "16:30",
    minutes: 508,
    status: "done",
    corrected: false,
    added: false,
    ...over,
});
const filters = { month: "2026-12" };

describe("My attendance page", () => {
    beforeEach(async () => {
        window.route = (name) => `/${name}`;
        vi.spyOn(router, "get").mockImplementation(() => {});
        await i18n.changeLanguage("id");
    });
    afterEach(() => vi.restoreAllMocks());

    it("shows the title, the columns and a finished entry with its duration", () => {
        render(<Mine filters={filters} entries={[entry()]} />);

        expect(screen.getByRole("heading", { name: "Absensi saya" })).toBeTruthy();
        expect(screen.getAllByRole("columnheader").map((h) => h.textContent)).toEqual([
            "Tanggal", "Outlet", "Masuk", "Pulang", "Durasi", "Status",
        ]);
        const cells = within(screen.getAllByRole("row")[1]).getAllByRole("cell").map((c) => c.textContent);
        expect(cells).toEqual(["2026-12-14", "Pusat", "08:02", "16:30", "8 jam 28 menit", "Selesai"]);
    });

    it("shows a dash for the missing clock-out and duration of open and missed entries", () => {
        render(<Mine filters={filters} entries={[
            entry({ id: 1, out: null, minutes: null, status: "open" }),
            entry({ id: 2, out: null, minutes: null, status: "missed" }),
        ]} />);

        const [open, missed] = screen.getAllByRole("row").slice(1).map((r) => within(r).getAllByRole("cell").map((c) => c.textContent));
        expect(open).toEqual(["2026-12-14", "Pusat", "08:02", "-", "-", "Masuk"]);
        expect(missed.slice(3)).toEqual(["-", "-", "Lupa absen pulang"]);
    });

    it("shows the voided status and the corrected and added tags", () => {
        render(<Mine filters={filters} entries={[
            entry({ id: 1, status: "voided" }),
            entry({ id: 2, corrected: true }),
            entry({ id: 3, added: true }),
        ]} />);

        expect(screen.getByText("Dibatalkan")).toBeTruthy();
        expect(screen.getByText("Dikoreksi")).toBeTruthy();
        expect(screen.getByText("Ditambahkan manajer")).toBeTruthy();
    });

    it("shows a plain line when the month has no entries", () => {
        render(<Mine filters={filters} entries={[]} />);

        expect(screen.getByText("Belum ada absen di bulan ini.")).toBeTruthy();
        expect(screen.queryByRole("table")).toBeNull();
    });

    it("reloads for the chosen month", () => {
        render(<Mine filters={filters} entries={[]} />);

        fireEvent.change(screen.getByLabelText("Bulan"), { target: { value: "2026-11" } });

        expect(router.get).toHaveBeenCalledWith("/attendance.mine", { month: "2026-11" }, expect.any(Object));
    });
});
