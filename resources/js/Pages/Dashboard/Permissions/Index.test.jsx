import { describe, expect, it, vi } from "vitest";
import { render, screen } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import Index from "./Index";

const pageProps = {
    permissions: [
        { id: 1, name: "categories-access" },
        { id: 2, name: "products-create" },
        { id: 3, name: "something-new" },
    ],
};

vi.mock("@/Layouts/DashboardLayout", () => ({ default: ({ children }) => children }));
vi.mock("@inertiajs/react", () => ({ Head: () => null, usePage: () => ({ props: pageProps }) }));

const headings = () => screen.queryAllByRole("heading", { level: 2 }).map((h) => h.textContent);

describe("Permissions page", () => {
    it("groups by area, names each permission and keeps the technical name", () => {
        render(<Index />);

        expect(headings()).toEqual(["Kategori", "Produk", "Lainnya"]);
        expect(screen.getByText("3 hak akses terdaftar")).toBeInTheDocument();
        expect(screen.getByText("Produk: tambah")).toBeInTheDocument();
        expect(screen.getByText("products-create")).toBeInTheDocument();
        // No label: the technical name stands in for it.
        expect(screen.getAllByText("something-new")).toHaveLength(2);
    });

    it("searches the label and the technical name", async () => {
        render(<Index />);
        const search = screen.getByRole("searchbox", { name: "Cari hak akses…" });

        await userEvent.type(search, "tambah");
        expect(headings()).toEqual(["Produk"]);
        await userEvent.clear(search);
        await userEvent.type(search, "categories-acc");
        expect(headings()).toEqual(["Kategori"]);
        await userEvent.clear(search);
        await userEvent.type(search, "tidak ada");
        expect(screen.getByText("Hak akses tidak ditemukan.")).toBeInTheDocument();
        expect(screen.queryByText("Belum Ada Hak Akses")).not.toBeInTheDocument();
    });
});
