import { act, fireEvent, render, screen } from "@testing-library/react";
import { afterAll, describe, expect, it, vi } from "vitest";
import i18n from "@/i18n";
import Notification from "./Notification";

// Stable references, as Inertia gives: Notification re-syncs whenever these arrays change.
const props = vi.hoisted(() => ({
    receivableNotifications: [
        { id: 1, title: "Piutang: RCV-YESTERDAY", subtitle: "Sisa 1.000", due_days: -1 },
        { id: 2, title: "Piutang: RCV-TODAY", subtitle: "Sisa 2.000", due_days: 0 },
    ],
    payableNotifications: [{ id: 3, title: "Hutang: PAY-TOMORROW", subtitle: "Sisa 3.000", due_days: 1 }],
}));
const lists = vi.hoisted(() => ({ lowStockNotifications: [], expiringBatchNotifications: [] }));
vi.mock("@inertiajs/react", () => ({ usePage: () => ({ props: { ...lists, ...props } }), router: { post: vi.fn() } }));

describe("bell due dates", () => {
    afterAll(() => i18n.changeLanguage("id"));

    it.each([
        ["id", "Lewat jatuh tempo 1 hari", "Jatuh tempo hari ini", "Jatuh tempo 1 hari lagi"],
        ["en", "1 day overdue", "Due today", "Due in 1 day"],
    ])("counts whole days for yesterday, today and tomorrow (%s)", async (language, yesterday, today, tomorrow) => {
        await i18n.changeLanguage(language);
        render(<Notification />);
        fireEvent.click(screen.getByRole("button", { name: i18n.t("notifications.bell", { count: 3 }) }));

        expect(screen.getByText(`Sisa 1.000 • ${yesterday}`)).toBeInTheDocument();
        expect(screen.getByText(`Sisa 2.000 • ${today}`)).toBeInTheDocument();
        expect(screen.getByText(`Sisa 3.000 • ${tomorrow}`)).toBeInTheDocument();
    });

    it("re-words the open list when the language changes, with the same props", async () => {
        await i18n.changeLanguage("id");
        render(<Notification />);
        fireEvent.click(screen.getByRole("button", { name: i18n.t("notifications.bell", { count: 3 }) }));
        expect(screen.getByText("Sisa 2.000 • Jatuh tempo hari ini")).toBeInTheDocument();

        await act(() => i18n.changeLanguage("en"));

        expect(screen.getByText("Sisa 2.000 • Due today")).toBeInTheDocument();
    });

    it.each([
        ["id", "Lewat jatuh tempo 5 hari", "Jatuh tempo 3 hari lagi"],
        ["en", "5 days overdue", "Due in 3 days"],
    ])("uses the plural for more than one day (%s)", async (language, late, ahead) => {
        await i18n.changeLanguage(language);
        expect(i18n.t("notifications.overdueBy", { count: 5 })).toBe(late);
        expect(i18n.t("notifications.dueIn", { count: 3 })).toBe(ahead);
    });
});
