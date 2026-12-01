import { describe, it, expect, vi, beforeEach } from "vitest";
import { fireEvent, render, screen, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { router } from "@inertiajs/react";
import Index from "./Index";

const form = vi.hoisted(() => ({ sent: [], errors: {}, processing: false }));

vi.mock("@inertiajs/react", async () => {
    const { useState } = await import("react");

    return {
        Head: () => null,
        router: { get: vi.fn() },
        usePage: () => ({ props: { flash: {} } }),
        useForm: (initial) => {
            const [data, set] = useState(initial);

            return {
                data,
                setData: (key, value) => set((old) => ({ ...old, [key]: value })),
                post: (url) => form.sent.push({ url, data }),
                reset: () => set(initial),
                clearErrors: () => {},
                processing: form.processing,
                errors: form.errors,
            };
        },
    };
});
vi.mock("react-i18next", () => ({
    useTranslation: () => ({ t: (key, values) => [key, ...Object.values(values ?? {})].join(" "), i18n: { language: "id" } }),
}));
vi.mock("@/Layouts/DashboardLayout", () => ({ default: ({ children }) => children }));
vi.mock("@/Components/Dashboard/Pagination", () => ({ default: () => null }));
vi.mock("@/Components/Dashboard/Skeleton", () => ({ SkeletonTable: () => null }));
vi.mock("@/Components/Dashboard/Modal", () => ({
    default: ({ show, title, children }) => (show ? <div role="dialog" aria-label={title}>{children}</div> : null),
}));

const row = (extra = {}) => ({
    id: 1, name: "Sewa", outlet: "Outlet Pusat", monthly_amount: 3100000, start_month: "2027-03", end_month: null,
    status: "active", ...extra,
});

const mount = (costs = [row()]) =>
    render(
        <Index
            costs={{ data: costs, links: [] }}
            filters={{ outlet_id: null, status: null }}
            outlets={[{ id: 4, code: "A", name: "Outlet Pusat" }]}
            minStartMonth="2027-02"
        />,
    );

const openForm = async () => {
    await userEvent.click(screen.getByRole("button", { name: "fixedCosts.add" }));

    return screen.getByRole("dialog", { name: "fixedCosts.add" });
};

beforeEach(() => {
    vi.clearAllMocks();
    Object.assign(form, { sent: [], errors: {}, processing: false });
    globalThis.route = (name) => `/route/${name}`;
});

describe("FixedCosts Index", () => {
    it("lists a cost with its outlet, monthly amount, months and status", () => {
        mount([row(), row({ id: 2, name: "Listrik", end_month: "2027-04", status: "ended" })]);

        const [open, closed] = screen.getAllByRole("listitem");
        expect(open).toHaveTextContent("Sewa");
        expect(open).toHaveTextContent("Outlet Pusat");
        expect(open).toHaveTextContent(/fixedCosts\.perMonth Rp\s3\.100\.000/);
        expect(open).toHaveTextContent("fixedCosts.periodOpen Maret 2027");
        expect(open).toHaveTextContent("fixedCosts.statuses.active");
        expect(closed).toHaveTextContent("fixedCosts.period Maret 2027 April 2027");
        expect(closed).toHaveTextContent("fixedCosts.statuses.ended");
    });

    it("says there is none yet", () => {
        mount([]);

        expect(screen.getByText("fixedCosts.empty")).toBeInTheDocument();
    });

    it("sends the form, with the start month limited to last month", async () => {
        mount([]);
        const dialog = await openForm();
        const field = (name) => within(dialog).getByLabelText(name);

        expect(field("fixedCosts.startMonth")).toHaveAttribute("min", "2027-02");
        await userEvent.type(field("fixedCosts.name"), "Sewa");
        await userEvent.selectOptions(field("fixedCosts.outlet"), "4");
        await userEvent.type(field("fixedCosts.amount"), "3100000");
        fireEvent.change(field("fixedCosts.startMonth"), { target: { value: "2027-03" } });
        await userEvent.click(within(dialog).getByRole("button", { name: "common.buttons.save" }));

        expect(form.sent).toEqual([{
            url: "/route/fixed-costs.store",
            data: { outlet_id: "4", name: "Sewa", monthly_amount: "3100000", start_month: "2027-03", end_month: "" },
        }]);
    });

    it("shows the server messages and blocks a second save while sending", async () => {
        Object.assign(form, {
            processing: true,
            errors: { outlet_id: "pilih outlet", name: "nama wajib", monthly_amount: "nominal salah", start_month: "bulan salah", end_month: "akhir salah" },
        });
        mount([]);
        const dialog = await openForm();

        Object.values(form.errors).forEach((message) => expect(within(dialog).getByText(message)).toBeInTheDocument());
        expect(within(dialog).getByRole("button", { name: "common.buttons.save" })).toBeDisabled();
    });

    it("filters by status", async () => {
        mount();

        await userEvent.selectOptions(screen.getByLabelText("fixedCosts.status"), "ended");

        expect(router.get).toHaveBeenCalledWith(
            "/route/fixed-costs.index",
            { outlet_id: null, status: "ended" },
            expect.objectContaining({ preserveState: true }),
        );
    });
});
