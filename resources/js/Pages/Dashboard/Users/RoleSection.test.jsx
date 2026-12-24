import { beforeEach, describe, expect, it, vi } from "vitest";
import { render, screen } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import Create from "./Create";
import Edit from "./Edit";

const posted = vi.fn();
let pageProps;

vi.mock("@/Layouts/DashboardLayout", () => ({ default: ({ children }) => children }));
vi.mock("react-hot-toast", () => ({ default: { success: vi.fn(), error: vi.fn() } }));
vi.mock("@inertiajs/react", async () => {
    const { statefulUseForm } = await import("@/test/inertiaForm");

    return {
        Head: () => null,
        Link: ({ children }) => children,
        usePage: () => ({ props: pageProps }),
        useForm: statefulUseForm((...args) => posted(...args)),
    };
});

const roles = ["cashier", "manager", "products-access", "stock-waste-approve"].map((name, id) => ({ id, name }));
const section = () => screen.getByText("Akses tambahan per modul").closest("details");
const box = (name) => screen.getByRole("checkbox", { name });

describe("Role section of the user forms", () => {
    beforeEach(() => {
        vi.clearAllMocks();
        pageProps = { roles, outlets: [{ id: 1, name: "Pusat", code: "P" }] };
    });

    it("lists work roles first and keeps the module sets closed", async () => {
        render(<Create />);

        expect(screen.getByRole("heading", { name: "Peran" })).toBeInTheDocument();
        expect(screen.getByRole("combobox", { name: "Outlet utama (opsional)" })).toHaveDisplayValue("Tidak ada");
        expect(screen.getByRole("group", { name: "Peran" })).toContainElement(box("Kasir"));
        expect(section().open).toBe(false);
        expect(box("Manajer").closest("details")).toBeNull();
        expect(box("Akses Produk").closest("details")).toBe(section());

        await userEvent.click(box("Kasir"));
        await userEvent.click(screen.getByText("Akses tambahan per modul"));
        await userEvent.click(box("Waste: setujui"));
        await userEvent.click(screen.getByRole("button", { name: "Simpan" }));

        expect(posted.mock.calls[0][1].selectedRoles).toEqual(["cashier", "stock-waste-approve"]);
    });

    it("opens the module sets a user already has, and keeps a role the form does not list", async () => {
        pageProps.user = {
            id: 5,
            name: "Sari",
            email: "sari@example.com",
            roles: [{ name: "cashier" }, { name: "products-access" }, { name: "not-listed" }],
        };
        render(<Edit />);

        expect(section().open).toBe(true);
        expect(screen.getByRole("combobox", { name: "Outlet utama (opsional)" })).toHaveDisplayValue("Tidak ada");
        expect(box("Akses Produk")).toBeChecked();
        // Unticking the last module set leaves the section as the user had it.
        await userEvent.click(box("Akses Produk"));
        expect(section().open).toBe(true);
        await userEvent.click(box("Manajer"));
        await userEvent.click(screen.getByRole("button", { name: /Simpan/ }));

        expect(posted.mock.calls[0][1].selectedRoles).toEqual(["cashier", "not-listed", "manager"]);
    });
});
