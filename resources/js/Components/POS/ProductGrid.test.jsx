import { describe, it, expect, vi, beforeAll, beforeEach } from "vitest";
import { render, screen } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import i18n from "@/i18n";
import ProductGrid from "./ProductGrid";

const auth = vi.hoisted(() => ({ permissions: {} }));
const router = vi.hoisted(() => ({ post: vi.fn(), delete: vi.fn() }));
vi.mock("@inertiajs/react", () => ({ usePage: () => ({ props: { auth } }), router }));

beforeAll(() => i18n.changeLanguage("id"));
beforeEach(() => {
    auth.permissions = {};
    vi.clearAllMocks();
    vi.stubGlobal("route", (name, id) => (id ? `${name}/${id}` : name));
    // The anchored card menu measures itself; jsdom has no ResizeObserver.
    vi.stubGlobal("ResizeObserver", class { observe() {} unobserve() {} disconnect() {} });
});

const kopi = {
    id: 1,
    title: "Kopi Susu",
    barcode: "KS-01",
    category_id: 1,
    sell_price: 15000,
    stock: 3,
};
const teh = {
    id: 2,
    title: "Teh Manis",
    barcode: null,
    category_id: 2,
    sell_price: 8000,
    stock: 20,
};
const roti = { id: 3, title: "Roti", category_id: 2, sell_price: 12000, stock: 0 };
const categories = [
    { id: 1, name: "Minuman" },
    { id: 2, name: "Makanan" },
];

function renderGrid(props = {}) {
    const handlers = {
        onCategoryChange: vi.fn(),
        onSearchChange: vi.fn(),
        onSearch: vi.fn(),
        onAddToCart: vi.fn(),
    };
    render(
        <ProductGrid
            products={[kopi, teh, roti]}
            categories={categories}
            selectedCategory={null}
            searchQuery=""
            isSearching={false}
            {...handlers}
            {...props}
        />
    );
    return handlers;
}

const title = (name) => screen.queryByRole("heading", { name });

// The product image button is named after the image alt (the title) plus its overlays.
const cardButton = (name) =>
    screen.getByRole("button", { name: new RegExp(`^${name}`) });

describe("ProductGrid", () => {
    it('shows all products for the "Semua" tab', () => {
        renderGrid({ selectedCategory: null });

        expect(title("Kopi Susu")).toBeInTheDocument();
        expect(title("Teh Manis")).toBeInTheDocument();
        expect(title("Roti")).toBeInTheDocument();
    });

    it("filters by category", () => {
        renderGrid({ selectedCategory: "2" });

        expect(title("Kopi Susu")).not.toBeInTheDocument();
        expect(title("Teh Manis")).toBeInTheDocument();
        expect(title("Roti")).toBeInTheDocument();
    });

    it("search matches title and barcode, case-insensitively", () => {
        const { rerender } = render(
            <ProductGrid
                products={[kopi, teh, roti]}
                categories={categories}
                selectedCategory={null}
                searchQuery="kopi"
            />
        );
        expect(title("Kopi Susu")).toBeInTheDocument();
        expect(title("Teh Manis")).not.toBeInTheDocument();
        expect(title("Roti")).not.toBeInTheDocument();

        rerender(
            <ProductGrid
                products={[kopi, teh, roti]}
                categories={categories}
                selectedCategory={null}
                searchQuery="ks-01"
            />
        );
        expect(title("Kopi Susu")).toBeInTheDocument();
        expect(title("Teh Manis")).not.toBeInTheDocument();

        rerender(
            <ProductGrid
                products={[kopi, teh, roti]}
                categories={categories}
                selectedCategory={null}
                searchQuery="xyz"
            />
        );
        expect(screen.getByText("Produk tidak ditemukan")).toBeInTheDocument();
    });

    it("shows the empty message when there are no products and no query", () => {
        renderGrid({ products: [] });

        expect(screen.getByText("Tidak ada produk")).toBeInTheDocument();
    });

    it("category tabs call onCategoryChange", async () => {
        const user = userEvent.setup();
        const { onCategoryChange } = renderGrid({ selectedCategory: 1 });

        await user.click(screen.getByRole("button", { name: "Semua" }));
        expect(onCategoryChange).toHaveBeenLastCalledWith(null);

        await user.click(screen.getByRole("button", { name: "Makanan" }));
        expect(onCategoryChange).toHaveBeenLastCalledWith(2);
    });

    it("stock states: low stock badge, and out-of-stock is disabled", async () => {
        const user = userEvent.setup();
        const { onAddToCart } = renderGrid();

        expect(screen.getByText("Sisa 3")).toBeInTheDocument();
        expect(screen.queryByText("Sisa 20")).not.toBeInTheDocument();
        expect(screen.getByText("Habis")).toBeInTheDocument();

        const rotiButton = cardButton("Roti");
        expect(rotiButton).toBeDisabled();
        await user.click(rotiButton);
        expect(onAddToCart).not.toHaveBeenCalled();
    });

    it("shows a menu with a required group sold out as Habis and not tappable", async () => {
        await i18n.changeLanguage("id");
        renderGrid({ products: [{ ...kopi, modifiers_sold_out: true }] });

        expect(screen.getByText("Habis")).toBeInTheDocument();
        expect(cardButton("Kopi Susu")).toBeDisabled();
    });

    it("shows a sold-out recipe menu as Habis and does not add it", async () => {
        const user = userEvent.setup();
        const americano = {
            id: 9,
            title: "Americano",
            category_id: 1,
            sell_price: 22000,
            stock: 0,
            is_composite: true,
            sold_out: true,
        };
        const { onAddToCart } = renderGrid({ products: [americano] });

        expect(screen.getByText("Habis")).toBeInTheDocument();
        const card = cardButton("Americano");
        expect(card).toBeDisabled();
        await user.click(card);
        expect(onAddToCart).not.toHaveBeenCalled();
    });

    it("clicking an in-stock product adds it with the base unit", async () => {
        const user = userEvent.setup();
        const { onAddToCart } = renderGrid();

        await user.click(cardButton("Kopi Susu"));

        expect(onAddToCart).toHaveBeenCalledTimes(1);
        expect(onAddToCart).toHaveBeenCalledWith(kopi, null);
    });

    it("disables the card while that product is being added", () => {
        renderGrid({ addingProductId: 1 });

        expect(cardButton("Kopi Susu")).toBeDisabled();
        expect(cardButton("Teh Manis")).toBeEnabled();
    });

    describe("promo price", () => {
        it("shows the promo price with the base price struck through", () => {
            const promo = {
                ...kopi,
                pricing_badge: { label: "Promo", promo_price: 12000, base_price: 15000 },
            };
            renderGrid({ products: [promo] });

            expect(screen.getByText("Rp 12.000")).toBeInTheDocument();
            expect(screen.getByText("Rp 15.000")).toHaveClass("line-through");
            expect(screen.queryByText("Promo tersedia")).not.toBeInTheDocument();
        });

        it("shows no promo price when promo_price is not below the base price", () => {
            const promo = {
                ...kopi,
                pricing_badge: { label: "Promo", promo_price: 15000, base_price: 15000 },
            };
            renderGrid({ products: [promo] });

            expect(screen.getByText("Rp 15.000")).not.toHaveClass("line-through");
            expect(screen.getAllByText(/^Rp\s/)).toHaveLength(1);
            expect(screen.getByText("Promo tersedia")).toBeInTheDocument();
        });

        it("shows no promo price when promo_price is above the base price", () => {
            const promo = {
                ...kopi,
                pricing_badge: { label: "Promo", promo_price: 16000, base_price: 15000 },
            };
            renderGrid({ products: [promo] });

            expect(screen.getByText("Rp 15.000")).not.toHaveClass("line-through");
            expect(screen.getAllByText(/^Rp\s/)).toHaveLength(1);
        });
    });

    describe("unit chips", () => {
        const box = { unit_id: 9, code: "BOX", sell_price: 140000, is_base: false };
        const withUnits = { ...kopi, units: [box] };

        it("renders the Dasar chip plus a chip per non-base unit only", () => {
            const base = { unit_id: 8, code: "PCS", sell_price: 15000, is_base: true };
            renderGrid({ products: [{ ...kopi, units: [base, box] }] });

            expect(screen.getByRole("button", { name: "Dasar" })).toBeInTheDocument();
            expect(screen.getByRole("button", { name: "BOX" })).toBeInTheDocument();
            expect(screen.queryByRole("button", { name: "PCS" })).not.toBeInTheDocument();
        });

        it("selecting a unit shows its price and adds it; Dasar returns to base", async () => {
            const user = userEvent.setup();
            const { onAddToCart } = renderGrid({ products: [withUnits] });

            await user.click(screen.getByRole("button", { name: "BOX" }));
            expect(screen.getByText(/^Rp 140\.000/)).toHaveTextContent("/BOX");

            await user.click(cardButton("Kopi Susu"));
            expect(onAddToCart).toHaveBeenLastCalledWith(withUnits, box);

            await user.click(screen.getByRole("button", { name: "Dasar" }));
            expect(screen.getByText("Rp 15.000")).toBeInTheDocument();
            expect(screen.queryByText(/\/BOX/)).not.toBeInTheDocument();

            await user.click(cardButton("Kopi Susu"));
            expect(onAddToCart).toHaveBeenLastCalledWith(withUnits, null);
        });
    });

    describe("search input", () => {
        it("typing calls onSearchChange and Enter calls onSearch", async () => {
            const user = userEvent.setup();
            const { onSearchChange, onSearch } = renderGrid();
            const input = screen.getByPlaceholderText(/Cari produk/);

            await user.type(input, "k");
            expect(onSearchChange).toHaveBeenCalledWith("k");
            expect(onSearch).not.toHaveBeenCalled();

            await user.type(input, "{Enter}");
            expect(onSearch).toHaveBeenCalledTimes(1);
        });

        it("is disabled while searching", () => {
            renderGrid({ isSearching: true });

            expect(screen.getByPlaceholderText(/Cari produk/)).toBeDisabled();
        });
    });
});

describe("ProductGrid, sold out today (REQ-014)", () => {
    const marked = { ...teh, sold_out: true, sold_out_today: true };
    const actions = (name) => screen.queryByRole("button", { name: "Atur ketersediaan", description: name });

    it("says so on a marked card and does not add it", async () => {
        const user = userEvent.setup();
        const { onAddToCart } = renderGrid({ products: [marked] });

        expect(screen.getByText("Habis hari ini")).toBeInTheDocument();
        expect(cardButton("Teh Manis")).toBeDisabled();

        await user.click(cardButton("Teh Manis"));

        expect(onAddToCart).not.toHaveBeenCalled();
    });

    it("keeps the usual label on a recipe menu that is short but not marked", () => {
        renderGrid({ products: [{ ...teh, sold_out: true, sold_out_today: false }] });

        expect(screen.getByText("Habis")).toBeInTheDocument();
        expect(screen.queryByText("Habis hari ini")).not.toBeInTheDocument();
    });

    it("offers no action without the permission", () => {
        renderGrid({ products: [kopi, marked] });

        expect(actions("Kopi Susu")).not.toBeInTheDocument();
        expect(actions("Teh Manis")).not.toBeInTheDocument();
    });

    it("keeps the menu name out of the action's name, so the name finds only the card", () => {
        auth.permissions = { "menu-sold-out-manage": true };
        renderGrid({ products: [kopi] });

        expect(screen.getAllByRole("button", { name: /Kopi Susu/ })).toHaveLength(1);
        expect(actions("Kopi Susu")).toBeInTheDocument();
    });

    it("marks an unmarked menu", async () => {
        auth.permissions = { "menu-sold-out-manage": true };
        const user = userEvent.setup();
        const { onAddToCart } = renderGrid({ products: [kopi] });

        await user.click(actions("Kopi Susu"));
        await user.click(await screen.findByRole("menuitem", { name: "Tandai habis hari ini" }));

        expect(router.post).toHaveBeenCalledWith(
            "transactions.menu-sold-out.store",
            { product_id: 1 },
            expect.objectContaining({ only: ["products"], preserveScroll: true })
        );
        expect(onAddToCart).not.toHaveBeenCalled();
    });

    it("makes a marked menu available again", async () => {
        auth.permissions = { "menu-sold-out-manage": true };
        const user = userEvent.setup();
        renderGrid({ products: [marked] });

        await user.click(actions("Teh Manis"));
        await user.click(await screen.findByRole("menuitem", { name: "Tersedia lagi" }));

        expect(router.delete).toHaveBeenCalledWith("transactions.menu-sold-out.destroy/2", expect.objectContaining({ only: ["products"] }));
        expect(router.post).not.toHaveBeenCalled();
    });

    // AC-03: the sold-out filter.
    const filterTab = () => screen.queryByRole("button", { name: /^Habis hari ini \(/ });
    const markedRoti = { ...roti, sold_out: true, sold_out_today: true };

    it("shows no filter while nothing is marked", () => {
        renderGrid({ products: [kopi, { ...teh, sold_out: true, sold_out_today: false }] });

        expect(filterTab()).not.toBeInTheDocument();
    });

    it("counts every marked menu, whatever the category shown", () => {
        renderGrid({ products: [kopi, marked, markedRoti], selectedCategory: 1 });

        expect(filterTab()).toHaveTextContent("Habis hari ini (2)");
    });

    it("lists only the marked menus, and drops the filter with the last mark", async () => {
        const user = userEvent.setup();
        const grid = (products) => (
            <ProductGrid products={products} categories={categories} selectedCategory={null} searchQuery="" onCategoryChange={() => {}} />
        );
        const { rerender } = render(grid([kopi, marked, markedRoti]));

        await user.click(filterTab());

        expect(title("Kopi Susu")).not.toBeInTheDocument();
        expect(title("Teh Manis")).toBeInTheDocument();
        expect(title("Roti")).toBeInTheDocument();

        rerender(grid([kopi, teh, roti]));

        expect(filterTab()).not.toBeInTheDocument();
        expect(title("Kopi Susu")).toBeInTheDocument();
    });

    it("leaves the filter on a category tab", async () => {
        const user = userEvent.setup();
        const { onCategoryChange } = renderGrid({ products: [kopi, marked] });

        await user.click(filterTab());
        expect(onCategoryChange).toHaveBeenLastCalledWith(null);
        await user.click(screen.getByRole("button", { name: "Semua" }));

        expect(title("Kopi Susu")).toBeInTheDocument();
        expect(title("Teh Manis")).toBeInTheDocument();
    });
});
