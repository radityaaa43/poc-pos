import { describe, it, expect, vi, beforeEach } from "vitest";
import { render, screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import "@/i18n";
import Index from "./Index";

// What the fake server answers the next save with: field errors, or nothing for success.
let refusal = null;
const sent = vi.fn();
vi.mock("@inertiajs/react", async () => {
    const { useState } = await import("react");
    return {
        Head: () => null,
        usePage: () => ({ props: { flash: {} } }),
        useForm: (initial) => {
            const [data, set] = useState(initial);
            const [errors, setErrors] = useState({});
            const save = (url, { onSuccess }) => {
                sent(url, data);
                if (refusal) setErrors(refusal);
                else onSuccess();
            };
            return {
                data,
                errors,
                setData: (key, value) => set((d) => (typeof key === "string" ? { ...d, [key]: value } : key)),
                post: save,
                put: save,
                delete: vi.fn(),
                processing: false,
                reset: () => set(initial),
                clearErrors: () => setErrors({}),
            };
        },
    };
});
vi.mock("@/Layouts/DashboardLayout", () => ({ default: ({ children }) => children }));
vi.mock("@/Utils/authorization", () => ({ useAuthorization: () => ({ can: () => true }) }));

const supplier = { id: 3, name: "Toko Kopi", phone: "0812", email: null, address: null };
const mount = () => render(<Index suppliers={[supplier]} />);
const gone = () => waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());

beforeEach(() => {
    vi.clearAllMocks();
    refusal = null;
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
