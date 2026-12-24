import { beforeEach, describe, expect, it, vi } from "vitest";
import { render, screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import toast from "react-hot-toast";
import Button from "./Button";
import "@/i18n";

let answer; // how the server answers the delete
const destroy = vi.fn((url, options) => answer?.(options));
vi.mock("react-hot-toast", () => ({ default: { success: vi.fn(), error: vi.fn() } }));
vi.mock("@inertiajs/react", () => ({
    Link: ({ href, children, ...props }) => <a href={href} {...props}>{children}</a>,
    useForm: () => ({ delete: destroy }),
}));

const openConfirmation = async () => {
    render(<Button type="delete" url="/products/1" icon="x" />);
    await userEvent.click(screen.getByRole("button"));
    return screen.findByRole("dialog");
};

describe("delete Button", () => {
    beforeEach(() => {
        vi.clearAllMocks();
        answer = undefined;
    });

    it("asks in the house dialog and deletes only after the confirmation", async () => {
        const dialog = await openConfirmation();

        expect(dialog).toHaveTextContent("Hapus Data?");
        expect(dialog).toHaveTextContent("Data yang dihapus tidak dapat dikembalikan!");
        expect(destroy).not.toHaveBeenCalled();

        await userEvent.click(screen.getByRole("button", { name: "Ya, Hapus!" }));

        await waitFor(() => expect(destroy).toHaveBeenCalledWith("/products/1", expect.anything()));
    });

    it("leaves the data alone when cancelled", async () => {
        await openConfirmation();

        await userEvent.click(screen.getByRole("button", { name: "Batal" }));

        await waitFor(() => expect(screen.queryByRole("dialog")).not.toBeInTheDocument());
        expect(destroy).not.toHaveBeenCalled();
    });

    it.each([
        ["onSuccess", "success", "Data berhasil dihapus!", {}],
        ["onError", "error", "Dipakai opsi", { delete: "Dipakai opsi" }],
    ])("announces what the server answered with a toast (%s)", async (callback, kind, message, args) => {
        answer = (options) => options[callback](args);
        await openConfirmation();

        await userEvent.click(screen.getByRole("button", { name: "Ya, Hapus!" }));

        await waitFor(() => expect(toast[kind]).toHaveBeenCalledWith(message));
    });
});

describe("icon-only Button", () => {
    it.each([
        ["delete", "button", "Hapus"],
        ["edit", "link", "Edit"],
    ])("names the %s form", (type, role, name) => {
        render(<Button type={type} href="/x" url="/x" icon={<svg />} />);

        expect(screen.getByRole(role, { name })).toBeInTheDocument();
    });

    it("keeps the name the page gives", () => {
        render(<Button type="delete" url="/x" icon={<svg />} aria-label="Hapus Teras" />);

        expect(screen.getByRole("button", { name: "Hapus Teras" })).toBeInTheDocument();
    });

    it("names a modal form from its title", () => {
        render(<Button type="modal" icon={<svg />} title="Atur ulang" />);

        expect(screen.getByRole("button", { name: "Atur ulang" })).toBeInTheDocument();
    });

    it("keeps the label readable when it is hidden on small screens", () => {
        render(<Button type="link" href="/x" icon={<svg />} label="Tambah" added />);

        expect(screen.getByText("Tambah")).toHaveClass("sr-only", "lg:not-sr-only");
    });
});
