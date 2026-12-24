import { beforeEach, describe, expect, it, vi } from "vitest";
import { render, screen } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import Sidebar from "./Sidebar";
import Navbar from "./Navbar";
import en from "@/i18n/locales/en.json";
import id from "@/i18n/locales/id.json";

let url = "/dashboard";
const storeName = "Toko Serba Ada Makmur Sejahtera Abadi";
// Stable references, as Inertia gives: Notification re-syncs whenever these arrays change.
const props = {
    auth: { super: true, user: { name: "Ani" } },
    storeProfile: { name: storeName },
    lowStockNotifications: [],
    expiringBatchNotifications: [],
    receivableNotifications: [],
    payableNotifications: [],
};

vi.mock("@inertiajs/react", () => ({
    usePage: () => ({ url, props }),
    Link: ({ href, children, ...props }) => <a href={href} {...props}>{children}</a>,
    useForm: () => ({ post: vi.fn() }),
    router: { post: vi.fn(), reload: vi.fn() },
}));
// Only the bell's text is resolved from the real locale files; every other key is returned as is.
let locale = id;
vi.mock("react-i18next", () => ({
    useTranslation: () => ({
        t: (key, options) =>
            key === "notifications.bell" ? locale.notifications.bell.replace("{{count}}", options.count) : key,
    }),
}));
vi.mock("@/i18n", () => ({ default: { t: (key) => key }, languages: [{ code: "id", name: "Indonesia", nativeName: "Indonesia" }] }));
vi.mock("@/Hooks/useTour", () => ({ useTour: () => ({ start: vi.fn(), isActive: false }) }));
vi.mock("@/Components/Dashboard/LanguageSwitcher", () => ({ default: () => null }));

// Ziggy gives absolute URLs; Inertia's page.url is relative.
beforeEach(() => {
    url = "/dashboard";
    vi.stubGlobal("route", (name) =>
        name === "dashboard"
            ? "http://pos.test/dashboard"
            : `http://pos.test/dashboard/${name.replace(/\.(index|mine|edit)$/, "").replaceAll(".", "/")}`,
    );
});

const current = () => [...document.querySelectorAll('[aria-current="page"]')].map((el) => el.getAttribute("title") || el.textContent.trim());

describe("Sidebar current item", () => {
    it.each([
        ["the home page", "/dashboard", ["sidebar.items.dashboard"]],
        ["an index page with a query string", "/dashboard/categories?search=kopi#top", ["sidebar.items.categories"]],
        ["a detail page", "/dashboard/stock-opnames/7", ["sidebar.items.stockOpname"]],
        ["a form page", "/dashboard/products/7/edit", ["sidebar.items.products"]],
        ["a submenu page, the longer path winning", "/dashboard/users/create", ["sidebar.items.usersCreate"]],
        ["a submenu detail page", "/dashboard/users/7/edit", ["sidebar.items.usersList"]],
        ["the table bill, opened from dine-in orders", "/dashboard/dine/tables/3/bill", ["sidebar.items.dineOrders"]],
        ["a page outside the menu", "/dashboard/profile", []],
    ])("marks %s", (_, page, expected) => {
        url = page;
        render(<Sidebar sidebarOpen />);

        expect(current()).toEqual(expected);
    });

    it("marks it on the collapsed sidebar, and names the group button", () => {
        url = "/dashboard/users/7/edit";
        render(<Sidebar sidebarOpen={false} />);

        expect(current()).toEqual(["sidebar.items.usersList"]);
        expect(screen.getByRole("button", { name: "sidebar.items.users" })).toHaveAttribute("aria-expanded", "true");
    });

    it("scrolls the current item into view inside the sidebar", () => {
        const scroll = vi.fn();
        Element.prototype.scrollIntoView = scroll;
        url = "/dashboard/users/create";
        render(<Sidebar sidebarOpen />);

        expect(scroll).toHaveBeenCalledWith({ block: "nearest" });
        expect(scroll.mock.contexts[0]).toHaveAttribute("aria-current", "page");
        delete Element.prototype.scrollIntoView;
    });

    it("opens the group when a visit lands inside it", async () => {
        const { rerender } = render(<Sidebar sidebarOpen />);
        expect(current()).toEqual(["sidebar.items.dashboard"]);

        url = "/dashboard/users/7/edit";
        rerender(<Sidebar sidebarOpen />);

        expect(current()).toEqual(["sidebar.items.usersList"]);
        await userEvent.click(screen.getByRole("button", { name: "sidebar.items.users" }));
        expect(current()).toEqual([]);
    });
});

describe("Navbar", () => {
    const navbar = () => render(<Navbar toggleSidebar={vi.fn()} themeSwitcher={vi.fn()} darkMode={false} />);

    it("titles the page with the current item", () => {
        url = "/dashboard/products/7/edit?from=list";
        navbar();

        expect(screen.getByRole("heading", { level: 1 })).toHaveTextContent("sidebar.items.products");
    });

    it("shows no title outside the menu", () => {
        url = "/dashboard/profile";
        navbar();

        expect(screen.queryByRole("heading", { level: 1 })).not.toBeInTheDocument();
    });

    it("cuts a long store name with an ellipsis", () => {
        navbar();

        expect(screen.getByText(storeName)).toHaveClass("truncate");
    });

    it("names the bell in English too", () => {
        locale = en;
        window.innerWidth = 1280;
        navbar();

        expect(screen.getByRole("button", { name: "Notifications (0)" })).toBeInTheDocument();
        locale = id;
    });

    it.each(["Toggle Sidebar", "tour.button", "Dark Mode", "Notifikasi (0)", "Ani"])("names the %s button", (name) => {
        window.innerWidth = 1280;
        navbar();

        expect(screen.getByRole("button", { name })).toBeInTheDocument();
    });
});
