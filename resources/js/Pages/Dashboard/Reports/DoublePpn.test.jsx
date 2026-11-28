import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { render, screen, within } from "@testing-library/react";
import { router } from "@inertiajs/react";
import i18n from "@/i18n";
import DoublePpn from "./DoublePpn";

vi.mock("@inertiajs/react", async (importActual) => ({
    ...(await importActual()),
    Head: () => null,
}));
vi.mock("@/Layouts/DashboardLayout", () => ({ default: ({ children }) => children }));

const filters = { outlet_id: 1, start_date: null, end_date: null };
const outlets = [
    { id: 1, name: "Outlet Pusat" },
    { id: 2, name: "Outlet Cabang" },
];
const row = (over = {}) => ({
    id: 1,
    date: "2026-05-10",
    invoice: "INV-001",
    outlet_id: 1,
    customer: "Budi",
    grand_total: 183000,
    overcharge: 16500,
    should_have_been: 166500,
    returned: false,
    needs_checking: false,
    ...over,
});
const sales = (data = [row()]) => ({ data, links: [], total: data.length, current_page: 1 });
const props = (over = {}) => ({
    filters,
    outlets,
    summary: [{ outlet_id: 1, month: "2026-05", sales: 1, overcharge: 16500 }],
    totals: { confirmed: 1, overcharge: 16500, needs_checking: 0 },
    sales: sales(),
    ...over,
});

describe("Double PPN report page", () => {
    beforeEach(async () => {
        window.route = (name) => `/${name}`;
        vi.spyOn(router, "get").mockImplementation(() => {});
        await i18n.changeLanguage("id");
    });
    afterEach(() => vi.restoreAllMocks());

    it("shows the charged amount, the amount that should have been charged and the overcharge", () => {
        render(<DoublePpn {...props()} />);

        const headers = screen.getAllByRole("columnheader");
        expect(headers.length).toBeGreaterThan(0);
        headers.forEach((header) => expect(header).toHaveAttribute("scope", "col"));

        const cells = within(screen.getByRole("row", { name: /INV-001/ })).getAllByRole("cell");
        expect(cells[3]).toHaveTextContent(/183\.000/); // charged
        expect(cells[4]).toHaveTextContent(/166\.500/); // should have been
        expect(cells[5]).toHaveTextContent(/16\.500/); // overcharge
    });

    it("formats the amounts in the page language", async () => {
        render(<DoublePpn {...props()} />);
        expect(screen.getAllByText(/Rp\s183\.000/).length).toBeGreaterThan(0);

        await i18n.changeLanguage("en");
        render(<DoublePpn {...props()} />);
        expect(screen.getAllByText(/IDR\s183,000/).length).toBeGreaterThan(0);
    });

    it("flags a needs-checking row and leaves its exact amounts blank", () => {
        render(
            <DoublePpn
                {...props({
                    sales: sales([row({ needs_checking: true, overcharge: null, should_have_been: null })]),
                    totals: { confirmed: 0, overcharge: 0, needs_checking: 1 },
                    summary: [],
                })}
            />,
        );

        const rowElement = screen.getByRole("row", { name: /INV-001/ });
        const cells = within(rowElement).getAllByRole("cell");
        expect(cells[3]).toHaveTextContent(/183\.000/); // the charged amount is still shown
        expect(cells[4]).toHaveTextContent(/^-$/);
        expect(cells[5]).toHaveTextContent(/^-$/);
        expect(within(rowElement).getByText("Perlu dicek")).toBeInTheDocument();
    });

    it("says nothing was charged twice when the period is empty", () => {
        render(
            <DoublePpn
                {...props({
                    sales: sales([]),
                    summary: [],
                    totals: { confirmed: 0, overcharge: 0, needs_checking: 0 },
                })}
            />,
        );

        expect(
            screen.getByText("Tidak ada penjualan yang terkena PPN ganda pada periode ini"),
        ).toBeInTheDocument();
        expect(screen.queryByRole("table")).not.toBeInTheDocument();
    });

    it("lists only the given outlets and hides the select for a single outlet", () => {
        const { unmount } = render(<DoublePpn {...props()} />);
        const select = screen.getByLabelText("Outlet");
        expect(within(select).getAllByRole("option").map((o) => o.textContent)).toEqual([
            "Outlet Pusat",
            "Outlet Cabang",
        ]);
        unmount();

        render(<DoublePpn {...props({ outlets: [outlets[0]] })} />);
        expect(screen.queryByLabelText("Outlet")).not.toBeInTheDocument();
    });

    it("states the detection limit in one line in both languages", async () => {
        render(<DoublePpn {...props()} />);
        expect(screen.getByTestId("double-ppn-limit").textContent).toBe(
            "Dihitung dengan pengaturan pajak produk saat ini; baris 'Perlu dicek' tidak punya jumlah pasti.",
        );

        await i18n.changeLanguage("en");
        render(<DoublePpn {...props()} />);
        expect(screen.getAllByTestId("double-ppn-limit")[1].textContent).toBe(
            "Computed with today's product tax settings; 'Needs checking' rows have no exact amount.",
        );
    });

    it("shows the server's filter error next to its field", () => {
        render(
            <DoublePpn
                {...props({ errors: { end_date: "The end date must be a date after or equal to start date." } })}
            />,
        );

        const end = screen.getByLabelText("Tanggal Akhir");
        expect(end).toHaveAttribute("aria-invalid", "true");
        expect(screen.getByText("The end date must be a date after or equal to start date.")).toBeInTheDocument();
    });
});
