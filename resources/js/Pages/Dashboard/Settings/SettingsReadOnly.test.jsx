import { beforeEach, describe, expect, it, vi } from "vitest";
import { render, screen } from "@testing-library/react";
import Loyalty from "./Loyalty";
import Printer from "./Printer";
import Store from "./Store";
import Target from "./Target";

let permissions = {};
vi.mock("@inertiajs/react", () => ({
    usePage: () => ({ props: { auth: { permissions } } }),
    useForm: (data) => ({ data, setData: vi.fn(), post: vi.fn(), reset: vi.fn(), processing: false, errors: {} }),
    Head: () => null,
}));
vi.mock("@/Layouts/DashboardLayout", () => ({ default: ({ children }) => children }));

const pages = [
    ["Store", () => <Store settings={{}} />],
    ["Target", () => <Target settings={{}} />],
    ["Printer", () => <Printer settings={{}} />],
    ["Loyalty", () => <Loyalty settings={{ tiers: [] }} />],
];

// #650: without settings-manage a settings page is read-only and has no save button.
describe.each(pages)("%s settings", (name, page) => {
    beforeEach(() => {
        permissions = {};
    });

    it("has no save button and disabled fields without settings-manage", () => {
        const { container } = render(page());

        expect(container.querySelector('button[type="submit"]')).toBeNull();
        expect(container.querySelector("fieldset")).toBeDisabled();
    });

    it("offers the save with settings-manage", () => {
        permissions = { "settings-manage": true };
        const { container } = render(page());

        expect(container.querySelector('button[type="submit"]')).toBeEnabled();
        expect(container.querySelector("fieldset")).toBeEnabled();
    });
});

// #660: Dashboard/Button renders only its icon and label props, so text passed as children never showed.
describe("Target save button", () => {
    it("is named Simpan Target", () => {
        permissions = { "settings-manage": true };
        render(<Target settings={{}} />);

        expect(screen.getByRole("button", { name: "Simpan Target" })).toBeInTheDocument();
    });
});
