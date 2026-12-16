import { beforeEach, describe, expect, it, vi } from "vitest";
import { render, screen } from "@testing-library/react";
import Index from "./Index";

const auth = vi.hoisted(() => ({ permissions: {} }));

vi.mock("@/Layouts/DashboardLayout", () => ({ default: ({ children }) => children }));
vi.mock("@/Components/Dashboard/Pagination", () => ({ default: () => null }));
vi.mock("@inertiajs/react", () => ({
    Head: () => null,
    Link: ({ href, children }) => <a href={href}>{children}</a>,
    router: { get: vi.fn() },
    usePage: () => ({ props: { auth } }),
}));

const receivings = {
    data: [
        {
            id: 7,
            document_number: "GR-20261212-0001",
            purchase_order_id: 3,
            purchase_order: { document_number: "PO-20261212-0001" },
        },
    ],
    links: [],
};

describe("Goods receivings PO number", () => {
    beforeEach(() => {
        window.route = (name, id) => `/${name}/${id}`;
    });

    it("is plain text without purchase-orders-access", () => {
        auth.permissions = { "goods-receivings-access": true };
        render(<Index receivings={receivings} filters={{}} />);

        expect(screen.getByText("PO-20261212-0001").closest("a")).toBeNull();
    });

    it("links to the purchase order with purchase-orders-access", () => {
        auth.permissions = { "purchase-orders-access": true };
        render(<Index receivings={receivings} filters={{}} />);

        expect(screen.getByText("PO-20261212-0001").closest("a").getAttribute("href")).toBe(
            "/purchase-orders.show/3"
        );
    });
});
