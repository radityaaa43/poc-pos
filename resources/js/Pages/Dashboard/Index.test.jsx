import { beforeEach, describe, expect, it, vi } from "vitest";
import { render, screen } from "@testing-library/react";
import Dashboard from "./Index";
import id from "@/i18n/locales/id.json";

const auth = vi.hoisted(() => ({ permissions: {} }));

vi.mock("@/Layouts/DashboardLayout", () => ({ default: ({ children }) => children }));
vi.mock("@/Components/Dashboard/SetupChecklist", () => ({ default: () => null }));
vi.mock("chart.js/auto", () => ({ default: vi.fn() }));
vi.mock("react-i18next", () => ({ useTranslation: () => ({ t: (key) => key }) }));
vi.mock("@inertiajs/react", () => ({
    Head: () => null,
    Link: ({ href, children }) => <a href={href}>{children}</a>,
    usePage: () => ({ props: { auth } }),
}));

describe("Dashboard Transaksi Baru button", () => {
    beforeEach(() => {
        window.route = (name) => `/${name}`;
    });

    it("is not shown without transactions-access", () => {
        auth.permissions = { "products-access": true };
        render(<Dashboard />);

        expect(screen.queryByText("Transaksi Baru")).toBeNull();
    });

    it("links to the POS with transactions-access", () => {
        auth.permissions = { "transactions-access": true };
        render(<Dashboard />);

        expect(screen.getByText("Transaksi Baru").closest("a").getAttribute("href")).toBe("/transactions.index");
    });
});

describe("Dashboard slow-moving card", () => {
    it("is titled in Indonesian", () => {
        window.route = (name) => `/${name}`;
        render(<Dashboard />);

        expect(screen.getByText("reportFigures.slowMoving")).toBeTruthy();
        expect(id.reportFigures.slowMoving).toBe("Produk Lambat Terjual");
    });
});
