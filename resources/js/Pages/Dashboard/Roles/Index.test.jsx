import { beforeEach, describe, expect, it, vi } from "vitest";
import { render, screen, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import Index from "./Index";

const posted = vi.fn();
let pageProps;

vi.mock("@/Layouts/DashboardLayout", () => ({ default: ({ children }) => children }));
vi.mock("@/Utils/authorization", () => ({ useAuthorization: () => ({ can: () => true }) }));
vi.mock("@inertiajs/react", async () => {
    const { statefulUseForm } = await import("@/test/inertiaForm");

    return {
        Head: () => null,
        usePage: () => ({ props: pageProps }),
        useForm: statefulUseForm((...args) => posted(...args)),
    };
});

const permissions = [
    { id: 1, name: "categories-access" },
    { id: 2, name: "categories-create" },
    { id: 3, name: "products-access" },
    { id: 4, name: "products-create" },
];
const role = (id, name, ids = []) => ({ id, name, permissions: permissions.filter((p) => ids.includes(p.id)) });

const box = (name) => screen.getByRole("checkbox", { name });
const save = () => userEvent.click(screen.getByRole("button", { name: "Simpan" }));

describe("Roles page", () => {
    beforeEach(() => {
        vi.clearAllMocks();
        pageProps = {
            roles: [role(10, "products-access", [3, 4]), role(11, "kepala gudang", [1, 4]), role(12, "cashier", [3])],
            permissions,
            errors: {},
        };
    });

    it("heads the work roles first and the module sets after them, under readable names", () => {
        render(<Index />);

        expect(screen.getAllByRole("heading", { level: 2 }).map((h) => h.textContent)).toEqual(["Peran Kerja", "Akses per Modul"]);
        expect(screen.getAllByRole("heading", { level: 3 }).map((h) => h.textContent)).toEqual([
            "Kasir",
            "kepala gudang",
            "Akses Produk",
        ]);
        expect(screen.getAllByText("Produk: tambah")[0]).not.toHaveAttribute("title");
    });

    it("finds a role by the name on screen and by its technical name", async () => {
        render(<Index />);
        const search = screen.getByRole("searchbox", { name: "Cari akses group..." });
        const found = () => screen.queryAllByRole("heading", { level: 3 }).map((h) => h.textContent);

        await userEvent.type(search, "kasir");
        expect(found()).toEqual(["Kasir"]);
        await userEvent.clear(search);
        await userEvent.type(search, "products-acc");
        expect(found()).toEqual(["Akses Produk"]);
    });

    it("says nothing matches, without offering to add a group, when a search finds no role", async () => {
        render(<Index />);
        await userEvent.type(screen.getByRole("searchbox", { name: "Cari akses group..." }), "zzz");

        expect(screen.getByText("Akses group tidak ditemukan.")).toBeInTheDocument();
        expect(screen.queryByText("Belum Ada Group")).not.toBeInTheDocument();
        expect(screen.getAllByRole("button", { name: "Tambah Group" })).toHaveLength(1);
    });

    it("offers the first group when there is none", () => {
        pageProps.roles = [];
        render(<Index />);

        expect(screen.getByText("Belum Ada Group")).toBeInTheDocument();
        expect(screen.getAllByRole("button", { name: "Tambah Group" })).toHaveLength(2);
    });

    it("groups the permissions by area and searches the label and the technical name", async () => {
        render(<Index />);
        await userEvent.click(screen.getByRole("button", { name: "Tambah Group" }));
        const dialog = within(screen.getByRole("dialog"));
        const search = dialog.getByRole("searchbox", { name: "Cari hak akses…" });

        expect(box("Pilih semua Kategori")).not.toBeChecked();
        expect(box("Pilih semua Produk")).not.toBeChecked();

        await userEvent.type(search, "Produk: tambah");
        expect(box(/products-create/)).toBeInTheDocument();
        expect(screen.queryByRole("checkbox", { name: /products-access/ })).not.toBeInTheDocument();
        expect(screen.queryByRole("checkbox", { name: "Pilih semua Kategori" })).not.toBeInTheDocument();

        await userEvent.clear(search);
        await userEvent.type(search, "categories-acc{Enter}");
        expect(box(/categories-access/)).toBeInTheDocument();
        expect(screen.queryByRole("checkbox", { name: /products-create/ })).not.toBeInTheDocument();
        expect(posted).not.toHaveBeenCalled();
    });

    it("ticks a whole area, shows a part of it as mixed, and sends the same payload on create", async () => {
        render(<Index />);
        await userEvent.click(screen.getByRole("button", { name: "Tambah Group" }));
        await userEvent.type(screen.getByRole("textbox", { name: "Nama group" }), "gudang");

        await userEvent.click(box("Pilih semua Produk"));
        expect(screen.getByText("2 hak akses dipilih")).toBeInTheDocument();
        expect(box(/products-access/)).toBeChecked();

        await userEvent.click(box(/products-access/));
        expect(box("Pilih semua Produk")).toBePartiallyChecked();
        await userEvent.click(box("Pilih semua Produk"));
        expect(box("Pilih semua Produk")).toBeChecked();

        await userEvent.click(box("Pilih semua Kategori"));
        await userEvent.click(box("Pilih semua Kategori"));
        expect(screen.getByText("2 hak akses dipilih")).toBeInTheDocument();
        await save();

        expect(posted).toHaveBeenCalledWith("/roles.store", {
            id: "",
            name: "gudang",
            selectedPermission: expect.arrayContaining([3, 4]),
            isUpdate: false,
            isOpen: true,
            _method: "post",
        });
        expect(posted.mock.calls[0][1].selectedPermission).toHaveLength(2);
    });

    it("during a search the area box acts on, and shows, the visible permissions only", async () => {
        render(<Index />);
        await userEvent.click(screen.getByRole("button", { name: "Tambah Group" }));
        const search = screen.getByRole("searchbox", { name: "Cari hak akses…" });
        const area = () => box("Pilih semua Produk");
        const count = (n) => expect(screen.getByText(`${n} hak akses dipilih`)).toBeInTheDocument();

        // Nothing hidden is picked up.
        await userEvent.type(search, "tambah");
        await userEvent.click(area());
        count(1);
        expect(area()).toBeChecked();
        await userEvent.clear(search);
        expect(box(/products-access/)).not.toBeChecked();
        expect(area()).toBePartiallyChecked();

        // A hidden selection survives ticking and unticking, and does not colour the box.
        await userEvent.click(box(/products-create/));
        await userEvent.click(box(/products-access/));
        await userEvent.type(search, "tambah");
        expect(area()).not.toBeChecked();
        expect(area()).not.toBePartiallyChecked();
        await userEvent.click(area());
        count(2);
        await userEvent.click(area());
        count(1);
        await userEvent.clear(search);
        expect(box(/products-access/)).toBeChecked();
        expect(box(/products-create/)).not.toBeChecked();
    });

    it("keeps a role's permissions when it is edited and saved", async () => {
        render(<Index />);
        const card = screen.getByRole("heading", { name: "kepala gudang" }).closest(".overflow-hidden");
        await userEvent.click(within(card).getByRole("button", { name: "Edit" }));

        expect(screen.getByText("2 hak akses dipilih")).toBeInTheDocument();
        expect(box("Pilih semua Kategori")).toBePartiallyChecked();
        await save();

        expect(posted).toHaveBeenCalledWith("/roles.update", {
            id: 11,
            name: "kepala gudang",
            selectedPermission: [1, 4],
            isUpdate: true,
            isOpen: true,
            _method: "put",
        });
    });
});
