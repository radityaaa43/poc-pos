import { describe, it, expect, vi, beforeEach } from "vitest";
import { fireEvent, render, screen, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { router } from "@inertiajs/react";
import Roster from "./Roster";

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
                delete: send("delete"),
                processing: false,
                errors: form.errors,
            };
        },
    };
});
vi.mock("react-i18next", () => ({
    useTranslation: () => ({ t: (key, values) => [key, ...Object.values(values ?? {})].join(" "), i18n: { language: "id" } }),
}));
vi.mock("@/Layouts/DashboardLayout", () => ({ default: ({ children }) => children }));
vi.mock("@/Components/Dashboard/Modal", () => ({
    default: ({ show, title, children }) => (show ? <div role="dialog" aria-label={title}>{children}</div> : null),
}));

const DAYS = ["2027-03-15", "2027-03-16", "2027-03-17", "2027-03-18", "2027-03-19", "2027-03-20", "2027-03-21"];

const mount = (props = {}) =>
    render(
        <Roster
            outlet={{ id: 1, name: "Outlet A" }}
            week="2027-03-15"
            days={DAYS}
            today="2027-03-16"
            canEdit
            rows={[
                {
                    user_id: 7,
                    name: "Ann",
                    cells: {
                        "2027-03-15": { start: "08:00", end: "16:00", next_day: false },
                        "2027-03-17": { start: "22:00", end: "06:00", next_day: true },
                    },
                },
            ]}
            {...props}
        />,
    );

describe("Roster", () => {
    beforeEach(() => {
        form.sent = [];
        form.errors = {};
        router.get.mockClear();
    });

    it("shows a night shift with (+1) and an empty day as a dash", () => {
        mount();

        expect(screen.getByRole("button", { name: "22:00–06:00 attendanceRoster.nextDay" })).toBeInTheDocument();
        expect(screen.getAllByText("-")).toHaveLength(5);
    });

    it("opens a form only on today or a later day", async () => {
        mount();

        // 15 March is past: plain text, no button.
        expect(screen.queryByRole("button", { name: "08:00–16:00" })).not.toBeInTheDocument();
        expect(screen.getByText("08:00–16:00")).toBeInTheDocument();

        await userEvent.click(screen.getByRole("button", { name: "22:00–06:00 attendanceRoster.nextDay" }));
        const dialog = screen.getByRole("dialog");
        expect(within(dialog).getByLabelText("attendanceRoster.startsAt")).toHaveValue("22:00");
        expect(within(dialog).getByRole("button", { name: "common.buttons.delete" })).toBeInTheDocument();
    });

    it("sends the cell to save and to clear", async () => {
        mount();

        await userEvent.click(screen.getAllByRole("button", { name: "-" })[0]);
        const dialog = screen.getByRole("dialog");
        // An empty cell has nothing to clear.
        expect(within(dialog).queryByRole("button", { name: "common.buttons.delete" })).not.toBeInTheDocument();
        fireEvent.change(within(dialog).getByLabelText("attendanceRoster.startsAt"), { target: { value: "09:00" } });
        fireEvent.change(within(dialog).getByLabelText("attendanceRoster.endsAt"), { target: { value: "17:00" } });
        await userEvent.click(within(dialog).getByRole("button", { name: "common.buttons.save" }));

        expect(form.sent).toEqual([
            { method: "put", url: "/attendance.roster.save", data: { user_id: 7, work_date: "2027-03-16", start: "09:00", end: "17:00" } },
        ]);
    });

    it("clears a scheduled day", async () => {
        mount();

        await userEvent.click(screen.getByRole("button", { name: "22:00–06:00 attendanceRoster.nextDay" }));
        await userEvent.click(within(screen.getByRole("dialog")).getByRole("button", { name: "common.buttons.delete" }));

        expect(form.sent.map(({ method, url }) => [method, url])).toEqual([["delete", "/attendance.roster.clear"]]);
    });

    it("has no control for someone who may not edit", () => {
        mount({ canEdit: false });

        expect(screen.getAllByRole("button")).toHaveLength(2); // the two week arrows
        expect(screen.queryByRole("button", { name: "22:00–06:00 attendanceRoster.nextDay" })).not.toBeInTheDocument();
        expect(screen.queryByRole("button", { name: "-" })).not.toBeInTheDocument();
        expect(screen.getByText("22:00–06:00 attendanceRoster.nextDay")).toBeInTheDocument();
    });

    it("shows the server's refusal in the form", async () => {
        form.errors = { end: "The end time must differ from the start time." };
        mount();

        await userEvent.click(screen.getAllByRole("button", { name: "-" })[0]);

        expect(within(screen.getByRole("dialog")).getByText("The end time must differ from the start time.")).toBeInTheDocument();
    });

    it("moves a week with the arrows and says when there is no staff", async () => {
        mount({ rows: [] });

        expect(screen.getByText("attendanceRoster.empty")).toBeInTheDocument();
        await userEvent.click(screen.getByRole("button", { name: "attendanceRoster.nextWeek" }));
        await userEvent.click(screen.getByRole("button", { name: "attendanceRoster.previousWeek" }));

        expect(router.get.mock.calls.map(([, query]) => query.week)).toEqual(["2027-03-22", "2027-03-08"]);
    });
});
