import { describe, it, expect, vi } from "vitest";
import { render, screen } from "@testing-library/react";
import "@/i18n";
import Campaigns from "./Index";
import Reminders from "../CrmReminders/Index";

vi.mock("@inertiajs/react", () => ({
    Head: () => null,
    Link: ({ children }) => <a>{children}</a>,
    router: { get: vi.fn() },
    useForm: () => ({ delete: vi.fn() }),
}));
vi.mock("@/Layouts/DashboardLayout", () => ({ default: ({ children }) => children }));
vi.mock("@/Utils/authorization", () => ({ useAuthorization: () => ({ can: () => false }) }));
globalThis.route = (name) => `/${name}`;

const campaigns = { data: [{ id: 1, name: "Tagih", type: "due_date_reminder", status: "processed", logs: [], logs_count: 0 }], last_page: 1 };

const readsIndonesian = (page) => {
    render(page);

    expect(screen.getByRole("cell", { name: "Selesai" })).toBeInTheDocument();
    expect(screen.getByRole("row", { name: /Pengingat Jatuh Tempo/ })).toBeInTheDocument();
    for (const name of ["Siaran Promo", "Kirim Invoice", "Pengingat Jatuh Tempo", "Pengingat Beli Lagi", "Draft", "Siap Dikirim", "Selesai", "Dibatalkan"]) {
        expect(screen.getByRole("option", { name })).toBeInTheDocument();
    }
};

describe("CRM type and status in Indonesian, in the rows and in the filters", () => {
    it("campaign list", () => readsIndonesian(<Campaigns campaigns={campaigns} filters={{}} />));
    it("reminders", () => readsIndonesian(<Reminders campaigns={campaigns} filters={{}} />));
});
