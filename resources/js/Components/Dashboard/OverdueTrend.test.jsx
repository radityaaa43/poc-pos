import { describe, it, expect, vi, beforeEach } from "vitest";
import { render, screen } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { router } from "@inertiajs/react";
import OverdueTrend from "./OverdueTrend";

vi.mock("react-i18next", () => ({ useTranslation: () => ({ t: (key) => key, i18n: { language: "id" } }) }));
vi.mock("@inertiajs/react", () => ({
    router: { get: vi.fn() },
    usePage: () => ({ props: { errors: {} } }),
}));

const rows = [
    { month: "2026-05", as_of: "2026-05-31", overdue: 150000, count: 3 },
    { month: "2026-06", as_of: "2026-06-15", overdue: 50000, count: 1 },
];

beforeEach(() => {
    vi.clearAllMocks();
    globalThis.route = (name) => `/route/${name}`;
});

describe("OverdueTrend", () => {
    it("lists each month with its bill count and overdue total", () => {
        render(<OverdueTrend rows={rows} />);
        expect(screen.getByText("overdueTrend.title")).toBeInTheDocument();
        expect(screen.getByText("overdueTrend.restated")).toBeInTheDocument();
        expect(screen.getByText("Mei 2026")).toBeInTheDocument();
        expect(screen.getByText("3")).toBeInTheDocument();
        expect(screen.getByText(/150\.000/)).toBeInTheDocument();
    });

    it("shows the empty line when all twelve months are zero", () => {
        const zeroRows = Array.from({ length: 12 }, (_, index) => ({
            month: `2026-${String(index + 1).padStart(2, "0")}`,
            as_of: `2026-${String(index + 1).padStart(2, "0")}-28`,
            overdue: 0,
            count: 0,
        }));
        render(<OverdueTrend rows={zeroRows} />);
        expect(screen.getByText("overdueTrend.empty")).toBeInTheDocument();
    });

    it("hides the outlet picker for one outlet and filters with it for several", async () => {
        const { unmount } = render(<OverdueTrend rows={rows} outlets={[{ id: 1, name: "Outlet Satu" }]} />);
        expect(screen.queryByLabelText("overdueTrend.outlet")).not.toBeInTheDocument();
        unmount();

        render(<OverdueTrend rows={rows} outlets={[{ id: 1, name: "Outlet Satu" }, { id: 2, name: "Outlet Dua" }]} />);
        await userEvent.selectOptions(screen.getByLabelText("overdueTrend.outlet"), "2");
        expect(router.get).toHaveBeenCalledWith("/route/aging.index", { outlet_id: "2" }, expect.any(Object));
    });
});
