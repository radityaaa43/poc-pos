import { describe, it, expect, vi, beforeEach } from "vitest";
import { render, screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { router } from "@inertiajs/react";
import "@/i18n";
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
        expect(
            within(await open()).getByText(`${text} 1 item belum dihitung; stoknya tidak berubah. 1 item sudah diisi tetapi belum disimpan; angkanya tidak ikut.`),
        ).toBeInTheDocument();
    });

    it("warns about a typed, unsaved number, and not once it matches the saved one again", async () => {
        // A difference needs a reason, or the finalise button stays disabled.
        mount([{ ...item(1, 4), adjustment_reason: "Rusak" }]);
        const lost = `${text} 1 item sudah diisi tetapi belum disimpan; angkanya tidak ikut.`;
        const field = screen.getByRole("spinbutton");
        await userEvent.clear(field);
        await userEvent.type(field, "3");

        let dialog = await open();
        expect(within(dialog).getByText(lost)).toBeInTheDocument();
        await userEvent.click(within(dialog).getByRole("button", { name: "Batal" }));
        await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());

        await userEvent.clear(field);
        await userEvent.type(field, "4");
        dialog = await open();
        expect(within(dialog).getByText(text)).toBeInTheDocument();
    });
});

describe("StockOpname unsaved counts", () => {
    const page = (items, status = "draft") => (
        <Show stockOpname={{ id: 4, code: "SO-0004", status, items }} availableProducts={[]} productFilters={{}} />
    );
    const fields = () => screen.getAllByRole("spinbutton");

    it("keeps what was typed in the other rows after one row is saved", async () => {
        const view = render(page([item(1, null), item(2, null)]));
        await userEvent.type(fields()[0], "5");
        await userEvent.type(fields()[1], "3");
        await userEvent.type(screen.getAllByRole("textbox")[1], "Rusak");

        // The save reloads the props; the server answers with its own value for the saved row.
        view.rerender(page([{ ...item(1, 4), adjustment_reason: "Hilang" }, item(2, null)]));

        expect(fields()[0]).toHaveValue(4);
        expect(screen.getAllByRole("textbox")[0]).toHaveValue("Hilang");
        expect(fields()[1]).toHaveValue(3);
        expect(screen.getAllByRole("textbox")[1]).toHaveValue("Rusak");
        expect(screen.getByText("-2")).toBeInTheDocument();
        expect(
            within(await open()).getByText(`${text} 1 item belum dihitung; stoknya tidak berubah. 1 item sudah diisi tetapi belum disimpan; angkanya tidak ikut.`),
        ).toBeInTheDocument();
    });

    it("shows the saved values once the session is finalised", async () => {
        const view = render(page([item(1, null)]));
        await userEvent.type(fields()[0], "5");

        view.rerender(page([item(1, null)], "finalized"));

        expect(fields()[0]).toHaveValue(null);
    });
});
