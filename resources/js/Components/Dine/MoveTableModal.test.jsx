import { beforeAll, beforeEach, describe, expect, it, vi } from "vitest";
import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import { router } from "@inertiajs/react";
import axios from "axios";
import toast from "react-hot-toast";
import i18n from "@/i18n";
import MoveTableModal from "./MoveTableModal";

const compatibility = vi.hoisted(() => ({ online: true }));

vi.mock("@inertiajs/react", () => ({ router: { post: vi.fn() } }));
vi.mock("axios", () => ({ default: { get: vi.fn() } }));
vi.mock("react-hot-toast", () => ({ default: { success: vi.fn(), error: vi.fn() } }));
vi.mock("@/Context/OnlineStatusContext", () => ({ useOnlineStatus: () => compatibility.online }));

const order = { id: 1, dine_table_id: 7, table: { name: "Meja 7" } };

const tables = [
    { id: 8, name: "Meja 8", area_name: "Teras", status: "occupied", open_bills: 2, reservation: null },
    { id: 9, name: "Meja 9", area_name: "Teras", status: "reserved", open_bills: 0, reservation: { guest_name: "Tamu A", starts_at: "2026-12-01T12:00:00+07:00" } },
];

beforeAll(() => i18n.changeLanguage("id"));
beforeEach(() => {
    vi.clearAllMocks();
    compatibility.online = true;
    axios.get.mockResolvedValue({ data: { tables } });
});

describe("MoveTableModal", () => {
    it("lists the outlet's tables with their status and the group note", async () => {
        render(<MoveTableModal order={order} onClose={vi.fn()} />);

        await waitFor(() => expect(screen.getByText("Meja 8")).toBeInTheDocument());
        expect(screen.getByText("Pesanan ini dan pesanan tambahannya ikut pindah.")).toBeInTheDocument();
        expect(screen.getAllByText("Terisi").length).toBeGreaterThan(0);
        expect(screen.getByText("Dipesan atas nama Tamu A")).toBeInTheDocument();
        expect(screen.getByText("Tagihan tetap terpisah.")).toBeInTheDocument();
        expect(axios.get).toHaveBeenCalledWith("/dine-orders.move-targets");
    });

    it("posts the chosen target with the table it moves from", async () => {
        router.post.mockImplementation((url, data, options) => options.onSuccess());

        render(<MoveTableModal order={order} onClose={vi.fn()} />);
        await waitFor(() => expect(screen.getByText("Meja 8")).toBeInTheDocument());

        fireEvent.click(screen.getByTestId("move-target-8"));
        fireEvent.click(screen.getByTestId("move-confirm"));

        expect(router.post).toHaveBeenCalledWith(
            "/dine-orders.move",
            { table_id: 8, from_table_id: 7 },
            expect.objectContaining({ preserveScroll: true }),
        );
    });

    it("refuses offline and queues nothing", async () => {
        compatibility.online = false;

        render(<MoveTableModal order={order} onClose={vi.fn()} />);
        await waitFor(() => expect(screen.getByText("Meja 8")).toBeInTheDocument());

        fireEvent.click(screen.getByTestId("move-target-8"));
        fireEvent.click(screen.getByTestId("move-confirm"));

        expect(toast.error).toHaveBeenCalledWith("Tidak ada koneksi. Pesanan tidak dipindah.");
        expect(router.post).not.toHaveBeenCalled();
    });

    it("shows the server's refusal as a toast", async () => {
        router.post.mockImplementation((url, data, options) => {
            options.onError({ order: "Pesanan sudah di meja Meja 9. Muat ulang halaman." });
            options.onFinish?.();
        });

        render(<MoveTableModal order={order} onClose={vi.fn()} />);
        await waitFor(() => expect(screen.getByText("Meja 8")).toBeInTheDocument());

        fireEvent.click(screen.getByTestId("move-target-8"));
        fireEvent.click(screen.getByTestId("move-confirm"));

        expect(toast.error).toHaveBeenCalledWith("Pesanan sudah di meja Meja 9. Muat ulang halaman.");
    });

    it("speaks English too", async () => {
        await i18n.changeLanguage("en");
        try {
            render(<MoveTableModal order={order} onClose={vi.fn()} />);
            await waitFor(() => expect(screen.getByText("Move order to another table")).toBeInTheDocument());
            expect(screen.getByText("Move")).toBeInTheDocument();
            expect(screen.getAllByText("Occupied").length).toBeGreaterThan(0);
        } finally {
            await i18n.changeLanguage("id");
        }
    });
});
