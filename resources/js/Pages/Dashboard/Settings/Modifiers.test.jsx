import { beforeEach, describe, expect, it, vi } from "vitest";
import { render, screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { router } from "@inertiajs/react";
import toast from "react-hot-toast";
import i18n from "@/i18n";
import Modifiers from "./Modifiers";

vi.mock("@inertiajs/react", () => ({ Head: () => null, router: { delete: vi.fn() } }));
vi.mock("@/Layouts/DashboardLayout", () => ({ default: ({ children }) => children }));
vi.mock("react-hot-toast", () => ({ default: { success: vi.fn(), error: vi.fn() } }));

const groups = [{ id: 4, name: "Level gula", is_required: true, min_select: 1, max_select: 1, options: [], products_count: 3 }];

beforeEach(async () => {
    vi.clearAllMocks();
    window.route = (name, id) => `/${name}/${id}`;
    await i18n.changeLanguage("id");
});

describe("Modifier groups page: delete", () => {
    it("deletes only after the confirmation, which says how many menus use the group", async () => {
        render(<Modifiers groups={groups} />);

        await userEvent.click(screen.getByRole("button", { name: "Hapus grup Level gula" }));

        expect(await screen.findByRole("dialog")).toHaveTextContent("Menu yang memakai grup ini: 3");
        expect(router.delete).not.toHaveBeenCalled();
        await userEvent.click(screen.getByRole("button", { name: "Hapus" }));

        await waitFor(() => expect(router.delete).toHaveBeenCalledWith("/settings.modifiers.destroy/4", expect.anything()));
        router.delete.mock.calls[0][1].onSuccess();
        expect(toast.success).toHaveBeenCalledWith("Grup modifier dihapus");
    });

    it("keeps the group when the confirmation is cancelled", async () => {
        render(<Modifiers groups={groups} />);

        await userEvent.click(screen.getByRole("button", { name: "Hapus grup Level gula" }));
        await userEvent.click(await screen.findByRole("button", { name: "Batal" }));

        await waitFor(() => expect(screen.queryByRole("dialog")).not.toBeInTheDocument());
        expect(router.delete).not.toHaveBeenCalled();
    });
});
