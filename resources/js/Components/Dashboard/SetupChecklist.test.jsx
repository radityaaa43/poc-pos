import { describe, it, expect, vi } from "vitest";
import { render, screen } from "@testing-library/react";
import SetupChecklist from "./SetupChecklist";

// `route` is read when the module loads, so it must exist before the import runs.
vi.hoisted(() => {
    globalThis.route = (name) => `/${name}`;
});
vi.mock("@inertiajs/react", () => ({
    Link: ({ href, children }) => <a href={href}>{children}</a>,
}));
vi.mock("react-i18next", () => ({ useTranslation: () => ({ t: (key) => key }) }));

let granted = [];
vi.mock("@/Utils/authorization", () => ({
    useAuthorization: () => ({ can: (permission) => granted.includes(permission) }),
}));

describe("SetupChecklist", () => {
    // #766: a step links to a page, so a role refused that page must not see the step.
    it("lists only the steps whose page the user may open", () => {
        granted = ["dashboard-access", "customers-access", "transactions-access"];
        render(<SetupChecklist checklist={{}} />);

        const hrefs = screen.getAllByRole("link").map((link) => link.getAttribute("href"));
        expect(hrefs).toEqual(["/settings.store", "/customers.index", "/transactions.index"]);
    });

    it("shows every step to a user who may open every page", () => {
        granted = ["dashboard-access", "categories-access", "products-access", "customers-access", "transactions-access"];
        render(<SetupChecklist checklist={{}} />);

        expect(screen.getAllByRole("link")).toHaveLength(5);
    });
});
