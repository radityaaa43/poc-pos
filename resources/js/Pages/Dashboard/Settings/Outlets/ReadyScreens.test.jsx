import { beforeAll, beforeEach, describe, expect, it, vi } from "vitest";
import { act, render, screen, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import toast from "react-hot-toast";
import i18n from "@/i18n";
import ReadyScreens from "./ReadyScreens";

const inertia = vi.hoisted(() => ({
    props: { flash: {}, errors: {} },
    router: { visit: vi.fn() },
    post: vi.fn(),
}));
vi.mock("@inertiajs/react", () => ({
    Head: () => null,
    Link: ({ href, children }) => <a href={href}>{children}</a>,
    router: inertia.router,
    usePage: () => ({ props: inertia.props }),
    useForm: (data) => ({ data, setData: vi.fn(), post: inertia.post, reset: vi.fn(), processing: false, errors: {} }),
}));
vi.mock("@/Layouts/DashboardLayout", () => ({ default: ({ children }) => <div>{children}</div> }));
vi.mock("react-hot-toast", () => ({ default: { success: vi.fn(), error: vi.fn() } }));
globalThis.route = (name, params) => [name, ...[params].flat()].filter(Boolean).join("/");

const outlet = { id: 3, name: "Cabang" };
const screens = [
    { id: 1, name: "TV depan", language: "id", status: "active", last_seen_at: null },
    { id: 2, name: "TV lama", language: "en", status: "revoked", last_seen_at: "2026-12-01T10:00:00+07:00" },
];

beforeAll(() => i18n.changeLanguage("id"));
beforeEach(() => {
    vi.clearAllMocks();
    inertia.props = { flash: {}, errors: {} };
});

describe("ReadyScreens", () => {
    const row = (name) => screen.getByText(name).closest("li");

    it("lists name, status and last seen, with the two actions on an active screen only", () => {
        render(<ReadyScreens outlet={outlet} screens={screens} feature_enabled />);

        expect(row("TV depan")).toHaveTextContent("Aktif");
        expect(row("TV depan")).toHaveTextContent("Terakhir terhubung: Belum pernah");
        expect(within(row("TV depan")).getByRole("button", { name: "Cabut" })).toBeEnabled();
        expect(within(row("TV depan")).getByRole("button", { name: "Buat ulang tautan" })).toBeEnabled();
        expect(row("TV lama")).toHaveTextContent("Dicabut");
        expect(within(row("TV lama")).queryByRole("button")).not.toBeInTheDocument();
    });

    it("sends revoke and regenerate for the screen of this outlet", async () => {
        render(<ReadyScreens outlet={outlet} screens={screens} feature_enabled />);

        await userEvent.click(screen.getByRole("button", { name: "Buat ulang tautan" }));
        expect(inertia.router.visit).toHaveBeenCalledWith("settings.outlets.ready-screens.regenerate/3/1", expect.objectContaining({ method: "post", preserveState: true }));

        // Both stay off until the request ends; the callback that ends it must reach Inertia as an option.
        expect(screen.getByRole("button", { name: "Cabut" })).toBeDisabled();
        act(() => inertia.router.visit.mock.lastCall[1].onFinish());

        await userEvent.click(screen.getByRole("button", { name: "Cabut" }));
        expect(inertia.router.visit).toHaveBeenLastCalledWith("settings.outlets.ready-screens.revoke/3/1", expect.objectContaining({ method: "delete" }));
    });

    it("shows the share of opening hours with a screen connected, and what opening hours are", () => {
        render(<ReadyScreens outlet={outlet} screens={screens} feature_enabled uptime={{ percent: 0 }} />);

        expect(screen.getByText("Layar terhubung (7 hari terakhir): 0% dari jam buka")).toBeInTheDocument();
        expect(screen.getByText("Jam buka = waktu ada shift kasir terbuka di outlet ini.")).toBeInTheDocument();
    });

    it("reads a bare dash with nothing to measure, in both languages", async () => {
        const { rerender } = render(<ReadyScreens outlet={outlet} screens={screens} feature_enabled uptime={{ percent: null }} />);

        expect(screen.getByText("Layar terhubung (7 hari terakhir): -")).toBeInTheDocument();
        expect(screen.getByText("Jam buka = waktu ada shift kasir terbuka di outlet ini.")).toBeInTheDocument();

        await act(() => i18n.changeLanguage("en"));
        rerender(<ReadyScreens outlet={outlet} screens={screens} feature_enabled uptime={{ percent: null }} />);
        expect(screen.getByText("Screens connected (last 7 days): -")).toBeInTheDocument();
        await act(() => i18n.changeLanguage("id"));
    });

    it("shows no figure for an outlet that never had a screen", () => {
        render(<ReadyScreens outlet={outlet} screens={[]} feature_enabled uptime={null} />);

        expect(screen.queryByText(/Layar terhubung \(/)).not.toBeInTheDocument();
        expect(screen.queryByText("Jam buka = waktu ada shift kasir terbuka di outlet ini.")).not.toBeInTheDocument();
    });

    it("blocks adding while the feature is off and says why", () => {
        render(<ReadyScreens outlet={outlet} screens={[]} feature_enabled={false} />);

        expect(screen.getByRole("button", { name: "Tambah layar" })).toBeDisabled();
        expect(screen.getByText("Nyalakan Layar Pesanan Siap di pengaturan outlet dulu.")).toBeInTheDocument();
        expect(screen.getByText("Belum ada layar.")).toBeInTheDocument();
    });

    it("opens the form with a name and a language", async () => {
        render(<ReadyScreens outlet={outlet} screens={[]} feature_enabled />);

        await userEvent.click(screen.getByRole("button", { name: "Tambah layar" }));

        expect(screen.getByText("Nama layar")).toBeInTheDocument();
        expect(screen.getByLabelText("Bahasa")).toHaveValue("id");
        expect(screen.getByRole("button", { name: "Buat layar" })).toBeInTheDocument();
    });

    it("shows the flashed link once and copies it", async () => {
        inertia.props = { flash: { readyScreenLink: "https://pos.test/layar/abc" }, errors: {} };
        const user = userEvent.setup(); // installs a clipboard
        render(<ReadyScreens outlet={outlet} screens={screens} feature_enabled />);

        expect(screen.getByLabelText("Tautan layar (hanya tampil sekali)")).toHaveValue("https://pos.test/layar/abc");
        await user.click(screen.getByRole("button", { name: "Salin tautan" }));

        expect(await navigator.clipboard.readText()).toBe("https://pos.test/layar/abc");
        expect(toast.success).toHaveBeenCalledWith("Tautan disalin.");
    });

    it("shows no link box without a flashed link", () => {
        render(<ReadyScreens outlet={outlet} screens={screens} feature_enabled />);

        expect(screen.queryByText("Tautan layar (hanya tampil sekali)")).not.toBeInTheDocument();
    });

    it("shows the server's refusal when the form is closed", () => {
        inertia.props = { flash: {}, errors: { name: "Maksimal 10 layar aktif per outlet." } };
        render(<ReadyScreens outlet={outlet} screens={screens} feature_enabled />);

        expect(screen.getByRole("alert")).toHaveTextContent("Maksimal 10 layar aktif per outlet.");
    });
});
