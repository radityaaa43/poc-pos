import { describe, it, expect, vi, beforeAll } from "vitest";
import { render, screen, within, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import i18n from "@/i18n";
import POSLayout from "./POSLayout";

vi.mock("@inertiajs/react", () => ({
    Link: ({ children, href, className }) => (
        <a href={href} className={className}>
            {children}
        </a>
    ),
    useForm: () => ({ post: vi.fn(), transform: vi.fn(), processing: false }),
    usePage: () => ({
        props: {
            auth: { user: { id: 1, name: "Ani" } },
            storeProfile: { name: "Toko Dengan Nama Yang Sangat Panjang" },
            activeCashierShift: { id: 3, expected_cash: 100000 },
        },
    }),
}));
vi.mock("@/Context/ThemeSwitcherContext", () => ({ useTheme: () => ({ darkMode: false, themeSwitcher: vi.fn() }) }));
vi.mock("@/Context/OnlineStatusContext", () => ({ useOnlineStatus: () => true }));
vi.mock("@/Hooks/useTour", () => ({ useTour: () => ({ start: vi.fn(), isActive: false }) }));
vi.mock("@/Components/Dashboard/Notification", () => ({ default: () => null }));
vi.mock("@/Components/Attendance/ClockButton", () => ({ default: () => null }));
vi.mock("@/Components/POS/OfflineKitchenNotice", () => ({ OfflineKitchenMarker: () => null }));
vi.mock("@/Utils/offlineDb", () => ({ getPendingCount: async () => 0, pruneExpiredPendingTransactions: async () => {} }));

beforeAll(() => {
    i18n.changeLanguage("id");
    globalThis.route = (name) => `/${name}`;
    // jsdom has none; the Headless UI menu measures with it.
    globalThis.ResizeObserver = class {
        observe() {}
        unobserve() {}
        disconnect() {}
    };
});

describe("POS header", () => {
    it("cuts a long store name and keeps the secondary actions in the menu", async () => {
        render(<POSLayout />);
        expect(screen.getByText("Toko Dengan Nama Yang Sangat Panjang")).toHaveClass("truncate");

        await userEvent.click(screen.getByRole("button", { name: "Menu" }));

        // jsdom applies no CSS, so the header copy (shown from xl) is in the document next to the menu's.
        for (const title of [i18n.t("tour.button"), "Fullscreen", "Dark Mode"]) {
            expect(screen.getAllByTitle(title)).toHaveLength(2);
        }
        const menu = within(screen.getByRole("dialog", { name: "Menu" }));
        expect(menu.getByRole("button", { name: "ID" })).toBeInTheDocument();
        expect(menu.getByRole("link", { name: "Keluar" })).toBeInTheDocument();
        expect(menu.getByRole("link", { name: /Profil.*Ani/ })).toBeInTheDocument();
        expect(menu.getByRole("link", { name: /Shift aktif • 100\.000/ })).toBeInTheDocument();
    });

    it("closes the menu on Escape and gives the focus back to its button", async () => {
        const user = userEvent.setup();
        render(<POSLayout />);
        const button = screen.getByRole("button", { name: "Menu" });

        await user.click(button);
        const menu = screen.getByRole("dialog", { name: "Menu" });
        expect(menu).toContainElement(document.activeElement);
        expect(button).toHaveAttribute("aria-controls", "pos-menu");
        expect(document.getElementById("pos-menu")).not.toBeNull();

        // Escape in the open language list closes the list only.
        await user.click(within(menu).getByRole("button", { name: "ID" }));
        expect(screen.getByRole("menu")).toBeInTheDocument();
        await user.keyboard("{Escape}");
        await waitFor(() => expect(screen.queryByRole("menu")).toBeNull());
        expect(menu).toBeInTheDocument();

        await user.keyboard("{Escape}");
        expect(screen.queryByRole("dialog")).toBeNull();
        expect(button).toHaveFocus();
    });
});
