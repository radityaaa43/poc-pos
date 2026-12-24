import { describe, it, expect, vi, beforeEach } from "vitest";
import { fireEvent, render, screen } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import toast from "react-hot-toast";
import { router } from "@inertiajs/react";
import "@/i18n";
import Index from "./Index";

const searchGet = vi.fn();
vi.mock("react-hot-toast", () => ({ default: { success: vi.fn(), error: vi.fn() } }));
vi.mock("@inertiajs/react", () => ({
    Head: () => null,
    Link: ({ children, ...props }) => <a {...props}>{children}</a>,
    router: { get: vi.fn(), post: vi.fn() },
    useForm: (data) => ({ data: { ...data, search: "gula" }, setData: vi.fn(), get: searchGet, delete: vi.fn() }),
}));
vi.mock("@/Layouts/DashboardLayout", () => ({ default: ({ children }) => children }));
vi.mock("@/Components/Barcode/BarcodePrintModal", () => ({ default: () => null }));
vi.mock("@/Utils/authorization", () => ({ useAuthorization: () => ({ can: () => true }) }));

const products = { data: [{ id: 1, title: "Kue", stock: 8, sell_price: 12000, cost: 9000 }], total: 1, per_page: 10, current_page: 1, last_page: 1 };
const mount = (filters) => render(<Index products={products} filters={filters} />);
const select = () => screen.getByRole("combobox", { name: "Jenis" });

beforeEach(() => {
    vi.clearAllMocks();
    globalThis.route = (name, params) => `/${name}${params?.type ? `?type=${params.type}` : ""}`;
});

describe("Products/Index type filter", () => {
    it("shows Produk jual by default and asks the server for each value", async () => {
        mount({ type: "sellable", search: null });
        expect(select()).toHaveDisplayValue("Produk jual");
        expect(screen.getAllByRole("option").map((o) => o.textContent)).toEqual(["Produk jual", "Bahan baku", "Semua"]);

        for (const type of ["raw", "all"]) {
            await userEvent.selectOptions(select(), type);
            expect(router.get).toHaveBeenLastCalledWith("/products.index", { search: undefined, type }, expect.any(Object));
        }
    });

    it("keeps the chosen type when searching", async () => {
        mount({ type: "raw", search: null });
        expect(select()).toHaveDisplayValue("Bahan baku");

        await userEvent.type(screen.getByPlaceholderText("Cari produk..."), "{Enter}");
        expect(searchGet).toHaveBeenCalledWith("/products.index?type=raw&search=gula");
    });

    it("names Edit and Delete on the card", () => {
        mount({ type: "sellable", search: null });
        expect(screen.getByRole("link", { name: "Edit Kue" })).toHaveTextContent("Edit");
        expect(screen.getByRole("button", { name: "Hapus Kue" })).toHaveTextContent("Hapus");
    });
});

const none = { data: [], links: [], total: 0 };

describe("Products/Index empty list", () => {
    it("says no product matches when the shop has products", () => {
        render(<Index products={none} filters={{ type: "sellable", search: null }} hasProducts />);
        expect(screen.getByRole("heading", { name: "Tidak Ada Produk yang Cocok" })).toBeInTheDocument();
        expect(screen.queryByText("Belum Ada Produk")).toBeNull();
    });

    it("asks for the first product in an empty shop", () => {
        render(<Index products={none} filters={{ type: "sellable", search: null }} hasProducts={false} />);
        expect(screen.getByRole("heading", { name: "Belum Ada Produk" })).toBeInTheDocument();
    });
});

describe("Products page import", () => {
    it("shows the server's result message after a successful import", () => {
        const { container } = render(<Index products={none} filters={{ type: "sellable", search: null }} />);

        fireEvent.change(container.querySelector("#import-products-input"), {
            target: { files: [new File(["x"], "products.csv")] },
        });
        router.post.mock.calls[0][2].onSuccess({ props: { flash: { success: "Import selesai. 3 produk diimport." } } });

        expect(toast.success).toHaveBeenCalledWith("Import selesai. 3 produk diimport.");
    });
});
