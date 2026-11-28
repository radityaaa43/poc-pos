import { describe, it, expect, vi } from "vitest";
import { render, screen } from "@testing-library/react";
import OverdueTrend from "./OverdueTrend";

vi.mock("react-i18next", () => ({ useTranslation: () => ({ t: (key) => key, i18n: { language: "id" } }) }));

const rows = [
    { month: "2026-05", as_of: "2026-05-31", overdue: 150000, count: 3 },
    { month: "2026-06", as_of: "2026-06-15", overdue: 50000, count: 1 },
];

describe("OverdueTrend", () => {
    it("lists each month with its bill count and overdue total", () => {
        render(<OverdueTrend rows={rows} />);

        expect(screen.getByText("overdueTrend.title")).toBeInTheDocument();
        expect(screen.getByText("overdueTrend.restated")).toBeInTheDocument();
        expect(screen.getByText("Mei 2026")).toBeInTheDocument();
        expect(screen.getByText("3")).toBeInTheDocument();
        expect(screen.getByText(/150\.000/)).toBeInTheDocument();
    });

    it("shows the empty line when there are no months", () => {
        render(<OverdueTrend rows={[]} />);

        expect(screen.getByText("overdueTrend.empty")).toBeInTheDocument();
    });
});
