import { describe, it, expect, vi, beforeEach } from "vitest";
import { fireEvent, render, screen, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { router } from "@inertiajs/react";
import Entries from "./Entries";

const form = vi.hoisted(() => ({ sent: [], errors: {} }));

vi.mock("@inertiajs/react", async () => {
    const { useState } = await import("react");

    return {
        Head: () => null,
        router: { get: vi.fn() },
        usePage: () => ({ props: { flash: {} } }),
        useForm: (initial) => {
            const [data, set] = useState(initial);
            const send = (method) => (url) => form.sent.push({ method, url, data });

            return {
                data,
                setData: (key, value) => set((old) => ({ ...old, [key]: value })),
                put: send("put"),
                post: send("post"),
                processing: false,
                errors: form.errors,
            };
        },
    };
});
vi.mock("react-i18next", () => ({
    useTranslation: () => ({ t: (key, values) => [key, ...Object.values(values ?? {})].join(" ") }),
}));
vi.mock("@/Layouts/DashboardLayout", () => ({ default: ({ children }) => children }));
vi.mock("@/Components/Dashboard/Modal", () => ({
    default: ({ show, title, children }) => (show ? <div role="dialog" aria-label={title}>{children}</div> : null),
}));

const entry = (extra) => ({
    id: 5, user_id: 7, name: "Ann", date: "2027-03-14", in: "08:00", out: null, in_at: "2027-03-14T08:00", out_at: null,
    minutes: null, status: "missed", corrected: false, added: false, reason: null, ...extra,
});
const mount = (props = {}) =>
    render(
        <Entries
            outlet={{ id: 1, name: "Outlet A" }}
            filters={{ from: "2027-03-15", to: "2027-03-21", user_id: null, status: null }}
            staff={[{ id: 7, name: "Ann" }]}
            entries={[
                entry(),
                entry({ id: 6, status: "done", out: "16:00", out_at: "2027-03-14T16:00", minutes: 480, corrected: true, reason: "Forgot" }),
                entry({ id: 8, status: "voided", added: true, reason: "Wrong" }),
            ]}
            {...props}
        />,
    );

describe("Entries", () => {
    beforeEach(() => {
        form.sent = [];
        form.errors = {};
        router.get.mockClear();
        globalThis.route = (name, id) => `/${name}${id ? `/${id}` : ""}`;
    });

    it("lists the entries with their status, marks and reason, and no control on a voided one", () => {
        mount();
        // The status filter lists the same words as options, so read the table only.
        const table = within(screen.getByRole("table"));

        expect(table.getByText("attendance.status.missed")).toBeInTheDocument();
        expect(table.getByText("attendance.duration 8 0")).toBeInTheDocument();
        expect(table.getByText("attendance.tags.corrected")).toBeInTheDocument();
        expect(table.getByText("attendance.tags.added")).toBeInTheDocument();
        expect(table.getByText("Forgot")).toBeInTheDocument();
        // Two entries can still change; the voided one is final.
        expect(screen.getAllByRole("button", { name: "common.buttons.edit" })).toHaveLength(2);
        expect(screen.getAllByRole("button", { name: "attendance.entries.void" })).toHaveLength(2);
    });

    it("says when the period has no entry", () => {
        mount({ entries: [] });

        expect(screen.getByText("attendance.entries.empty")).toBeInTheDocument();
    });

    it("keeps the other filters when one changes, and drops an emptied one", async () => {
        mount({ filters: { from: "2027-03-15", to: "2027-03-21", user_id: 7, status: null } });

        await userEvent.selectOptions(screen.getByLabelText("attendance.entries.status"), "missed");
        await userEvent.selectOptions(screen.getByLabelText("attendance.entries.staff"), "");

        expect(router.get.mock.calls.map(([, query]) => query)).toEqual([
            { from: "2027-03-15", to: "2027-03-21", user_id: 7, status: "missed" },
            { from: "2027-03-15", to: "2027-03-21" },
        ]);
    });

    it("sends a correction of the entry's own times with a reason", async () => {
        mount();

        await userEvent.click(screen.getAllByRole("button", { name: "common.buttons.edit" })[0]);
        const dialog = screen.getByRole("dialog");
        expect(within(dialog).getByLabelText("attendance.entries.in")).toHaveValue("2027-03-14T08:00");
        fireEvent.change(within(dialog).getByLabelText("attendance.entries.out"), { target: { value: "2027-03-14T17:00" } });
        fireEvent.change(within(dialog).getByLabelText("attendance.entries.reason"), { target: { value: "Forgot to clock out" } });
        await userEvent.click(within(dialog).getByRole("button", { name: "common.buttons.save" }));

        expect(form.sent).toEqual([
            {
                method: "put",
                url: "/attendance.entries.update/5",
                data: { user_id: 7, clock_in_at: "2027-03-14T08:00", clock_out_at: "2027-03-14T17:00", reason: "Forgot to clock out" },
            },
        ]);
    });

    it("adds an entry for a chosen staff member", async () => {
        mount();

        await userEvent.click(screen.getByRole("button", { name: "attendance.entries.add" }));
        const dialog = screen.getByRole("dialog");
        await userEvent.selectOptions(within(dialog).getByLabelText("attendance.entries.staff"), "7");
        fireEvent.change(within(dialog).getByLabelText("attendance.entries.in"), { target: { value: "2027-03-13T08:00" } });
        fireEvent.change(within(dialog).getByLabelText("attendance.entries.reason"), { target: { value: "Never clocked in" } });
        await userEvent.click(within(dialog).getByRole("button", { name: "common.buttons.save" }));

        expect(form.sent).toEqual([
            {
                method: "post",
                url: "/attendance.entries.store",
                data: { user_id: "7", clock_in_at: "2027-03-13T08:00", clock_out_at: "", reason: "Never clocked in" },
            },
        ]);
    });

    it("voids an entry with a reason", async () => {
        mount();

        await userEvent.click(screen.getAllByRole("button", { name: "attendance.entries.void" })[0]);
        const dialog = screen.getByRole("dialog");
        fireEvent.change(within(dialog).getByLabelText("attendance.entries.reason"), { target: { value: "Wrong entry" } });
        await userEvent.click(within(dialog).getByRole("button", { name: "attendance.entries.void" }));

        expect(form.sent).toEqual([{ method: "post", url: "/attendance.entries.void/5", data: { reason: "Wrong entry" } }]);
    });

    it("shows the server's refusals in the form", async () => {
        form.errors = {
            clock_in_at: "These times overlap another entry of Ann on 2027-03-14.",
            reason: "A reason of 3 to 200 characters is required.",
        };
        mount();

        await userEvent.click(screen.getAllByRole("button", { name: "common.buttons.edit" })[0]);
        const dialog = screen.getByRole("dialog");

        expect(within(dialog).getByRole("alert")).toHaveTextContent("These times overlap another entry of Ann on 2027-03-14.");
        expect(within(dialog).getByText("A reason of 3 to 200 characters is required.")).toBeInTheDocument();
    });
});
