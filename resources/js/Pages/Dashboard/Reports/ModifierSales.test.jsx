import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { render, screen, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { router } from "@inertiajs/react";
import i18n from "@/i18n";
import ModifierSales from "./ModifierSales";

vi.mock("@inertiajs/react", async (importActual) => ({
    ...(await importActual()),
    Head: () => null,
}));
vi.mock("@/Layouts/DashboardLayout", () => ({ default: ({ children }) => children }));

const rows = (data) => ({ data, links: [], per_page: 50 });
const large = { modifier_option_id: 7, group_name: "Size", option_name: "Large", qty: 1200, revenue: 6000000 };
const renderPage = (data, filters = { start_date: null, end_date: null }, { usage = [], lineValue = { menus: [], total: null } } = {}) =>
    render(<ModifierSales rows={rows(data)} filters={filters} usage={usage} lineValue={lineValue} />);

describe("Sales per option report page", () => {
    beforeEach(async () => {
        window.route = (name) => `/${name}`;
        vi.spyOn(router, "get").mockImplementation(() => {});
        await i18n.changeLanguage("id");
    });
    afterEach(() => vi.restoreAllMocks());

    const optionTable = () =>
        screen.getAllByRole("table").find((table) => within(table).queryByRole("columnheader", { name: "Grup" }));

    it("lists group, option, quantity and revenue under the before-discounts heading", () => {
        renderPage([large]);
        const [head, row] = within(optionTable()).getAllByRole("row");

        expect(within(head).getAllByRole("columnheader").map((cell) => cell.textContent)).toEqual([
            "Grup",
            "Opsi",
            "Terjual",
            "Omzet opsi (sebelum diskon)",
        ]);
        expect(row.textContent.replace(/\s/g, "")).toBe("SizeLarge1.200Rp6.000.000");
    });

    it("reads in English", async () => {
        await i18n.changeLanguage("en");
        renderPage([large]);

        expect(screen.getByRole("heading", { name: "Sales per Option" })).toBeInTheDocument();
        expect(screen.getByRole("columnheader", { name: "Option revenue (before discounts)" })).toBeInTheDocument();
    });

    it("says so when the period has no option sales", () => {
        renderPage([]);

        expect(screen.getByText("Belum ada opsi terjual pada periode ini.")).toBeInTheDocument();
        expect(optionTable()).toBeUndefined();
    });

    const metrics = (usage, lineValue) => ({ usage, lineValue });

    it("shows usage as a percent with its line count, and the empty text for a month without lines", () => {
        renderPage([large], undefined, metrics(
            [
                { month: "2026-03", total: 3, paid: 1 },
                { month: "2026-04", total: 0, paid: 0 },
            ],
            { menus: [], total: { before: { lines: 0, average: null }, after: { lines: 0, average: null } } },
        ));

        expect(screen.getByRole("heading", { name: "Pemakaian modifier" })).toBeInTheDocument();
        expect(screen.getByText("33,3% (1 dari 3 baris)")).toBeInTheDocument();
        expect(screen.getByRole("row", { name: /2026-04/ })).toHaveTextContent("Belum ada penjualan menu ber-modifier");
    });

    it("shows line value before and after with the signed change, and a dash without a line", () => {
        renderPage([large], undefined, metrics([], {
            menus: [
                { product_id: 7, name: "Kopi Susu", before: { lines: 2, average: 20000 }, after: { lines: 2, average: 25000 } },
                { product_id: 8, name: "Teh", before: { lines: 1, average: 30000 }, after: { lines: 0, average: null } },
            ],
            total: { before: { lines: 3, average: 23333 }, after: { lines: 2, average: 25000 } },
        }));

        const valueTable = screen.getAllByRole("table").find((table) => within(table).queryByRole("columnheader", { name: "Menu" }));
        expect(within(valueTable).getByRole("columnheader", { name: "30 hari sebelum" })).toBeInTheDocument();
        expect(within(valueTable).getByRole("columnheader", { name: "30 hari sesudah" })).toBeInTheDocument();
        expect(within(valueTable).getByRole("columnheader", { name: "Perubahan" })).toBeInTheDocument();
        const coffee = within(valueTable).getAllByRole("row")[1];
        expect(coffee.textContent.replace(/\s/g, "")).toBe("KopiSusuRp20.000Rp25.000+Rp5.000(+25,0%)");
        const tea = within(valueTable).getAllByRole("row")[2];
        expect(tea.textContent.replace(/\s/g, "")).toContain("TehRp30.000--");
        expect(within(valueTable).getByRole("row", { name: /Total/ })).toBeInTheDocument();
    });

    it("reads the metrics in English", async () => {
        await i18n.changeLanguage("en");
        renderPage([large], undefined, metrics(
            [{ month: "2026-03", total: 4, paid: 3 }],
            { menus: [], total: { before: { lines: 0, average: null }, after: { lines: 0, average: null } } },
        ));

        expect(screen.getByRole("heading", { name: "Modifier usage" })).toBeInTheDocument();
        expect(screen.getByText("75,0% (3 of 4 lines)")).toBeInTheDocument();
        expect(screen.getByRole("heading", { name: "Line value" })).toBeInTheDocument();
        expect(screen.getByText("No modifier menu sales yet")).toBeInTheDocument();
    });

    it("sends only the filled dates", async () => {
        renderPage([], { start_date: "2026-11-01", end_date: null });

        await userEvent.click(screen.getByRole("button", { name: "Terapkan" }));

        expect(router.get).toHaveBeenCalledWith("/reports.modifiers.index", { start_date: "2026-11-01" }, expect.anything());
    });
});
