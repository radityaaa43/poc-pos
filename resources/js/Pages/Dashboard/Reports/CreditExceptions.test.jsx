import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { fireEvent, render, screen, within } from "@testing-library/react";
import { router } from "@inertiajs/react";
import i18n from "@/i18n";
import CreditExceptions from "./CreditExceptions";

vi.mock("@inertiajs/react", async (importActual) => ({
    ...(await importActual()),
    Head: () => null,
}));
vi.mock("@/Layouts/DashboardLayout", () => ({ default: ({ children }) => children }));

const row = (over = {}) => ({
    id: 1,
    date: "2026-11-05T10:00:00+07:00",
    customer: "Budi",
    cashier: "Kasir",
    approver: "Manajer",
    amount: 300000,
    remaining_limit: 100000,
    over_by: 200000,
    overdue: false,
    reason: "Pelanggan lama",
    ...over,
});
const props = (over = {}) => ({
    filters: { outlet_id: 1, month: "2026-11" },
    outlets: [{ id: 1, name: "Outlet Pusat" }],
    count: 1,
    exceptions: { data: [row()], links: [], last_page: 1, total: 1 },
    ...over,
});
const headers = (expected) => {
    const cells = screen.getAllByRole("columnheader");
    expect(cells.map((h) => h.textContent)).toEqual(expected);
    cells.forEach((h) => expect(h).toHaveAttribute("scope", "col"));
};

describe("Credit exceptions report page", () => {
    beforeEach(async () => {
        window.route = (name) => `/${name}`;
        vi.spyOn(router, "get").mockImplementation(() => {});
        await i18n.changeLanguage("id");
    });
    afterEach(() => vi.restoreAllMocks());

    it("heads the list with the monthly count and renders every column of the exception", () => {
        render(<CreditExceptions {...props()} />);

        expect(screen.getByText("1 pengecualian disetujui")).toBeInTheDocument();
        headers([
            "Tanggal", "Pelanggan", "Jumlah penjualan", "Sisa batas saat itu", "Status batas", "Penyetuju", "Kasir", "Alasan",
        ]);

        const listed = within(screen.getByRole("row", { name: /Budi/ }));
        expect(listed.getByRole("cell", { name: "Budi" })).toBeInTheDocument();
        expect(listed.getByRole("cell", { name: /Rp\s*300\.000/ })).toBeInTheDocument();
        expect(listed.getByRole("cell", { name: /Rp\s*100\.000/ })).toBeInTheDocument();
        expect(listed.getByText("Melebihi Rp 200.000")).toBeInTheDocument();
        expect(listed.getByRole("cell", { name: "Manajer" })).toBeInTheDocument();
        expect(listed.getByRole("cell", { name: "Kasir" })).toBeInTheDocument();
        expect(listed.getByRole("cell", { name: "Pelanggan lama" })).toBeInTheDocument();
    });

    it("shows the overdue badge and a dash for a missing approver", () => {
        render(<CreditExceptions {...props({
            count: 2,
            exceptions: {
                data: [row(), row({ id: 2, customer: "Siti", amount: 50000, over_by: null, overdue: true, approver: null })],
                links: [],
                last_page: 1,
                total: 2,
            },
        })} />);

        expect(screen.getByText("2 pengecualian disetujui")).toBeInTheDocument();
        expect(screen.getByText("Lewat jatuh tempo")).toBeInTheDocument();
        const overdue = within(screen.getByRole("row", { name: /Siti/ })).getAllByRole("cell");
        expect(overdue[5]).toHaveTextContent("-");
    });

    it("shows the empty state with a zero count", () => {
        render(<CreditExceptions {...props({
            count: 0,
            exceptions: { data: [], links: [], last_page: 1, total: 0 },
        })} />);

        expect(screen.getByText("0 pengecualian disetujui")).toBeInTheDocument();
        expect(screen.getByText("Tidak ada pengecualian kredit bulan ini")).toBeInTheDocument();
    });

    it("asks the server for the chosen month and outlet", () => {
        render(<CreditExceptions {...props()} />);

        fireEvent.change(screen.getByLabelText("Bulan"), { target: { value: "2026-12" } });
        fireEvent.click(screen.getByRole("button", { name: "Terapkan" }));

        expect(router.get).toHaveBeenCalledWith(
            "/credit-exceptions.index",
            expect.objectContaining({ outlet_id: "1", month: "2026-12" }),
            expect.any(Object),
        );
    });

    it("shows the outlet select only when the user has more than one outlet", () => {
        const { rerender } = render(<CreditExceptions {...props()} />);
        expect(screen.queryByLabelText("Outlet")).toBeNull();

        rerender(<CreditExceptions {...props({ outlets: [{ id: 1, name: "Outlet Pusat" }, { id: 2, name: "Outlet Cabang" }] })} />);
        expect(screen.getByLabelText("Outlet")).toBeInTheDocument();
    });

    it("renders in English", async () => {
        await i18n.changeLanguage("en");
        render(<CreditExceptions {...props()} />);

        expect(screen.getByText("1 approved exceptions")).toBeInTheDocument();
        headers([
            "Date", "Customer", "Sale amount", "Remaining limit then", "Limit status", "Approver", "Cashier", "Reason",
        ]);
    });
});
