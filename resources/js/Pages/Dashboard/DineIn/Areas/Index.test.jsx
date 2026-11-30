import { beforeEach, describe, expect, it, vi } from "vitest";
import { render, screen } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { router } from "@inertiajs/react";
import Index from "./Index";

const permissions = vi.hoisted(() => ({ current: [] }));

vi.mock("@inertiajs/react", async (importActual) => ({
    ...(await importActual()),
    Head: () => null,
}));
vi.mock("@/Layouts/DashboardLayout", () => ({ default: ({ children }) => children }));
vi.mock("@/Utils/authorization", () => ({
    useAuthorization: () => ({ can: (permission) => permissions.current.includes(permission) }),
}));
vi.mock("react-hot-toast", () => ({ default: { success: vi.fn(), error: vi.fn() } }));

const areas = [{ id: 1, name: "Indoor", sort_order: 0, is_active: true, tables: [] }];

describe("Dine areas page", () => {
    beforeEach(() => {
        permissions.current = ["dine-tables-create", "dine-tables-update", "dine-tables-delete"];
        window.route = (name) => `/${name}`;
        vi.spyOn(router, "visit").mockImplementation(() => {});
    });

    // #210: the pencil was an Inertia <Link> without href, so the click also GET the page
    // and the reload closed the dialog and wiped what the user typed.
    it("opens the edit dialog without making an Inertia visit", async () => {
        render(<Index areas={areas} />);

        await userEvent.click(screen.getByRole("button", { name: "Edit Indoor" }));

        expect(router.visit).not.toHaveBeenCalled();
        expect(screen.getByRole("dialog")).toBeInTheDocument();
        expect(screen.getByDisplayValue("Indoor")).toBeInTheDocument();
    });

    // #624: each write button follows its own permission, as its server route does.
    it.each([
        ["dine-tables-create", "Tambah Area"],
        ["dine-tables-update", "Edit Indoor"],
        ["dine-tables-delete", "Hapus Indoor"],
    ])("shows only the %s button it may use", (permission, name) => {
        permissions.current = [permission];
        render(<Index areas={areas} />);

        expect(screen.getByRole("button", { name })).toBeInTheDocument();
        for (const other of ["Tambah Area", "Edit Indoor", "Hapus Indoor"].filter((label) => label !== name)) {
            expect(screen.queryByRole("button", { name: other })).not.toBeInTheDocument();
        }
    });
});
