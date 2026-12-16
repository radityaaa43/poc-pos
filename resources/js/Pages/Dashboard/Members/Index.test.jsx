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

const members = { data: [], links: [], total: 0 };

describe("Members Daftarkan Member button", () => {
    beforeEach(() => {
        window.route = (name) => `/${name}`;
    });

    it("is not shown without customers-create", () => {
        auth.permissions = { "customers-access": true };
        render(<Index members={members} filters={{}} tierOptions={[]} summary={{}} />);

        expect(screen.queryByText("Daftarkan Member")).toBeNull();
    });

    it("links to the member form with customers-create", () => {
        auth.permissions = { "customers-create": true };
        render(<Index members={members} filters={{}} tierOptions={[]} summary={{}} />);

        expect(screen.getByText("Daftarkan Member").closest("a").getAttribute("href")).toBe("/members.create");
    });
});
