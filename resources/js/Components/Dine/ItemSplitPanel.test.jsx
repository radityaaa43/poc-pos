import { beforeAll, beforeEach, describe, expect, it, vi } from "vitest";
import { render, screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import axios from "axios";
import i18n from "@/i18n";
import ItemSplitPanel from "./ItemSplitPanel";

vi.mock("axios", () => ({ default: { post: vi.fn() } }));
vi.mock("@inertiajs/react", () => ({ router: { post: vi.fn() } }));
vi.mock("react-hot-toast", () => ({ default: { error: vi.fn() } }));

const table = { id: 7, name: "Meja 7" };
const lines = [
    { transaction_id: 1, transaction_detail_id: 11, name: "Rujak", qty: 2, source: "qr" },
    { transaction_id: 2, transaction_detail_id: 12, name: "Air", qty: 1, source: "pos" },
];

// What the server answers for Rujak 1 + Air on part 1 and Rujak 1 on part 2.
const preview = (discount = 0) => ({
    parts: [
        {
            position: 1,
            items: [
                { transaction_detail_id: 11, name: "Rujak", qty: 1, amount: 10000 },
                { transaction_detail_id: 12, name: "Air", qty: 1, amount: 5000 },
            ],
            subtotal: 15000,
            discount_share: discount,
            total: 15000 - discount,
        },
        { position: 2, items: [{ transaction_detail_id: 11, name: "Rujak", qty: 1, amount: 10000 }], subtotal: 10000, discount_share: 0, total: 10000 },
    ],
    unassigned: [],
    complete: true,
});

const panel = () => render(<ItemSplitPanel table={table} lines={lines} onClose={vi.fn()} />);

// Rujak 1 + Air on part 1, then Rujak 1 on part 2: the state every preview describes.
const assignAll = async (user) => {
    await user.click(screen.getByTestId("qty-plus-11"));
    await user.click(screen.getByTestId("qty-plus-12"));
    await user.click(screen.getByTestId("part-chip-2"));
    await user.click(screen.getByTestId("qty-plus-11"));
};

beforeAll(() => i18n.changeLanguage("id"));
beforeEach(() => {
    vi.clearAllMocks();
    axios.post.mockResolvedValue({ data: preview() });
});

describe("ItemSplitPanel assignment", () => {
    it("lists each owed line with its source and what is left to assign", () => {
        panel();

        expect(screen.getByText("Rujak")).toBeInTheDocument();
        expect(screen.getByText("QR")).toBeInTheDocument();
        expect(screen.getByText("POS")).toBeInTheDocument();
        expect(screen.getByTestId("left-11")).toHaveTextContent("Belum ditetapkan: 2");
        expect(screen.getByTestId("left-12")).toHaveTextContent("Belum ditetapkan: 1");
    });

    it("moves a line's units with the stepper and says when all are assigned", async () => {
        const user = userEvent.setup();
        panel();

        await user.click(screen.getByTestId("qty-plus-11"));
        expect(screen.getByTestId("qty-11")).toHaveTextContent("1");
        expect(screen.getByTestId("left-11")).toHaveTextContent("Belum ditetapkan: 1");

        await user.click(screen.getByTestId("qty-minus-11"));
        expect(screen.getByTestId("qty-11")).toHaveTextContent("0");
        expect(screen.getByTestId("qty-minus-11")).toBeDisabled();

        await user.click(screen.getByTestId("assign-rest-12"));
        expect(screen.getByTestId("left-12")).toHaveTextContent("Semua ditetapkan");
    });

    it("disables Buat split while a unit is unassigned and says why", () => {
        panel();

        expect(screen.getByTestId("create-item-split")).toBeDisabled();
        expect(screen.getByText("Masih ada item yang belum ditetapkan.")).toBeInTheDocument();
    });

    it("disables Buat split while a part is empty and says why", async () => {
        const user = userEvent.setup();
        panel();

        await user.click(screen.getByTestId("add-part"));
        await user.click(screen.getByTestId("part-chip-1"));
        await user.click(screen.getByTestId("qty-plus-11"));
        await user.click(screen.getByTestId("qty-plus-12"));
        await user.click(screen.getByTestId("part-chip-2"));
        await user.click(screen.getByTestId("qty-plus-11"));

        expect(screen.getByTestId("create-item-split")).toBeDisabled();
        expect(screen.getByText("Setiap bagian harus berisi minimal satu item.")).toBeInTheDocument();
    });
});

describe("ItemSplitPanel preview", () => {
    it("shows the server's part numbers exactly as received", async () => {
        const user = userEvent.setup();
        panel();

        await assignAll(user);
        await waitFor(() => expect(screen.getByTestId("part-card-1")).toBeInTheDocument());

        expect(axios.post).toHaveBeenLastCalledWith("/dine.table-bill.preview-items", {
            type: "item",
            parts: [
                { items: [{ transaction_detail_id: 11, qty: 1 }, { transaction_detail_id: 12, qty: 1 }] },
                { items: [{ transaction_detail_id: 11, qty: 1 }] },
            ],
        });
        expect(screen.getByTestId("part-card-1")).toHaveTextContent("1 × Rujak");
        expect(screen.getByTestId("part-card-1")).toHaveTextContent("1 × Air");
        expect(screen.getByTestId("part-card-1")).toHaveTextContent(/Rp\s*15\.000/);
        expect(screen.getByTestId("part-card-2")).toHaveTextContent(/Rp\s*10\.000/);
    });

    it("hides the bill discount at zero and shows it when a part carries one", async () => {
        const user = userEvent.setup();
        panel();
        await assignAll(user);
        await waitFor(() => expect(screen.getByTestId("part-card-1")).toBeInTheDocument());
        expect(screen.queryByTestId("bill-discount")).toBeNull();

        axios.post.mockResolvedValue({ data: preview(500) });
        await user.click(screen.getByTestId("qty-minus-11"));
        await user.click(screen.getByTestId("qty-plus-11"));

        await waitFor(() => expect(screen.getByTestId("bill-discount")).toBeInTheDocument());
        expect(screen.getByTestId("bill-discount")).toHaveTextContent("Diskon tagihan");
        expect(screen.getByTestId("bill-discount")).toHaveTextContent(/Rp\s*500/);
        expect(screen.getByTestId("part-card-1")).toHaveTextContent(/Rp\s*14\.500/);
    });

    it("reads a negative share as tax and charges, never as a discount", async () => {
        const user = userEvent.setup();
        panel();
        await assignAll(user);
        await waitFor(() => expect(screen.getByTestId("part-card-1")).toBeInTheDocument());

        // A surcharge is owed above the gross: the server sends the share as −A, a negative amount.
        axios.post.mockResolvedValue({ data: preview(-500) });
        await user.click(screen.getByTestId("qty-minus-11"));
        await user.click(screen.getByTestId("qty-plus-11"));

        await waitFor(() => expect(screen.getByTestId("bill-discount")).toBeInTheDocument());
        expect(screen.getByTestId("bill-discount")).toHaveTextContent("Pajak dan biaya");
        expect(screen.getByTestId("bill-discount")).not.toHaveTextContent("Diskon tagihan");
        expect(screen.getByTestId("bill-discount")).toHaveTextContent(/Rp\s*500/);
        expect(screen.getByTestId("part-card-1")).toHaveTextContent(/Rp\s*15\.500/);
    });
});

describe("ItemSplitPanel language", () => {
    it("speaks English to an English browser", async () => {
        await i18n.changeLanguage("en");
        try {
            panel();

            expect(screen.getByRole("heading", { name: "Split per item" })).toBeInTheDocument();
            expect(screen.getByTestId("left-11")).toHaveTextContent("Unassigned: 2");
            expect(screen.getByTestId("create-item-split")).toHaveTextContent("Create split");
            expect(screen.getAllByText("Rest to this part")).toHaveLength(2);
        } finally {
            await i18n.changeLanguage("id");
        }
    });
});
