import { render, screen } from "@testing-library/react";
import { afterAll, describe, expect, it, vi } from "vitest";
import i18n from "@/i18n";
import Search from "@/Components/Dashboard/Search";
import AuditLogs from "./AuditLogs/Index";
import PricingRules from "./PricingRules/Index";
import StockMutations from "./StockMutations/Index";

vi.mock("@/Layouts/DashboardLayout", () => ({ default: ({ children }) => children }));
vi.mock("@inertiajs/react", () => ({
    Head: () => null,
    Link: ({ children }) => <a href="/">{children}</a>,
    router: { get: vi.fn(), delete: vi.fn() },
    useForm: (data) => ({ data, setData: vi.fn(), get: vi.fn() }),
    usePage: () => ({ props: { auth: { permissions: {} } } }),
}));

const list = { data: [], links: [], current_page: 1, last_page: 1, per_page: 10, total: 0 };

const pages = {
    "audit log": {
        element: <AuditLogs auditLogs={list} filters={{}} />,
        select: { id: ["Aktor", "Modul", "Event"], en: ["Actor", "Module", "Event"] },
        date: { id: ["Dari tanggal", "Sampai tanggal"], en: ["From date", "To date"] },
        search: { id: "Cari target atau deskripsi", en: "Search target or description" },
    },
    "stock mutations": {
        element: <StockMutations stockMutations={list} products={[]} filters={{}} />,
        select: { id: ["Produk", "Tipe mutasi", "Gudang"], en: ["Product", "Mutation type", "Warehouse"] },
        date: { id: ["Dari tanggal", "Sampai tanggal"], en: ["From date", "To date"] },
    },
    "pricing rules": {
        element: <PricingRules rules={list} filters={{}} />,
        select: { id: ["Status", "Target", "Jenis rule"], en: ["Status", "Target", "Rule type"] },
        search: { id: "Cari nama rule", en: "Search rule name" },
    },
};

describe.each(["id", "en"])("filter names (%s)", (language) => {
    afterAll(() => i18n.changeLanguage("id"));

    it.each(Object.keys(pages))("names every filter on the %s list", async (name) => {
        await i18n.changeLanguage(language);
        const { element, select, date = {}, search = {} } = pages[name];
        const { container } = render(element);

        for (const label of select[language]) screen.getByRole("combobox", { name: label });
        for (const label of date[language] ?? []) expect(screen.getByLabelText(label)).toHaveAttribute("type", "date");
        if (search[language]) screen.getByRole("textbox", { name: search[language] });

        // No filter is left without a name. The per-page select of the pagination has its own.
        const unnamed = [...container.querySelectorAll("input, select")].filter((field) => !field.getAttribute("aria-label"));
        expect(unnamed).toEqual([]);
    });

    it("names the shared search field after its placeholder, or a default", async () => {
        await i18n.changeLanguage(language);
        render(
            <>
                <Search url="/a" placeholder="Cari pengguna..." />
                <Search url="/b" />
            </>,
        );

        screen.getByRole("textbox", { name: "Cari pengguna..." });
        screen.getByRole("textbox", { name: language === "id" ? "Cari" : "Search" });
    });
});
