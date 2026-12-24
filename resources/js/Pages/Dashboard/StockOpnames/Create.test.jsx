import { describe, it, expect, vi, beforeEach } from "vitest";
import { render, screen } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import "@/i18n";
import Create from "./Create";

const post = vi.fn();
vi.mock("@inertiajs/react", async () => {
    const { useState } = await import("react");
    return {
        Head: () => null,
        Link: ({ children }) => <a>{children}</a>,
        usePage: () => ({ props: { errors: {} } }),
        useForm: (initial) => {
            const [data, set] = useState(initial);
            return { data, setData: (key, value) => set((d) => ({ ...d, [key]: value })), post: () => post(data), processing: false };
        },
    };
});
vi.mock("@/Layouts/DashboardLayout", () => ({ default: ({ children }) => children }));

const warehouse = (id) => ({ id, code: `G${id}`, name: `Gudang ${id}` });
const field = () => screen.getByLabelText("Gudang / Cabang");
const submit = () => userEvent.click(screen.getByRole("button", { name: "Buat Sesi" }));

beforeEach(() => {
    vi.clearAllMocks();
    globalThis.route = (name) => `/${name}`;
});

describe("StockOpnames/Create warehouse", () => {
    it("chooses none when there are two, and asks for one", async () => {
        render(<Create warehouses={[warehouse(1), warehouse(2)]} />);
        expect(field()).toHaveValue("");
        expect(screen.getByRole("option", { name: "Pilih gudang" })).toBeInTheDocument();

        await submit();
        expect(post).not.toHaveBeenCalled();

        await userEvent.selectOptions(field(), "2");
        await submit();
        expect(post).toHaveBeenCalledWith(expect.objectContaining({ warehouse_id: "2" }));
    });

    it("keeps the only warehouse chosen", async () => {
        render(<Create warehouses={[warehouse(7)]} />);
        expect(field()).toHaveValue("7");
        expect(screen.queryByRole("option", { name: "Pilih gudang" })).toBeNull();

        await submit();
        expect(post).toHaveBeenCalledWith(expect.objectContaining({ warehouse_id: 7 }));
    });
});
