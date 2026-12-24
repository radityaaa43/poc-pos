/* global process */
import { afterEach, describe, expect, it } from "vitest";
import { readFileSync } from "node:fs";
import { resolve } from "node:path";
import i18n from "@/i18n";
import { groupByArea, isModuleRole, matches, permissionLabel, permissionParts, roleLabel, splitRoles } from "./accessLabels";

const source = (name) => readFileSync(resolve(process.cwd(), "database/seeders", name), "utf8");
const seeded = [...source("PermissionSeeder.php").matchAll(/\$create\('([^']+)'\)/g)].map((m) => m[1]);
const singleArea = [...source("RoleSeeder.php").matchAll(/createRoleWithPermissions\('([^']+)'/g)].map((m) => m[1]);
const t = (...args) => i18n.t(...args);

afterEach(() => i18n.changeLanguage("id"));

describe("access labels", () => {
    it.each(["id", "en"])("labels every seeded permission in %s", async (language) => {
        await i18n.changeLanguage(language);
        // Every $create call is read: a name written another way would slip past the check.
        expect(seeded).toHaveLength(source("PermissionSeeder.php").split("$create(").length - 1);
        expect(seeded.length).toBeGreaterThan(100);
        expect(seeded.filter((name) => permissionParts(name) === null)).toEqual([]);
        // Two permissions must not read the same.
        expect(new Set(seeded.map((name) => permissionLabel(name, t))).size).toBe(seeded.length);
        const roles = ["super-admin", "manager", "cashier", "finance", ...new Set(singleArea)];
        expect(new Set(roles.map((name) => roleLabel(name, t))).size).toBe(roles.length);
    });

    it("reads by area and action, and falls back to the technical name", () => {
        expect(permissionLabel("products-create", t)).toBe("Produk: tambah");
        expect(permissionLabel("menu-sold-out-manage", t)).toBe("Menu habis: kelola");
        expect(permissionLabel("cashier-shifts-force-close", t)).toBe("Shift kasir: tutup paksa");
        expect(permissionLabel("products-teleport", t)).toBe("products-teleport");
        expect(permissionLabel("something", t)).toBe("something");
    });

    it("names the built-in roles and the single-area sets, and leaves shop-made names alone", () => {
        expect(["super-admin", "manager", "cashier", "finance"].map((name) => roleLabel(name, t))).toEqual([
            "Super Admin",
            "Manajer",
            "Kasir",
            "Keuangan",
        ]);
        expect(roleLabel("products-access", t)).toBe("Akses Produk");
        expect(roleLabel("stock-waste-approve", t)).toBe("Waste: setujui");
        expect(roleLabel("kepala gudang", t)).toBe("kepala gudang");
    });

    it("has its own wording where area and action read badly", async () => {
        expect(roleLabel("permissions-access", t)).toBe("Akses Daftar Hak Akses");
        expect(permissionLabel("attendance-manage", t)).toBe("Absensi: kelola catatan");
        await i18n.changeLanguage("en");
        expect(roleLabel("permissions-access", t)).toBe("Permission list access");
        expect(permissionLabel("attendance-manage", t)).toBe("Attendance: manage records");
    });

    it("treats every seeded single-area role as one, and no work role", () => {
        expect(singleArea.length).toBeGreaterThan(30);
        expect(singleArea.filter((name) => !isModuleRole(name))).toEqual([]);
        expect(["super-admin", "manager", "cashier", "finance", "kepala gudang"].filter(isModuleRole)).toEqual([]);
    });

    it("lists work roles first, built-ins in a fixed order, and both lists by label", () => {
        const roles = ["finance", "units-access", "Zul", "cashier", "Adi", "categories-access", "super-admin", "manager"].map((name) => ({ name }));
        const { work, modules } = splitRoles(roles, t);

        expect(work.map((role) => role.name)).toEqual(["super-admin", "manager", "cashier", "finance", "Adi", "Zul"]);
        expect(modules.map((role) => role.name)).toEqual(["categories-access", "units-access"]);
    });

    it("groups permissions by area, with unlabelled ones last", () => {
        const groups = groupByArea(["zzz", "products-create", "categories-edit", "products-access"].map((name) => ({ name })), t);

        expect(groups.map((group) => [group.label, group.items.map((item) => item.name)])).toEqual([
            ["Kategori", ["categories-edit"]],
            ["Produk", ["products-create", "products-access"]],
            ["Lainnya", ["zzz"]],
        ]);
    });

    it("matches the label and the technical name, whatever the case", () => {
        expect(matches("products-create", "Produk: tambah", " PRODUK ")).toBe(true);
        expect(matches("products-create", "Produk: tambah", "ts-cre")).toBe(true);
        expect(matches("products-create", "Produk: tambah", "kategori")).toBe(false);
        expect(matches("products-create", "Produk: tambah", "")).toBe(true);
    });
});
