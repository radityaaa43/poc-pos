import { describe, it, expect, vi, beforeAll } from "vitest";
import { render, screen } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import i18n from "@/i18n";
import POSLayout from "./POSLayout";

vi.mock("@inertiajs/react", () => ({
    Link: ({ children, href, className }) => (
        <a href={href} className={className}>
            {children}
        </a>
    ),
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
vi.mock("@/Components/Dashboard/LanguageSwitcher", () => ({ default: () => <button type="button">ID</button> }));
vi.mock("@/Components/Attendance/ClockButton", () => ({ default: () => null }));
vi.mock("@/Components/POS/OfflineKitchenNotice", () => ({ OfflineKitchenMarker: () => null }));
vi.mock("@/Utils/offlineDb", () => ({ getPendingCount: async () => 0, pruneExpiredPendingTransactions: async () => {} }));

beforeAll(() => {
    i18n.changeLanguage("id");
    globalThis.route = (name) => `/${name}`;
});

describe("POS header", () => {
    it("cuts a long store name and keeps the secondary actions in the menu", async () => {
        render(<POSLayout />);
        expect(screen.getByText("Toko Dengan Nama Yang Sangat Panjang")).toHaveClass("truncate");

        await userEvent.click(screen.getByRole("button", { name: "Menu" }));

        // jsdom applies no CSS, so the header copy (shown from xl) is counted next to the menu's.
        for (const title of [i18n.t("tour.button"), "Fullscreen", "Dark Mode"]) {
            expect(screen.getAllByTitle(title)).toHaveLength(2);
        }
        expect(screen.getAllByRole("button", { name: "ID" })).toHaveLength(2);
        expect(screen.getByRole("link", { name: "Keluar" })).toBeInTheDocument();
        expect(screen.getByRole("link", { name: /Profil.*Ani/ })).toBeInTheDocument();
        expect(screen.getAllByRole("link", { name: /Shift aktif • 100\.000/ })).toHaveLength(2);
    });
});
