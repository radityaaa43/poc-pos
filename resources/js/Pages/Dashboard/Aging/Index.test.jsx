import { beforeEach, describe, expect, it, vi } from "vitest";
import { render, screen, within } from "@testing-library/react";
import AgingIndex from "./Index";
import "@/i18n";

const page = vi.hoisted(() => ({ auth: { permissions: {} }, payables: [], receivables: [] }));

vi.mock("@/Layouts/DashboardLayout", () => ({ default: ({ children }) => children }));
vi.mock("@/Components/Dashboard/OverdueTrend", () => ({ default: () => null }));
vi.mock("@inertiajs/react", () => ({
    Head: () => null,
    Link: ({ href, children, className }) => (
        <a href={href} className={className}>
            {children}
        </a>
    ),
    usePage: () => ({
        props: {
            auth: page.auth,
            payableAgingSummary: page.payables,
            receivableAgingSummary: page.receivables,
            payableNotifications: [{ id: 5, title: "Hutang GR-20261123-0003", due_days: 0, subtitle: "Rp 100.000" }],
            receivableNotifications: [],
        },
    }),
}));

describe("Aging payable rows", () => {
    beforeEach(() => {
        window.route = (name, id) => `/${name}/${id}`;
    });

    it("are plain text without payables-access", () => {
        page.auth = { permissions: { "receivables-access": true } };
        render(<AgingIndex />);

        expect(screen.getByText("Hutang GR-20261123-0003")).toBeTruthy();
        expect(screen.getByText("Jatuh tempo hari ini")).toBeTruthy();
        expect(screen.getByText("Hutang GR-20261123-0003").closest("a")).toBeNull();
    });

    it("link to the payable with payables-access", () => {
        page.auth = { permissions: { "payables-access": true } };
        render(<AgingIndex />);

        expect(screen.getByText("Hutang GR-20261123-0003").closest("a").getAttribute("href")).toBe("/payables.show/5");
    });
});

describe("Aging overdue tiles", () => {
    const buckets = (amounts) =>
        ["current", "0-30", "31-60", "61-90", "90+"].map((bucket, i) => ({ bucket, remaining: amounts[i], count: 1 }));

    beforeEach(() => {
        window.route = (name, id) => `/${name}/${id}`;
        page.auth = { permissions: {} };
        page.payables = buckets([1000, 2000, 300, 40, 5]);
        page.receivables = buckets([9000, 70000, 0, 0, 0]);
    });

    it("add every past-due bucket, from the first day", () => {
        render(<AgingIndex />);

        const tile = (title) => screen.getByText(title).closest("div.rounded-2xl");
        expect(within(tile("Hutang Lewat Jatuh Tempo")).getByText(/^Rp\s?2\.345$/)).toBeTruthy();
        expect(within(tile("Piutang Lewat Jatuh Tempo")).getByText(/^Rp\s?70\.000$/)).toBeTruthy();
        expect(screen.getAllByText("Mulai 1 hari lewat jatuh tempo")).toHaveLength(2);
    });

    it("colour the 1-30 day chip as a warning", () => {
        render(<AgingIndex />);

        expect(screen.getAllByText("1-30 Hari")[0].className).toContain("bg-warning-100");
    });
});
