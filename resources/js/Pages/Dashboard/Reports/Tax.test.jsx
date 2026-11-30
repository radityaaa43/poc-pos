import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { render, screen, within, fireEvent } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { router } from "@inertiajs/react";
import i18n from "@/i18n";
import Tax from "./Tax";

vi.mock("@inertiajs/react", async (importActual) => ({
    ...(await importActual()),
    Head: () => null,
}));
vi.mock("@/Layouts/DashboardLayout", () => ({ default: ({ children }) => children }));

const filters = { outlet_id: 1, month: "2026-05" };
const outlets = [
    { id: 1, name: "Outlet Pusat" },
    { id: 2, name: "Outlet Cabang" },
];
const row = (over = {}) => ({
    bills: 1,
    base: 100000,
    service: 0,
    tax: 11000,
    returned_base: 0,
    returned_service: 0,
    returned_tax: 0,
    net_base: 100000,
    net_service: 0,
    net_tax: 11000,
    ...over,
});
const report = () => ({
    ppn: row(),
    preRelease: row({ bills: 0, base: 0, tax: 0, net_base: 0, net_tax: 0 }),
    pb1: row({ bills: 2, base: 500000, service: 50000, tax: 50000, net_base: 500000, net_service: 50000, net_tax: 50000 }),
    total: row({ bills: 3, base: 600000, service: 50000, tax: 61000, net_base: 600000, net_service: 50000, net_tax: 61000 }),
});
const props = (over = {}) => ({ filters, outlets, report: report(), empty: false, ...over });

const money = (locale, value) =>
    new Intl.NumberFormat(locale, { style: "currency", currency: "IDR", minimumFractionDigits: 0 }).format(value);

describe("Tax report page", () => {
    beforeEach(async () => {
        window.route = (name) => `/${name}`;
        vi.spyOn(router, "get").mockImplementation(() => {});
        await i18n.changeLanguage("id");
    });
    afterEach(() => vi.restoreAllMocks());

    it("renders PPN, the pre-release row, PB1 and the total with scoped headers", () => {
        render(<Tax {...props()} />);

        const headers = screen.getAllByRole("columnheader");
        expect(headers.map((h) => h.textContent)).toEqual([
            "Jenis",
            "Jumlah tagihan",
            "Dasar pajak",
            "Service charge",
            "Pajak terkumpul",
            "Dasar dikembalikan",
            "Service dikembalikan",
            "Pajak dikembalikan",
            "Dasar bersih",
            "Service bersih",
            "Pajak bersih",
        ]);
        headers.forEach((h) => expect(h).toHaveAttribute("scope", "col"));

        const rows = screen.getAllByRole("row").slice(1);
        expect(rows.map((r) => within(r).getAllByRole("rowheader")[0].textContent)).toEqual([
            "PPN",
            "Sebelum rilis (dasar dihitung ulang)",
            "PB1",
            "Total",
        ]);
        expect(within(rows[2]).getAllByRole("cell").slice(0, 2).map((c) => c.textContent)).toEqual(["2", money("id", 500000)]);
        expect(within(rows[3]).getAllByRole("cell")[3].textContent).toBe(money("id", 61000));
    });

    it("formats money in the page language", async () => {
        render(<Tax {...props()} />);
        expect(screen.getAllByText(/100\.000/).length).toBeGreaterThan(0);

        await i18n.changeLanguage("en");
        render(<Tax {...props()} />);
        expect(screen.getAllByText(/100,000/).length).toBeGreaterThan(0);
    });

    it("says the month is empty instead of showing a table of zeros", () => {
        render(<Tax {...props({ empty: true })} />);

        expect(screen.getByRole("status")).toHaveTextContent("Belum ada penjualan lunas pada bulan ini");
        expect(screen.queryByRole("table")).not.toBeInTheDocument();
    });

    it("warns when the period has returns of tax-inclusive items", () => {
        render(<Tax {...props({ inclusiveReturns: 2 })} />);

        expect(screen.getByRole("note")).toHaveTextContent(
            "Ada retur barang dengan harga termasuk PPN di periode ini: PPN-nya belum dikurangi dari laporan ini.",
        );
    });

    it("shows no inclusive-PPN notice when the count is zero", () => {
        render(<Tax {...props({ inclusiveReturns: 0 })} />);

        expect(screen.queryByRole("note")).not.toBeInTheDocument();
    });

    it("shows a month validation error next to its field", () => {
        render(<Tax {...props({ errors: { month: "The month field must match the format Y-m." } })} />);

        expect(screen.getByLabelText("Bulan")).toHaveAttribute("aria-invalid", "true");
        expect(screen.getByText("The month field must match the format Y-m.")).toBeInTheDocument();
    });

    it("sends the chosen outlet and month as the query and marks the table busy", async () => {
        render(<Tax {...props()} />);

        await userEvent.selectOptions(screen.getByLabelText("Outlet"), "2");
        fireEvent.change(screen.getByLabelText("Bulan"), { target: { value: "2026-06" } });
        await userEvent.click(screen.getByRole("button", { name: "Terapkan" }));

        expect(router.get).toHaveBeenCalledWith(
            "/reports.tax.index",
            { outlet_id: "2", month: "2026-06" },
            expect.any(Object),
        );
        expect(screen.getByRole("button", { name: "Terapkan" })).toBeDisabled();
        expect(screen.getByRole("table")).toHaveAttribute("aria-busy", "true");
    });

    it("preselects the outlet and month from the filters", () => {
        render(<Tax {...props()} />);

        expect(screen.getByLabelText("Outlet")).toHaveValue("1");
        expect(screen.getByLabelText("Bulan")).toHaveValue("2026-05");
        expect(within(screen.getByLabelText("Outlet")).getAllByRole("option").map((o) => o.textContent)).toEqual([
            "Outlet Pusat",
            "Outlet Cabang",
        ]);
    });
});
