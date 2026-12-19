import { beforeEach, describe, expect, it, vi } from "vitest";
import { render, screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import toast from "react-hot-toast";
import Button from "./Button";

let answer; // how the server answers the delete
const destroy = vi.fn((url, options) => answer?.(options));
vi.mock("react-hot-toast", () => ({ default: { success: vi.fn(), error: vi.fn() } }));
vi.mock("@inertiajs/react", () => ({ useForm: () => ({ delete: destroy }) }));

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
