import { beforeEach, describe, expect, it, vi } from "vitest";
import { fireEvent, render, screen, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { router } from "@inertiajs/react";
import i18n from "@/i18n";
import MenuSoldOut from "./MenuSoldOut";

vi.mock("@inertiajs/react", async (importActual) => ({
    ...(await importActual()),
    Head: () => null,
}));
vi.mock("@/Layouts/DashboardLayout", () => ({ default: ({ children }) => children }));

const props = (over = {}) => ({
    filters: { month: "2026-06" },
    outlet: { id: 1, name: "Outlet Pusat" },
    usage: { marks: 4, top: [{ menu: "Nasi", marks: 3 }, { menu: "Teh", marks: 1 }] },
    rejections: { state: "on", started_on: "2026-06-05", after_days: 11, before: 2, after: 1 },
    ...over,
});

describe("Sold-out menu report page (#709)", () => {
    beforeEach(async () => {
        window.route = (name) => `/${name}`;
        await i18n.changeLanguage("id");
    });

    it("shows the month's marks and the menus marked most often", () => {
        render(<MenuSoldOut {...props()} />);

        expect(screen.getByRole("heading", { name: "Menu habis" })).toBeInTheDocument();
        expect(screen.getByText("Tanda habis bulan ini: 4")).toBeInTheDocument();
        const table = screen.getByRole("table", { name: "Menu paling sering habis" });
        expect(within(table).getByRole("columnheader", { name: "Jumlah tanda" })).toBeInTheDocument();
        expect(within(table).getAllByRole("row").map((row) => row.textContent)).toEqual(["MenuJumlah tanda", "Nasi3", "Teh1"]);
    });

    it("says nothing was marked this month, with no table", () => {
        render(<MenuSoldOut {...props({ usage: { marks: 0, top: [] } })} />);

        const usage = screen.getByTestId("sold-out-usage");
        expect(within(usage).getByText("Belum ada menu yang ditandai habis bulan ini.")).toBeInTheDocument();
        expect(within(usage).queryByRole("table")).not.toBeInTheDocument();
    });

    it("compares the rejections before and after the first mark", () => {
        render(<MenuSoldOut {...props()} />);

        const block = screen.getByTestId("sold-out-rejections");
        expect(within(block).getByText("Mulai menandai 5 Juni 2026")).toBeInTheDocument();
        expect(within(block).getByText("Periode sesudah baru 11 hari.")).toBeInTheDocument();
        expect(within(block).getAllByRole("row").map((row) => row.textContent)).toEqual([
            "SebelumSesudah",
            "Pesanan QR ditolak karena habis21",
        ]);
    });

    it("drops the short-period note after thirty days", () => {
        render(<MenuSoldOut {...props({ rejections: { state: "on", started_on: "2026-04-01", after_days: 30, before: 0, after: 0 } })} />);

        expect(screen.queryByText(/Periode sesudah baru/)).not.toBeInTheDocument();
    });

    it("shows only the never-marked sentence in the rejection block", () => {
        render(<MenuSoldOut {...props({ rejections: { state: "never" } })} />);

        expect(screen.getByTestId("sold-out-rejections")).toHaveTextContent(/^Outlet ini belum pernah menandai menu habis\.$/);
    });

    it("asks the server for the picked month", async () => {
        const get = vi.spyOn(router, "get").mockImplementation(() => {});
        render(<MenuSoldOut {...props()} />);

        fireEvent.change(screen.getByLabelText("Bulan"), { target: { value: "2026-05" } });
        await userEvent.click(screen.getByRole("button", { name: "Terapkan" }));

        expect(get).toHaveBeenCalledWith("/reports.menu-sold-out.index", { month: "2026-05" }, expect.any(Object));
        get.mockRestore();
    });

    it("shows only the no-outlet message without an outlet", () => {
        render(<MenuSoldOut {...props({ outlet: null, usage: null, rejections: null })} />);

        expect(screen.getByRole("status")).toHaveTextContent("Belum ada outlet yang bisa Anda akses.");
        expect(screen.queryByRole("button", { name: "Terapkan" })).not.toBeInTheDocument();
    });

    it("reads in English", async () => {
        await i18n.changeLanguage("en");
        render(<MenuSoldOut {...props()} />);

        expect(screen.getByText("Sold-out marks this month: 4")).toBeInTheDocument();
        expect(screen.getByRole("table", { name: "Menus most often sold out" })).toBeInTheDocument();
        expect(screen.getByText("Started marking 5 June 2026")).toBeInTheDocument();
        expect(screen.getByText("QR orders rejected as sold out")).toBeInTheDocument();
    });
});
