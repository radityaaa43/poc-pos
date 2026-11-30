import { openDB } from "idb";
import { describe, expect, it } from "vitest";

const DB = "pos-offline";

describe("IndexedDB v3 upgrade", () => {
    it("only adds modifier_groups and keeps a queued v2 sale", async () => {
        // A device on v2: the four stores the POS already had, plus one queued sale.
        const v2 = await openDB(DB, 2, {
            upgrade(db) {
                for (const store of ["products", "customers", "pricing"]) db.createObjectStore(store, { keyPath: "id" });
                db.createObjectStore("pending_transactions", { keyPath: "id", autoIncrement: true });
            },
        });
        await v2.add("pending_transactions", { data: { client_uuid: "v2-sale" }, status: "pending", scope_key: "5:1" });
        v2.close();

        // Importing the module opens the database at v3, which runs the upgrade against the v2 rows.
        const offlineDb = await import("./offlineDb");

        expect(await offlineDb.getPendingTransactions("5:1")).toEqual([
            expect.objectContaining({ client_uuid: "v2-sale", status: "pending", data: { client_uuid: "v2-sale" } }),
        ]);

        const db = await openDB(DB, 3);
        expect([...db.objectStoreNames].sort()).toEqual(["customers", "modifier_groups", "pending_transactions", "pricing", "products"]);
        db.close();

        await offlineDb.cacheModifierGroups([{ id: 1, name: "Size", options: [] }]);
        expect(await offlineDb.getCachedModifierGroups()).toEqual([{ id: 1, name: "Size", options: [] }]);
    });
});
