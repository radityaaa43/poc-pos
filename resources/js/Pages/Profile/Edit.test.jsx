import { describe, expect, it, vi } from "vitest";
import { render, screen, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import i18n from "@/i18n";
import Edit from "./Edit";

vi.mock("@inertiajs/react", () => ({
    Head: () => null,
    usePage: () => ({ props: { auth: { user: { name: "Ani", email: "ani@example.test" } } } }),
    useForm: (data) => ({ data, setData: vi.fn(), errors: {}, processing: false, recentlySuccessful: true, reset: vi.fn() }),
}));
vi.mock("@/Layouts/DashboardLayout", () => ({ default: ({ children }) => <div data-testid="dashboard">{children}</div> }));

describe("Profile", () => {
    it("sits in the dashboard layout", () => {
        render(Edit.layout(<p>halaman</p>));

        expect(screen.getByTestId("dashboard")).toHaveTextContent("halaman");
    });

    it("is worded in Indonesian", async () => {
        await i18n.changeLanguage("id");
        render(<Edit />);

        expect(screen.getByRole("heading", { level: 1, name: "Profil" })).toBeInTheDocument();
        for (const name of ["Informasi profil", "Ubah kata sandi", "Hapus akun"]) {
            expect(screen.getByRole("heading", { level: 2, name })).toBeInTheDocument();
        }
        expect(screen.getByText("Perbarui nama dan email akun Anda.")).toBeInTheDocument();
        expect(screen.getByText("Pakai kata sandi yang panjang dan sulit ditebak.")).toBeInTheDocument();
        for (const label of ["Nama", "Email", "Kata sandi saat ini", "Kata sandi baru", "Ulangi kata sandi baru"]) {
            expect(screen.getByLabelText(label)).toBeInTheDocument();
        }
        expect(screen.getAllByRole("button", { name: "Simpan" })).toHaveLength(2);
        expect(screen.getAllByText("Tersimpan.")).toHaveLength(2);

        await userEvent.click(screen.getByRole("button", { name: "Hapus akun" }));
        const dialog = await screen.findByRole("dialog");

        expect(dialog).toHaveTextContent("Yakin ingin menghapus akun Anda?");
        expect(within(dialog).getByRole("button", { name: "Batal" })).toBeInTheDocument();
        expect(within(dialog).getByRole("button", { name: "Hapus akun" })).toBeInTheDocument();
    });
});
