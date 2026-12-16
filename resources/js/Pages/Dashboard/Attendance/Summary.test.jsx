import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { fireEvent, render, screen, within } from "@testing-library/react";
import { router } from "@inertiajs/react";
import i18n from "@/i18n";
import Summary from "./Summary";

vi.mock("@inertiajs/react", async (importActual) => ({
    ...(await importActual()),
    Head: () => null,
}));
vi.mock("@/Layouts/DashboardLayout", () => ({ default: ({ children }) => children }));

const row = (over = {}) => ({
    user_id: 1,
    name: "Ann",
    deleted: false,
    days: 12,
    minutes: 5765,
    late_count: 2,
    late_minutes: 25,
    absent: 1,
    missed: 3,
    ...over,
});
const totals = { days: 12, minutes: 5765, late_count: 2, late_minutes: 25, absent: 1, missed: 3 };
const outlet = { id: 1, name: "Pusat" };
const filters = { month: "2026-12" };
const cellsOf = (tr) => within(tr).getAllByRole("cell").map((c) => c.textContent);

describe("Attendance summary page", () => {
    beforeEach(async () => {
        window.route = (name) => `/${name}`;
        vi.spyOn(router, "get").mockImplementation(() => {});
        await i18n.changeLanguage("id");
    });
    afterEach(() => vi.restoreAllMocks());

    // AC-22, AC-23
    it("shows the title, the columns, a row per staff member and the totals row", () => {
        render(<Summary outlet={outlet} filters={filters} rows={[row(), row({ user_id: 2, name: "Bob", days: 0, minutes: 0, late_count: 0, late_minutes: 0, absent: 0, missed: 0 })]} totals={totals} />);

        expect(screen.getByRole("heading", { name: "Rekap absensi" })).toBeTruthy();
        expect(screen.getAllByRole("columnheader").map((h) => h.textContent)).toEqual([
            "Staf", "Hari hadir", "Total jam", "Terlambat", "Tidak hadir", "Lupa absen pulang",
        ]);
        const [ann, bob, total] = screen.getAllByRole("row").slice(1).map(cellsOf);
        expect(ann).toEqual(["Ann", "12", "96 jam 5 menit", "2 kali, 25 menit", "1", "3"]);
        expect(bob).toEqual(["Bob", "0", "0 jam 0 menit", "0 kali, 0 menit", "0", "0"]);
        expect(total).toEqual(["Total", "12", "96 jam 5 menit", "2 kali, 25 menit", "1", "3"]);
    });

    it("writes the columns and the late and hours cells in English", async () => {
        await i18n.changeLanguage("en");
        render(<Summary outlet={outlet} filters={filters} rows={[row()]} totals={totals} />);

        expect(screen.getByRole("heading", { name: "Attendance summary" })).toBeTruthy();
        expect(screen.getAllByRole("columnheader").map((h) => h.textContent)).toEqual([
            "Staff", "Days present", "Total hours", "Late", "Absent", "Missed clock-outs",
        ]);
        expect(cellsOf(screen.getAllByRole("row")[1])).toEqual(["Ann", "12", "96 h 5 min", "2 times, 25 min", "1", "3"]);
    });

    // AC-25
    it("marks a deleted staff member", () => {
        render(<Summary outlet={outlet} filters={filters} rows={[row({ deleted: true })]} totals={totals} />);

        expect(screen.getByText("Ann (dihapus)")).toBeTruthy();
    });

    // AC-26
    it("shows a plain line and no table when the month has nothing", () => {
        render(<Summary outlet={outlet} filters={filters} rows={[]} totals={{ ...totals, days: 0 }} />);

        expect(screen.getByText("Belum ada absen atau jadwal di bulan ini.")).toBeTruthy();
        expect(screen.queryByRole("table")).toBeNull();
    });

    it("says the same in English", async () => {
        await i18n.changeLanguage("en");
        render(<Summary outlet={outlet} filters={filters} rows={[]} totals={totals} />);

        expect(screen.getByText("No attendance or schedule this month.")).toBeTruthy();
    });

    it("reloads for the chosen month", () => {
        render(<Summary outlet={outlet} filters={filters} rows={[]} totals={totals} />);

        fireEvent.change(screen.getByLabelText("Bulan"), { target: { value: "2026-11" } });

        expect(router.get).toHaveBeenCalledWith("/attendance.summary.index", { month: "2026-11" }, expect.any(Object));
    });

    it("has no links: nothing on the page points at a route the role may not open", () => {
        render(<Summary outlet={outlet} filters={filters} rows={[row()]} totals={totals} />);

        expect(screen.queryAllByRole("link")).toHaveLength(0);
    });
});
