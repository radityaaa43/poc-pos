import { beforeEach, describe, expect, it, vi } from "vitest";
import { render, screen } from "@testing-library/react";
import AgingIndex from "./Index";

const page = vi.hoisted(() => ({ auth: { permissions: {} } }));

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
            payableAgingSummary: [],
            receivableAgingSummary: [],
            payableNotifications: [{ id: 5, title: "Hutang GR-20261123-0003", time: "3 hari lagi", subtitle: "Rp 100.000" }],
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
        expect(screen.getByText("Hutang GR-20261123-0003").closest("a")).toBeNull();
    });

    it("link to the payable with payables-access", () => {
        page.auth = { permissions: { "payables-access": true } };
        render(<AgingIndex />);

        expect(screen.getByText("Hutang GR-20261123-0003").closest("a").getAttribute("href")).toBe("/payables.show/5");
    });
});
