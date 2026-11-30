import { openDB } from "idb";

const DB_NAME = "pos-offline";
// v3 adds `modifier_groups` (#418). The upgrade only creates stores that are missing, so a v2 queue row survives.
const DB_VERSION = 3;

/**
 * Queue record shape (v2):
 * {
 *   id,                       // auto-increment key
 *   data,                     // canonical offline transaction payload
 *   client_uuid,              // stable UUID for idempotency
 *   scope_key,                // user + active warehouse isolation key
 *   status,                   // pending | syncing | synced | duplicate | conflict | failed | discarding
 *   attempts,                 // flush attempts so far
 *   last_error,               // server reason on last failure
 *   last_attempt_at,          // ISO timestamp of last sync attempt
 *   synced_at,                // ISO timestamp of confirmed sync
 *   created_at,               // ISO timestamp queued
 *   needs_kitchen,            // POS sale with a line the kitchen has to make
 *   product_titles,           // { product_id: title } at queue time, for the stuck-sales panel
 *   discard_from,             // status a discarding row had before its removal began
 * }
 *
 * v1 records (no metadata) are normalized lazily on read/write so an
 * upgrade can never corrupt or drop queued sales.
 */

function normalizeQueueRecord(record) {
    return {
        ...record,
        client_uuid: record.client_uuid ?? record.data?.client_uuid ?? null,
        status: record.status ?? "pending",
        scope_key: record.scope_key ?? null,
        attempts: record.attempts ?? 0,
        last_error: record.last_error ?? null,
        last_attempt_at: record.last_attempt_at ?? null,
        synced_at: record.synced_at ?? null,
        created_at: record.created_at ?? new Date().toISOString(),
    };
}

const dbPromise = openDB(DB_NAME, DB_VERSION, {
    upgrade(db) {
        if (!db.objectStoreNames.contains("products")) {
            db.createObjectStore("products", { keyPath: "id" });
        }
        if (!db.objectStoreNames.contains("customers")) {
            db.createObjectStore("customers", { keyPath: "id" });
        }
        if (!db.objectStoreNames.contains("pricing")) {
            db.createObjectStore("pricing", { keyPath: "id" });
        }
        // #418: the modifier groups as the last online load saw them, so an offline sale can still pick options.
        if (!db.objectStoreNames.contains("modifier_groups")) {
            db.createObjectStore("modifier_groups", { keyPath: "id" });
        }
        if (!db.objectStoreNames.contains("pending_transactions")) {
            db.createObjectStore("pending_transactions", {
                keyPath: "id",
                autoIncrement: true,
            });
        }
    },
});

export async function cacheProducts(products) {
    const db = await dbPromise;
    const tx = db.transaction("products", "readwrite");
    for (const product of products) {
        await tx.store.put(product);
    }
    await tx.done;
}

export async function getCachedProducts() {
    const db = await dbPromise;
    return db.getAll("products");
}

export async function cacheCustomers(customers) {
    const db = await dbPromise;
    const tx = db.transaction("customers", "readwrite");
    for (const customer of customers) {
        await tx.store.put(customer);
    }
    await tx.done;
}

export async function getCachedCustomers() {
    const db = await dbPromise;
    return db.getAll("customers");
}

/** The modifier groups with each option's last known price and availability (#418, BR-2). */
export async function cacheModifierGroups(groups) {
    const db = await dbPromise;
    const tx = db.transaction("modifier_groups", "readwrite");
    for (const group of groups) {
        await tx.store.put(group);
    }
    await tx.done;
}

export async function getCachedModifierGroups() {
    const db = await dbPromise;
    return db.getAll("modifier_groups");
}

export async function queueTransaction(transactionData, scopeKey = null, meta = {}) {
    const db = await dbPromise;
    return db.add(
        "pending_transactions",
        normalizeQueueRecord({
            ...meta,
            data: transactionData,
            scope_key: scopeKey,
            created_at: new Date().toISOString(),
        })
    );
}

// A sync that never answered (the page closed mid-flush) counts as failed, so the row is sent again.
function expireStaleSync(row) {
    const lastAttempt = Date.parse(row.last_attempt_at || "");

    return row.status === "syncing" &&
        Number.isFinite(lastAttempt) &&
        lastAttempt < Date.now() - 5 * 60 * 1000
        ? { ...row, status: "failed", last_error: "Sync sebelumnya terhenti." }
        : row;
}

export async function getPendingTransactions(scopeKey = null) {
    const db = await dbPromise;
    const rows = await db.getAll("pending_transactions");

    return rows
        .map(normalizeQueueRecord)
        .map(expireStaleSync)
        // Null scope is a legacy v1 row. Keep it visible so an upgrade cannot
        // strand a sale; all newly queued rows are strictly scoped.
        .filter((row) => row.scope_key === null || row.scope_key === scopeKey);
}

/**
 * Changes a row only while its status is one of `from`, reading and writing in one IndexedDB transaction so the
 * flush and a removal can't both take the same row. Resolves with the row as it was, or null when not taken.
 */
export async function claimPendingTransaction(id, from, changes) {
    const db = await dbPromise;
    const tx = db.transaction("pending_transactions", "readwrite");
    const current = await tx.store.get(id);
    const row = current && expireStaleSync(normalizeQueueRecord(current));
    const taken = Boolean(row) && from.includes(row.status);

    if (taken) {
        await tx.store.put({ ...row, ...changes(row) });
    }

    await tx.done;
    return taken ? row : null;
}

export async function getPendingCount(scopeKey = null) {
    const rows = await getPendingTransactions(scopeKey);

    return rows.filter(
        (row) => !["synced", "duplicate"].includes(row.status)
    ).length;
}

/**
 * Sales a cashier queued on this device that the server does not have yet (REQ-003 BR-12). Counted by cashier,
 * not by the full scope key: the POS builds that key without a warehouse id. A `conflict` row is not counted: it
 * is never sent again and the server holds that sale (BR-17).
 */
export async function getUnsyncedCount(cashierId) {
    const db = await dbPromise;
    const rows = (await db.getAll("pending_transactions")).map(normalizeQueueRecord);

    return rows.filter(
        (row) =>
            (row.scope_key === null || row.scope_key.startsWith(`${cashierId}:`)) &&
            !["synced", "duplicate", "conflict"].includes(row.status)
    ).length;
}

export async function pruneExpiredPendingTransactions(maxAgeDays = 30) {
    const db = await dbPromise;
    const cutoff = Date.now() - maxAgeDays * 24 * 60 * 60 * 1000;
    const tx = db.transaction("pending_transactions", "readwrite");
    let cursor = await tx.store.openCursor();

    while (cursor) {
        const row = normalizeQueueRecord(cursor.value);
        const createdAt = Date.parse(row.created_at);
        // Never a failed row: that sale is missing from the books until the cashier retries or removes it
        // (audited). A conflict row's sale is already on the server.
        if (row.status === "conflict" && Number.isFinite(createdAt) && createdAt < cutoff) {
            await cursor.delete();
        }

        cursor = await cursor.continue();
    }

    await tx.done;
}

export async function updatePendingTransaction(id, changes) {
    const db = await dbPromise;
    const current = await db.get("pending_transactions", id);
    if (!current) return;
    await db.put(
        "pending_transactions",
        normalizeQueueRecord({ ...current, ...changes })
    );
}

export async function removePendingTransaction(id) {
    const db = await dbPromise;
    return db.delete("pending_transactions", id);
}

export async function clearPendingTransactions() {
    const db = await dbPromise;
    await db.clear("pending_transactions");
}
