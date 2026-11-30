import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { render, screen } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { router } from "@inertiajs/react";
import i18n from "@/i18n";
import SplitBill from "./SplitBill";

vi.mock("@inertiajs/react", async (importActual) => ({
    ...(await importActual()),
    Head: () => null,
}));
vi.mock("@/Layouts/DashboardLayout", () => ({ default: ({ children }) => children }));

const outlets = [
    { id: 1, code: "OA", name: "Outlet A" },
    { id: 2, code: "OB", name: "Outlet B" },
];
const summary = {
    month: "2026-03",
    paid_bills: 2,
    split_bills: 1,
    split_equal: 1,
    split_item: 0,
    split_percent: 50,
};
const renderPage = (overrides = {}, props = {}) => {
    const filters = { month: "2026-03", outlet_id: 1 };
    return render(<SplitBill filters={filters} outlets={outlets} summary={{ ...summary, ...overrides }} {...props} />);
};

const value = (label) => screen.getByText(label).parentElement.querySelector("dd");

describe("Split bill report page", () => {
    beforeEach(async () => {
        window.route = (name) => `/${name}`;
        vi.spyOn(router, "get").mockImplementation(() => {});
        await i18n.changeLanguage("id");
    });
    afterEach(() => vi.restoreAllMocks());

    it("shows the five values in Indonesian", () => {
        renderPage();

        expect(screen.getByRole("heading", { name: "Laporan Split Bill" })).toBeInTheDocument();
        expect(screen.getByText("Ringkasan 2026-03")).toBeInTheDocument();
        expect(value("Tagihan meja lunas")).toHaveTextContent("2");
        expect(value("Dibayar dengan split")).toHaveTextContent("1");
        expect(value("Bagi rata")).toHaveTextContent("1");
        expect(value("Per item")).toHaveTextContent("0");
        expect(value("Persentase split")).toHaveTextContent("50,0%");
    });

    it("reads in English", async () => {
        await i18n.changeLanguage("en");
        renderPage();

        expect(screen.getByRole("heading", { name: "Split Bill Report" })).toBeInTheDocument();
        expect(value("Split percentage")).toHaveTextContent("50.0%");
    });

    it("shows a dash for a month with no paid bill, and the empty line", () => {
        renderPage({ paid_bills: 0, split_bills: 0, split_equal: 0, split_item: 0, split_percent: null });

        expect(value("Persentase split")).toHaveTextContent("-");
        expect(screen.getByText("Belum ada tagihan meja lunas bulan ini")).toBeInTheDocument();
    });

    it("shows the outlet select only with more than one outlet and sends the query", async () => {
        renderPage();
        const select = screen.getByRole("combobox");
        expect(select).toBeInTheDocument();
        expect(select).not.toHaveTextContent("Semua outlet");

        await userEvent.click(screen.getByRole("button", { name: "Terapkan" }));
        expect(router.get).toHaveBeenCalledWith(
            "/reports.split-bill.index",
            { outlet_id: "1", month: "2026-03" },
            expect.anything(),
        );
    });

    it("hides the outlet select for one outlet and shows a validation error", () => {
        renderPage({}, { outlets: [outlets[0]], errors: { month: "Bulan tidak valid." } });

        expect(screen.queryByRole("combobox")).not.toBeInTheDocument();
        expect(screen.getByText("Bulan tidak valid.")).toBeInTheDocument();
    });
});
