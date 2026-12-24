import { beforeEach, describe, expect, it, vi } from "vitest";
import { render, screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import toast from "react-hot-toast";
import i18n from "@/i18n";
import Index from "./Index";

const destroy = vi.fn();
let pageProps;

vi.mock("react-hot-toast", () => ({ default: { success: vi.fn(), error: vi.fn() } }));
vi.mock("@/Layouts/DashboardLayout", () => ({ default: ({ children }) => children }));
vi.mock("@/Components/Dashboard/Search", () => ({ default: () => null }));
vi.mock("@/Components/Dashboard/Pagination", () => ({ default: () => null }));
vi.mock("@/Utils/authorization", () => ({ useAuthorization: () => ({ can: () => true }) }));
vi.mock("@inertiajs/react", () => ({
    Head: () => null,
    Link: ({ children }) => children,
    usePage: () => ({ props: pageProps }),
    useForm: () => ({ data: { selectedUser: [] }, setData: vi.fn(), delete: destroy, reset: vi.fn() }),
}));

const user = { id: 1, name: "Owner", email: "owner@example.com", roles: [{ name: "super-admin" }] };

describe("Users page", () => {
    beforeEach(() => {
        vi.clearAllMocks();
        pageProps = { users: { data: [user], links: [] }, flash: {} };
    });

    it.each([
        ["id", "Pilih Semua", "Pilih Owner", "Tampilan daftar"],
        ["en", "Select All", "Select Owner", "List view"],
    ])("names the selection checkboxes in %s", async (language, all, one, listView) => {
        await i18n.changeLanguage(language);
        render(<Index />);
        await userEvent.click(screen.getByRole("button", { name: listView }));

        expect(screen.getByRole("checkbox", { name: all })).toBeInTheDocument();
        expect(screen.getByRole("checkbox", { name: one })).toBeInTheDocument();
        await i18n.changeLanguage("id");
    });

    it("names the view toggles and says which one is pressed", async () => {
        render(<Index />);
        const grid = screen.getByRole("button", { name: "Tampilan kartu" });
        const list = screen.getByRole("button", { name: "Tampilan daftar" });

        expect(grid).toHaveAttribute("aria-pressed", "true");
        expect(list).toHaveAttribute("aria-pressed", "false");
        await userEvent.click(list);
        expect(grid).toHaveAttribute("aria-pressed", "false");
        expect(list).toHaveAttribute("aria-pressed", "true");
    });

    it("cuts a long email and keeps the full address in the title", () => {
        render(<Index />);

        expect(screen.getByTitle(user.email)).toHaveClass("truncate");
    });

    it("shows the server's flashed error", () => {
        pageProps.flash = { error: "Anda tidak dapat menghapus akun Anda sendiri." };

        render(<Index />);

        expect(toast.error).toHaveBeenCalledWith("Anda tidak dapat menghapus akun Anda sendiri.");
    });

    it("does not announce a successful delete before the server has answered", async () => {
        render(<Index />);

        await userEvent.click(screen.getAllByRole("button", { name: /hapus/i })[0]);
        expect(await screen.findByRole("dialog")).toHaveTextContent("Hapus Pengguna?");
        expect(destroy).not.toHaveBeenCalled();
        await userEvent.click(screen.getByRole("button", { name: "Ya, Hapus!" }));

        await waitFor(() => expect(destroy).toHaveBeenCalled());
        expect(toast.success).not.toHaveBeenCalled();
    });

    it("keeps the user when the delete is cancelled", async () => {
        render(<Index />);

        await userEvent.click(screen.getAllByRole("button", { name: /hapus/i })[0]);
        await userEvent.click(await screen.findByRole("button", { name: "Batal" }));

        await waitFor(() => expect(screen.queryByRole("dialog")).not.toBeInTheDocument());
        expect(destroy).not.toHaveBeenCalled();
    });
});
