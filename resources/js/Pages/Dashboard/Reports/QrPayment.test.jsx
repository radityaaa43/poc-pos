import { describe, expect, it, vi } from "vitest";
import { render, screen } from "@testing-library/react";
import QrPayment from "./QrPayment";

vi.mock("@inertiajs/react", () => ({
    Head: () => null,
    router: { get: vi.fn() },
}));
vi.mock("@/Layouts/DashboardLayout", () => ({ default: ({ children }) => children }));
vi.mock("react-i18next", () => ({ useTranslation: () => ({ t: (key) => key, i18n: { language: "id" } }) }));

const summary = (over = {}) => ({
    month: "2026-10",
    paid: 4,
    paid_online: 3,
    online_percent: 75.0,
    median_minutes: 10.0,
    timed: 2,
    double_paid: 1,
    ...over,
});
const props = (over = {}) => ({
    filters: { outlet_id: 1, month: "2026-10" },
    outlets: [{ id: 1, name: "Outlet A" }],
    summary: summary(),
    ...over,
});

describe("QrPayment report", () => {
    it("shows the five figures of the month", () => {
        render(<QrPayment {...props()} />);

        expect(screen.getByText("reports.qrPayment.paid")).toBeInTheDocument();
        expect(screen.getByText("4")).toBeInTheDocument();
        expect(screen.getByText("3")).toBeInTheDocument();
        expect(screen.getByText("75,0%")).toBeInTheDocument();
        expect(screen.getByText(/10,0/)).toBeInTheDocument();
        expect(screen.getByText(/reports.qrPayment.fromBills/)).toBeInTheDocument();
    });

    it("shows a dash for a missing median and the empty note without paid bills", () => {
        const { unmount } = render(<QrPayment {...props({ summary: summary({ paid_online: 0, online_percent: 0, median_minutes: null, timed: 0 }) })} />);
        expect(screen.getByText("-")).toBeInTheDocument();
        unmount();

        render(<QrPayment {...props({ summary: summary({ paid: 0, paid_online: 0, online_percent: null, median_minutes: null, timed: 0, double_paid: 0 }) })} />);
        expect(screen.getByText("reports.qrPayment.empty")).toBeInTheDocument();
    });

    it("shows the figures when only a Bayar ganda flag exists, not the empty note", () => {
        render(<QrPayment {...props({ summary: summary({ paid: 0, paid_online: 0, online_percent: null, median_minutes: null, timed: 0, double_paid: 2 }) })} />);

        expect(screen.getByText("reports.qrPayment.paid")).toBeInTheDocument();
        expect(screen.getByText("transactions.lateRefund.badge")).toBeInTheDocument();
        expect(screen.queryByText("reports.qrPayment.empty")).not.toBeInTheDocument();
    });

    it("shows an outlet error under the select", () => {
        render(<QrPayment {...props({ outlets: [{ id: 1, name: "Outlet A" }, { id: 2, name: "Outlet B" }], errors: { outlet_id: "Outlet tidak dikenali" } })} />);

        expect(screen.getByText("reports.qrPayment.outlet")).toBeInTheDocument();
        expect(screen.getByText("Outlet tidak dikenali")).toBeInTheDocument();
    });
});
