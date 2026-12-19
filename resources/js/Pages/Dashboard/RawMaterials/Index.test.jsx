import { beforeEach, describe, expect, it, vi } from "vitest";
import { render, screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { router } from "@inertiajs/react";
import toast from "react-hot-toast";
import Index from "./Index";

vi.mock("@inertiajs/react", () => ({
    Head: () => null,
    Link: ({ children }) => children,
    router: { delete: vi.fn() },
    useForm: () => ({ delete: vi.fn() }),
}));
vi.mock("react-hot-toast", () => ({ default: { success: vi.fn(), error: vi.fn() } }));
vi.mock("@/Layouts/DashboardLayout", () => ({ default: ({ children }) => children }));
vi.mock("@/Components/Dashboard/Search", () => ({ default: () => null }));
vi.mock("@/Components/Dashboard/Pagination", () => ({ default: () => null }));
vi.mock("@/Utils/authorization", () => ({ useAuthorization: () => ({ can: () => true }) }));

const materials = {
    total: 1,
    links: [],
    data: [{ id: 9, title: "Tepung", sku: "RM-9", category: null, unit: "kg", purchased_by: "central", default_purchase_unit: null, min_stock: 1, stocks: [] }],
};

const renderIndex = () => render(<Index materials={materials} warehouses={[]} />);

describe("Raw materials page: delete", () => {
    beforeEach(() => {
        vi.clearAllMocks();
        globalThis.route = (name, id) => `/${name}/${id}`;
    });

    it("deletes only after the confirmation and shows what the server answered", async () => {
        renderIndex();

        await userEvent.click(screen.getByRole("button", { name: "Hapus Tepung" }));

        expect(await screen.findByRole("dialog")).toHaveTextContent("Hapus Tepung?");
        expect(router.delete).not.toHaveBeenCalled();
        await userEvent.click(screen.getByRole("button", { name: "Ya, Hapus!" }));

        await waitFor(() => expect(router.delete).toHaveBeenCalledWith("/raw-materials.destroy/9", expect.anything()));
        const options = router.delete.mock.calls[0][1];
        options.onSuccess();
        expect(toast.success).toHaveBeenCalledWith("Bahan baku berhasil dihapus");
        options.onError({ delete: "Dipakai resep" });
        expect(toast.error).toHaveBeenCalledWith("Dipakai resep");
    });

    it("keeps the material when the confirmation is cancelled", async () => {
        renderIndex();

        await userEvent.click(screen.getByRole("button", { name: "Hapus Tepung" }));
        await userEvent.click(await screen.findByRole("button", { name: "Batal" }));

        await waitFor(() => expect(screen.queryByRole("dialog")).not.toBeInTheDocument());
        expect(router.delete).not.toHaveBeenCalled();
    });
});
