import { describe, it, expect, vi, beforeEach } from "vitest";
import { render, screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { router } from "@inertiajs/react";
import "@/i18n";
import Index from "./Index";

// What the fake server answers the next save with: field errors, or nothing for success.
let refusal = null;
const sent = vi.fn();
// The real useForm, so its own defaults handling runs; only the network is faked.
vi.mock("@inertiajs/react", async (importOriginal) => ({
    ...(await importOriginal()),
    Head: () => null,
    usePage: () => ({ props: { flash: {} } }),
}));
vi.mock("@/Layouts/DashboardLayout", () => ({ default: ({ children }) => children }));
vi.mock("@/Utils/authorization", () => ({ useAuthorization: () => ({ can: () => true }) }));

const supplier = { id: 3, name: "Toko Kopi", phone: "0812", email: null, address: null };
const mount = () => render(<Index suppliers={[supplier]} />);
const gone = () => waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());

beforeEach(() => {
    vi.clearAllMocks();
    refusal = null;
    const answer = (url, data, options) => {
        sent(url, data);
        if (refusal) options.onError(refusal);
        else options.onSuccess({ props: {} });
    };
    vi.spyOn(router, "post").mockImplementation(answer);
    vi.spyOn(router, "put").mockImplementation(answer);
    globalThis.route = (name, id) => (id ? `/${name}/${id}` : `/${name}`);
});

describe("Suppliers/Index form", () => {
    it("is closed until Tambah Supplier opens it, and closes after saving", async () => {
        mount();
        expect(screen.queryByRole("textbox")).toBeNull();

        await userEvent.click(screen.getByRole("button", { name: "Tambah Supplier" }));
        const dialog = await screen.findByRole("dialog", { name: "Tambah Supplier" });
        await userEvent.type(within(dialog).getByLabelText("Nama"), "Toko Baru");
        await userEvent.click(within(dialog).getByRole("button", { name: "Simpan" }));

        expect(sent).toHaveBeenCalledWith("/suppliers.store", expect.objectContaining({ name: "Toko Baru" }));
        await gone();
    });

    it("starts empty for the next supplier after one is saved", async () => {
        mount();
        await userEvent.click(screen.getByRole("button", { name: "Tambah Supplier" }));
        let dialog = await screen.findByRole("dialog");
        await userEvent.type(within(dialog).getByLabelText("Nama"), "Toko Baru");
        await userEvent.click(within(dialog).getByRole("button", { name: "Simpan" }));
        await gone();

        await userEvent.click(screen.getByRole("button", { name: "Tambah Supplier" }));
        dialog = await screen.findByRole("dialog", { name: "Tambah Supplier" });
        expect(within(dialog).getByLabelText("Nama")).toHaveValue("");
    });

    it("stays open with the error at its field", async () => {
        mount();
        await userEvent.click(screen.getByRole("button", { name: "Tambah Supplier" }));
        const dialog = await screen.findByRole("dialog");
        await userEvent.type(within(dialog).getByLabelText("Nama"), "Toko Baru");

        refusal = { email: "Email tidak valid." };
        await userEvent.click(within(dialog).getByRole("button", { name: "Simpan" }));

        expect(screen.getByRole("dialog")).toBeInTheDocument();
        expect(within(dialog).getByLabelText("Email")).toHaveAccessibleDescription("Email tidak valid.");
    });

    it("opens a supplier for editing, and starts empty again afterwards", async () => {
        mount();
        await userEvent.click(screen.getByRole("button", { name: "Edit Toko Kopi" }));
        let dialog = await screen.findByRole("dialog", { name: "Edit Supplier" });
        expect(within(dialog).getByLabelText("Nama")).toHaveValue("Toko Kopi");

        await userEvent.click(within(dialog).getByRole("button", { name: "Batal" }));
        await gone();
        await userEvent.click(screen.getByRole("button", { name: "Tambah Supplier" }));
        dialog = await screen.findByRole("dialog", { name: "Tambah Supplier" });
        expect(within(dialog).getByLabelText("Nama")).toHaveValue("");
    });
});
