import { describe, it, expect, vi, beforeEach } from "vitest";
import { render, screen, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { router } from "@inertiajs/react";
import "@/i18n";
import Show from "./Show";

vi.mock("@inertiajs/react", () => ({
    Head: () => null,
    Link: ({ children }) => <a>{children}</a>,
    router: { post: vi.fn() },
}));
vi.mock("react-hot-toast", () => ({ default: { success: vi.fn(), error: vi.fn() } }));
vi.mock("@/Layouts/DashboardLayout", () => ({ default: ({ children }) => children }));

const log = (id, status) => ({ id, status, customer: { id, name: `C${id}` }, payload: {} });
const campaign = {
    id: 1,
    name: "Promo",
    type: "promo_broadcast",
    status: "ready",
    logs: [log(1, "ready_to_send"), log(2, "sent"), log(3, "skipped")],
    audience_snapshot: [],
};

beforeEach(() => {
    vi.clearAllMocks();
    globalThis.route = (name, id) => `/${name}/${id}`;
});

describe("CrmCampaigns/Show", () => {
    it("lets an unsent log be skipped, and only an unsent one", async () => {
        render(<Show campaign={campaign} />);

        const skip = screen.getAllByRole("button", { name: "Lewati" });
        expect(skip).toHaveLength(1);

        await userEvent.click(skip[0]);

        expect(router.post).toHaveBeenCalledWith("/crm-campaign-logs.skip/1");
    });

    it("lists the recipients, not the raw snapshot, and reads type and status in Indonesian", () => {
        render(
            <Show
                campaign={{
                    ...campaign,
                    audience_snapshot: [
                        { customer_id: 1, name: "Budi", no_telp: "0812", segments: [] },
                        // Invoice and reminder snapshots carry no name.
                        { customer_id: 2, receivable_id: 9, invoice: "TRX-9", due_date: "2026-12-01", remaining: 15000 },
                    ],
                }}
            />,
        );

        const list = screen.getByRole("list", { name: "Penerima" });
        const rows = within(list).getAllByRole("listitem");
        expect(rows).toHaveLength(2);
        expect(rows[0]).toHaveTextContent("Budi0812");
        expect(rows[1].textContent.replace(/\u00a0/g, " ")).toBe("C2TRX-9 • Sisa Rp 15.000 • Jatuh Tempo 1 Des 2026");
        expect(screen.queryByText(/customer_id/)).toBeNull();
        expect(screen.getByText(/Siaran Promo • status Siap Dikirim/)).toBeInTheDocument();
        for (const name of ["Riwayat Pengiriman", "Penerima"]) expect(screen.getByRole("heading", { name })).toBeInTheDocument();
        for (const name of ["Pelanggan", "Pesan"]) expect(screen.getByRole("columnheader", { name })).toBeInTheDocument();
        for (const name of ["Siap Dikirim", "Terkirim", "Dilewati"]) expect(screen.getByRole("cell", { name })).toBeInTheDocument();
    });
});
