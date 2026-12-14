import { describe, it, expect, vi, beforeEach, afterEach } from "vitest";
import { act, fireEvent, render, screen } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { router } from "@inertiajs/react";
import Index from "./Index";

const auth = vi.hoisted(() => ({ permissions: [] }));

// useForm stays real: only the request itself is stubbed (it calls router.post).
vi.mock("@inertiajs/react", async (importOriginal) => ({
    ...(await importOriginal()),
    Head: () => null,
    usePage: () => ({ props: { flash: {} } }),
}));
vi.mock("react-i18next", () => ({
    useTranslation: () => ({ t: (key, values) => [key, ...Object.values(values ?? {})].join(" "), i18n: { language: "id" } }),
}));
vi.mock("@/Layouts/DashboardLayout", () => ({ default: ({ children }) => children }));
vi.mock("@/Utils/authorization", () => ({ useAuthorization: () => ({ can: (name) => auth.permissions.includes(name) }) }));

const row = (extra = {}) => ({
    id: 1, expense_date: "2026-11-30", category: "fuel", amount: 150000, note: "Gas 3 kg", status: "recorded",
    created_at: "2026-11-30T03:00:00Z", creator: { name: "Sari" }, voider: null, voided_on: null, void_reason: null, ...extra,
});

const mount = ({ rows = [row()], ...props } = {}) =>
    render(
        <Index
            expenses={{ data: rows, links: [] }}
            total={150000}
            outlets={[{ id: 3, name: "Outlet A" }, { id: 4, name: "Outlet B" }]}
            outletId={3}
            month="2026-11"
            filters={{ category: null, status: null }}
            categories={["utilities", "fuel"]}
            today="2026-11-30"
            minDate="2026-10-01"
            {...props}
        />,
    );

const submitButton = () => screen.getByRole("button", { name: "expenses.submit" });

beforeEach(() => {
    auth.permissions = ["expenses-record"];
    vi.spyOn(router, "get").mockImplementation(() => {});
    vi.spyOn(router, "post").mockImplementation((url, data, options) => options.onStart({}));
});
afterEach(() => vi.restoreAllMocks());

describe("Expenses Index", () => {
    // REQ-013 AC-03.
    it("disables the button while saving and keeps the key on an error, makes a new key after success", async () => {
        mount();
        await userEvent.selectOptions(document.getElementById("expense_category"), "fuel");
        await userEvent.type(screen.getByLabelText("expenses.amount"), "50000");
        const finish = (callback, value) =>
            act(async () => {
                const options = router.post.mock.lastCall[2];
                await options[callback](value);
                options.onFinish({});
            });

        await userEvent.click(submitButton());

        expect(submitButton()).toBeDisabled();
        expect(submitButton()).toHaveAttribute("aria-busy", "true");
        const [url, sent] = router.post.mock.lastCall;
        expect(url).toBe("/expenses.store");
        expect(sent).toMatchObject({ outlet_id: 3, expense_date: "2026-11-30", category: "fuel", amount: "50000" });
        expect(sent.client_key).toMatch(/^[0-9a-f-]{36}$/);

        await finish("onError", { amount: "Jumlah salah" });

        expect(screen.getByRole("alert")).toHaveTextContent("Jumlah salah");
        expect(submitButton()).toBeEnabled();
        await userEvent.click(submitButton());
        expect(router.post.mock.lastCall[1].client_key).toBe(sent.client_key);

        // A redirect that only flashes an error saved nothing: same record, same key.
        await finish("onSuccess", { props: { flash: { error: "Ditolak" } } });
        await userEvent.click(submitButton());
        expect(router.post.mock.lastCall[1]).toMatchObject({ client_key: sent.client_key, amount: "50000" });

        await finish("onSuccess", { props: { flash: { success: "Biaya harian dicatat." } } });

        expect(screen.getByLabelText("expenses.amount")).toHaveValue(null);
        await userEvent.click(submitButton());
        expect(router.post.mock.lastCall[1].client_key).toMatch(/^[0-9a-f-]{36}$/);
        expect(router.post.mock.lastCall[1].client_key).not.toBe(sent.client_key);
    });

    it("shows the total and the list but no form without expenses-record", () => {
        auth.permissions = ["expenses-void"];

        mount();

        expect(screen.getByRole("definition")).toHaveTextContent(/Rp\s150\.000/);
        expect(screen.getByRole("listitem")).toHaveTextContent("expenses.statuses.recorded");
        expect(screen.getByRole("listitem")).toHaveTextContent("expenses.recordedBy Sari");
        expect(screen.queryByRole("button", { name: "expenses.submit" })).not.toBeInTheDocument();
        expect(screen.queryByText("expenses.notice")).not.toBeInTheDocument();
    });

    it("says who cancelled a voided row, when and why", () => {
        mount({ rows: [row({ status: "voided", voided_on: "2026-11-30", voider: { name: "Budi" }, void_reason: "Salah input" })] });

        expect(screen.getByRole("listitem")).toHaveTextContent("expenses.statuses.voided");
        expect(screen.getByText(/expenses\.voidedBy 30 Nov 2026 Budi Salah input/)).toBeInTheDocument();
    });

    it("asks the server for the chosen outlet, month, category and status", async () => {
        mount({ filters: { category: "fuel", status: null } });
        const asked = (changes) =>
            expect(router.get).toHaveBeenLastCalledWith(
                "/expenses.index",
                { outlet_id: 3, month: "2026-11", category: "fuel", status: null, ...changes },
                expect.objectContaining({ preserveState: true, replace: true }),
            );

        await userEvent.selectOptions(screen.getByLabelText("expenses.outlet"), "4");
        asked({ outlet_id: "4" });
        await userEvent.selectOptions(screen.getByLabelText("expenses.status"), "voided");
        asked({ status: "voided" });
        await userEvent.selectOptions(document.getElementById("category"), "utilities");
        asked({ category: "utilities" });
        fireEvent.change(screen.getByLabelText("expenses.month"), { target: { value: "2026-10" } });
        asked({ month: "2026-10" });
    });

    it("shows a skeleton and blocks saving while the list reloads", async () => {
        router.get.mockImplementation((url, data, options) => options.onStart({}));
        mount();

        await userEvent.selectOptions(screen.getByLabelText("expenses.status"), "voided");

        expect(screen.queryByRole("listitem")).not.toBeInTheDocument();
        expect(submitButton()).toBeDisabled();
        act(() => router.get.mock.lastCall[2].onFinish({}));
        expect(screen.getByRole("listitem")).toBeInTheDocument();
        expect(submitButton()).toBeEnabled();
    });

    // REQ-013 AC-04, AC-05, AC-08.
    it("voids a recorded row only with a reason and shows a refusal in the modal", async () => {
        auth.permissions = ["expenses-void"];
        mount();
        await userEvent.click(screen.getByRole("button", { name: "expenses.void" }));
        const save = () => screen.getByRole("button", { name: "expenses.voidConfirm" });

        expect(save()).toBeDisabled();
        await userEvent.type(screen.getByLabelText("expenses.reason"), "   ");
        expect(save()).toBeDisabled();
        await userEvent.type(screen.getByLabelText("expenses.reason"), "Salah input");
        await userEvent.click(save());

        const [url, sent, options] = router.post.mock.lastCall;
        expect(url).toBe("/expenses.void");
        expect(sent).toEqual({ reason: "   Salah input" });
        expect(save()).toBeDisabled();

        await act(async () => {
            await options.onError({ expense: "Sudah dibatalkan oleh Budi." });
            options.onFinish({});
        });

        expect(screen.getByRole("alert")).toHaveTextContent("Sudah dibatalkan oleh Budi.");
        expect(screen.getByLabelText("expenses.reason")).toHaveAccessibleDescription("Sudah dibatalkan oleh Budi.");
        await act(async () => {
            await userEvent.click(save());
            await router.post.mock.lastCall[2].onSuccess({ props: { flash: {} } });
        });
        expect(screen.queryByRole("dialog")).not.toBeInTheDocument();
    });

    it("offers no void without expenses-void or on a voided row", () => {
        mount();
        expect(screen.queryByRole("button", { name: "expenses.void" })).not.toBeInTheDocument();

        auth.permissions = ["expenses-void"];
        mount({ rows: [row({ status: "voided", voided_on: "2026-11-30", voider: { name: "Budi" }, void_reason: "x" })] });
        expect(screen.queryByRole("button", { name: "expenses.void" })).not.toBeInTheDocument();
    });

    it("says the month is empty", () => {
        mount({ rows: [] });

        expect(screen.getByText("expenses.empty")).toBeInTheDocument();
    });

    it("shows only the no-outlet message to a user without an outlet", () => {
        mount({ rows: [], outlets: [], outletId: null, total: 0 });

        expect(screen.getByText("expenses.noOutlet")).toBeInTheDocument();
        expect(screen.queryByRole("button", { name: "expenses.submit" })).not.toBeInTheDocument();
        expect(screen.queryByRole("combobox")).not.toBeInTheDocument();
        expect(screen.queryByText("expenses.empty")).not.toBeInTheDocument();
    });
});
