import { describe, it, expect, vi, beforeEach } from "vitest";
import { render, screen, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { router } from "@inertiajs/react";
import Show from "./Show";

vi.mock("@inertiajs/react", () => ({
    Head: () => null,
    Link: ({ children }) => <a>{children}</a>,
    router: { get: vi.fn(), post: vi.fn(), patch: vi.fn() },
    useForm: (data) => ({ data, setData: vi.fn(), patch: vi.fn() }),
}));
vi.mock("@/Layouts/DashboardLayout", () => ({ default: ({ children }) => children }));
vi.mock("@/Components/Dashboard/OpnameTemplatePanel", () => ({ default: () => null }));
vi.mock("@/Utils/authorization", () => ({ useAuthorization: () => ({ can: () => true }) }));

const item = (id, physical) => ({
    id, system_stock: 5, physical_stock: physical, difference: physical === null ? null : physical - 5,
    adjustment_reason: "", product: { title: `Produk ${id}` },
});
const text = "Stok akan disesuaikan dengan hitungan fisik dan opname ini tidak bisa diubah lagi.";

const mount = (items) =>
    render(<Show stockOpname={{ id: 4, code: "SO-0004", status: "draft", items }} availableProducts={[]} productFilters={{}} />);
const card = () => screen.getByText("Belum Dihitung", { selector: "p" }).parentElement;
const open = async () => {
    await userEvent.click(screen.getByRole("button", { name: "Finalize Stock Opname" }));
    return screen.findByRole("dialog", { name: "Finalisasi stock opname?" });
};

beforeEach(() => {
    vi.clearAllMocks();
    globalThis.route = (name) => `/${name}`;
});

describe("StockOpname finalise", () => {
    it("asks first and posts once, only after Finalisasi", async () => {
        mount([item(1, 5)]);
        let dialog = await open();
        expect(router.post).not.toHaveBeenCalled();

        await userEvent.click(within(dialog).getByRole("button", { name: "Batal" }));
        expect(router.post).not.toHaveBeenCalled();

        dialog = await open();
        await userEvent.click(within(dialog).getByRole("button", { name: "Finalisasi" }));
        expect(router.post).toHaveBeenCalledTimes(1);
        expect(router.post).toHaveBeenCalledWith("/stock-opnames.finalize", {}, expect.any(Object));
    });

    it("says how many items are uncounted, in the card and in the dialog", async () => {
        mount([item(1, 5), item(2, null), item(3, null), item(4, null)]);
        expect(within(card()).getByText("3")).toBeInTheDocument();

        const dialog = await open();
        expect(within(dialog).getByText(`${text} 3 item belum dihitung; stoknya tidak berubah.`)).toBeInTheDocument();
    });

    it("says nothing about uncounted items when all are counted", async () => {
        mount([item(1, 5)]);
        expect(within(card()).getByText("0")).toBeInTheDocument();
        expect(within(await open()).getByText(text)).toBeInTheDocument();
    });

    // The server skips what it has no saved count for, so a typed, unsaved number still counts as uncounted.
    it("counts from the saved state, not from what is typed", async () => {
        mount([item(1, null)]);
        await userEvent.type(screen.getByRole("spinbutton"), "5");

        expect(within(card()).getByText("1")).toBeInTheDocument();
        expect(within(await open()).getByText(`${text} 1 item belum dihitung; stoknya tidak berubah.`)).toBeInTheDocument();
    });
});
