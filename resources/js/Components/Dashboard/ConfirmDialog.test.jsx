import { describe, expect, it } from "vitest";
import { render, screen } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import useConfirm from "./ConfirmDialog";

let answer; // what the awaiting caller got, once it gets one

function Page() {
    const [confirm, confirmDialog] = useConfirm();
    const ask = async () => {
        answer = await confirm({ title: "Hapus?", confirmText: "Ya", cancelText: "Batal", danger: true });
    };
    return (
        <>
            <button onClick={ask}>ask</button>
            {confirmDialog}
        </>
    );
}

describe("useConfirm", () => {
    it("shows a destructive confirmation in the danger colour", async () => {
        render(<Page />);

        await userEvent.click(screen.getByRole("button", { name: "ask" }));

        expect(await screen.findByRole("button", { name: "Ya" })).toHaveClass("bg-danger-600");
    });

    it("answers false when the page goes away while the dialog is open", async () => {
        answer = undefined;
        const { unmount } = render(<Page />);
        await userEvent.click(screen.getByRole("button", { name: "ask" }));
        await screen.findByRole("dialog");

        unmount();

        await expect.poll(() => answer).toBe(false);
    });
});
