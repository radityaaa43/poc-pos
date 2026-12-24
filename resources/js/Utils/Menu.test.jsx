import { readFileSync } from "node:fs";
import { join } from "node:path";
import { renderHook } from "@testing-library/react";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { usePage } from "@inertiajs/react";
import Menu, { currentEntry } from "./Menu";

vi.mock("@inertiajs/react", () => ({ usePage: vi.fn() }));
vi.mock("react-i18next", () => ({ useTranslation: () => ({ t: (k) => k }) }));

function renderMenu({ url = "/dashboard", auth }) {
    usePage.mockReturnValue({ url, props: { auth } });
    return renderHook(() => Menu()).result.current;
}

// Every item: top-level details plus subdetails of parents such as "users".
function allItems(sections) {
    return sections.flatMap((s) =>
        s.details.flatMap((d) => [d, ...(d.subdetails ?? [])]),
    );
}

const leaves = (sections) => allItems(sections).filter((i) => i.href);

describe("sidebar Menu", () => {
    beforeEach(() => vi.clearAllMocks());

    it("grants every item to a super admin", () => {
        const items = allItems(renderMenu({ auth: { super: true } }));

        expect(items.length).toBeGreaterThan(0);
        expect(items.every((i) => i.permissions === true)).toBe(true);
    });

    it("grants only the item matching the user's permission", () => {
        const granted = allItems(
            renderMenu({
                auth: { super: false, permissions: { "categories-access": true } },
            }),
        ).filter((i) => i.permissions === true);

        expect(granted).toHaveLength(1);
        expect(granted[0].href).toBe("/categories.index");
    });

    it("shows the credit approval item to either permission alone", () => {
        // TC-10 (#349): the queue is open to discounts-approve or customers-credit-approve; the menu must match.
        const hrefs = (permission) =>
            leaves(
                renderMenu({ auth: { super: false, permissions: { [permission]: true } } }),
            )
                .filter((i) => i.permissions === true)
                .map((i) => i.href);

        expect(hrefs("discounts-approve")).toContain("/discount-approvals.pending");
        expect(hrefs("customers-credit-approve")).toContain("/discount-approvals.pending");
    });

    it("shows fixed costs only to the permission that manages them", () => {
        // REQ-013 AC-16 (#687).
        const hrefs = (permission) =>
            leaves(renderMenu({ auth: { super: false, permissions: { [permission]: true } } }))
                .filter((i) => i.permissions === true)
                .map((i) => i.href);

        expect(hrefs("fixed-costs-manage")).toEqual(["/fixed-costs.index"]);
        expect(hrefs("profits-access")).not.toContain("/fixed-costs.index");
    });

    it.each([
        [["attendance-roster-manage"], 1],
        [["attendance-clock"], 1],
        [["attendance-manage"], 0],
    ])("shows the work schedule for %j: %i entry", (perms, count) => {
        // REQ-015 AC-09, AC-13 (#716): the manager and the staff member who clocks in both open it.
        const granted = leaves(
            renderMenu({ auth: { super: false, permissions: Object.fromEntries(perms.map((p) => [p, true])) } }),
        ).filter((i) => i.href === "/attendance.roster.index" && i.permissions === true);

        expect(granted).toHaveLength(count);
    });

    it.each([
        [["attendance-manage"], 1],
        [["attendance-roster-manage"], 0],
        [["attendance-clock"], 0],
    ])("shows the attendance entries for %j: %i entry", (perms, count) => {
        // REQ-015 AC-21 (#717): only the permission that corrects entries sees the menu.
        const granted = leaves(
            renderMenu({ auth: { super: false, permissions: Object.fromEntries(perms.map((p) => [p, true])) } }),
        ).filter((i) => i.href === "/attendance.entries.index" && i.permissions === true);

        expect(granted).toHaveLength(count);
    });

    it.each([
        [["attendance-manage"], 1],
        [["attendance-roster-manage"], 0],
        [["attendance-clock"], 0],
    ])("shows the attendance summary for %j: %i entry", (perms, count) => {
        // REQ-015 BR-4 (#718): the summary menu follows the same permission as its route.
        const granted = leaves(
            renderMenu({ auth: { super: false, permissions: Object.fromEntries(perms.map((p) => [p, true])) } }),
        ).filter((i) => i.href === "/attendance.summary.index" && i.permissions === true);

        expect(granted).toHaveLength(count);
    });

    it.each([
        [["dine-orders-prepare"], 1],
        [["dine-orders-handover"], 1],
        [["dine-orders-access"], 0],
    ])("shows the kitchen display for %j: %i entry", (perms, count) => {
        const granted = leaves(
            renderMenu({
                auth: {
                    super: false,
                    permissions: Object.fromEntries(perms.map((p) => [p, true])),
                },
            }),
        ).filter((i) => i.href === "/kitchen.index" && i.permissions === true);

        expect(granted).toHaveLength(count);
    });

    it.each([
        [["dine-reservations-manage"], 1],
        [["dine-tables-access", "dine-orders-access"], 0],
    ])("shows the reservations entry for %j: %i entry", (perms, count) => {
        const granted = leaves(
            renderMenu({
                auth: {
                    super: false,
                    permissions: Object.fromEntries(perms.map((p) => [p, true])),
                },
            }),
        ).filter((i) => i.href === "/dine-reservations.index" && i.permissions === true);

        expect(granted).toHaveLength(count);
    });

    it.each([
        [["products-edit"], 1],
        [["products-access"], 0],
        [["dine-orders-prepare"], 0],
    ])("shows the kitchen stations entry for %j: %i entry", (perms, count) => {
        const granted = leaves(
            renderMenu({
                auth: {
                    super: false,
                    permissions: Object.fromEntries(perms.map((p) => [p, true])),
                },
            }),
        ).filter((i) => i.href === "/settings.kitchen-stations.index" && i.permissions === true);

        expect(granted).toHaveLength(count);
    });

    it.each([
        ["the home page", "/dashboard", "/dashboard"],
        ["an index page", "/dashboard/categories", "/dashboard/categories"],
        ["a detail page", "/dashboard/stock-opnames/7", "/dashboard/stock-opnames"],
        ["a query string and a hash", "/dashboard/categories?search=a#b", "/dashboard/categories"],
        ["a near miss of the home entry", "/dashboard/profile", undefined],
        ["a near miss on a shared prefix", "/dashboard/stock", undefined],
    ])("marks only the current item on %s", (_, url, expected) => {
        // Ziggy gives absolute URLs; Inertia's page.url is relative.
        vi.stubGlobal("route", (name) =>
            `http://pos.test/${name === "dashboard" ? name : `dashboard/${name.replace(/\.index$/, "")}`}`);
        const active = leaves(renderMenu({ url, auth: { super: true } })).filter((i) => i.active);
        vi.unstubAllGlobals();

        expect(active.map((i) => new URL(i.href).pathname)).toEqual(expected ? [expected] : []);
    });

    it("matches whole path segments, the longest entry winning", () => {
        const entries = ["/dashboard", "/dashboard/stock", "/dashboard/stock-opnames", "/dashboard/stock/in"].map((href) => ({ href }));
        const at = (url) => currentEntry(url, entries)?.href;

        expect(at("/dashboard/stock-opnames/3")).toBe("/dashboard/stock-opnames");
        expect(at("/dashboard/stock/7")).toBe("/dashboard/stock");
        expect(at("/dashboard/stock/in/")).toBe("/dashboard/stock/in");
    });

    it("has at least one linked item and no duplicate hrefs", () => {
        const hrefs = leaves(renderMenu({ auth: { super: true } })).map(
            (i) => i.href,
        );

        expect(hrefs.length).toBeGreaterThan(0);
        expect(new Set(hrefs).size).toBe(hrefs.length);
    });

    it("shows the kitchen speed report to users with reports-access", () => {
        const granted = leaves(
            renderMenu({ auth: { super: false, permissions: { "reports-access": true } } }),
        ).filter((i) => i.permissions === true);

        expect(granted.map((i) => i.href)).toContain("/reports.kitchen-speed.index");
    });

    it("shows the unprinted kitchen tickets report to users with reports-access", () => {
        const granted = leaves(
            renderMenu({ auth: { super: false, permissions: { "reports-access": true } } }),
        ).filter((i) => i.permissions === true);

        expect(granted.map((i) => i.href)).toContain("/reports.kitchen-unprinted.index");
    });

    it("shows the tax report to users with reports-access", () => {
        const granted = leaves(
            renderMenu({ auth: { super: false, permissions: { "reports-access": true } } }),
        ).filter((i) => i.permissions === true);

        expect(granted.map((i) => i.href)).toContain("/reports.tax.index");
    });

    // #709 BR-1, TC-5.
    it("shows the sold-out menu report only to users with reports-access", () => {
        const entry = (permissions) =>
            leaves(renderMenu({ auth: { super: false, permissions } })).find((i) => i.href === "/reports.menu-sold-out.index");

        expect(entry({ "reports-access": true }).permissions).toBe(true);
        expect(entry({ "profits-access": true }).permissions).toBe(false);
    });

    it.each([
        [["stock-waste-create"], 1],
        [["stock-waste-approve"], 1],
        [["stock-opnames-access"], 0],
    ])("shows the waste entry for %j: %i entry", (perms, count) => {
        const permissions = Object.fromEntries(perms.map((p) => [p, true]));
        const granted = leaves(renderMenu({ auth: { super: false, permissions } }))
            .filter((i) => i.href === "/stock-waste.index" && i.permissions === true);

        expect(granted).toHaveLength(count);
    });

    it.each([
        [["expenses-record"], 1],
        [["expenses-void"], 1],
        [["stock-opnames-access"], 0],
    ])("shows the daily expenses entry for %j: %i entry", (perms, count) => {
        const permissions = Object.fromEntries(perms.map((p) => [p, true]));
        const granted = leaves(renderMenu({ auth: { super: false, permissions } }))
            .filter((i) => i.href === "/expenses.index" && i.permissions === true);

        expect(granted).toHaveLength(count);
    });

    it("every menu permission exists in PermissionSeeder", () => {
        const read = (p) => readFileSync(join(process.cwd(), p), "utf8");
        const menu = read("resources/js/Utils/Menu.jsx");
        const seeder = read("database/seeders/PermissionSeeder.php");

        const used = new Set();
        for (const m of menu.matchAll(/hasAnyPermission\(\[([^\]]*)\]\)/g)) {
            for (const s of m[1].matchAll(/["']([^"']+)["']/g)) used.add(s[1]);
        }
        const seeded = new Set(
            [...seeder.matchAll(/\$create\('([^']+)'\)/g)].map((m) => m[1]),
        );

        expect(used.size).toBeGreaterThan(0);
        expect([...used].filter((p) => !seeded.has(p))).toEqual([]);
    });
});
