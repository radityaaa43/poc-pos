import {
    claimPendingTransaction,
    getPendingTransactions,
    removePendingTransaction,
    updatePendingTransaction,
} from "@/Utils/offlineDb";

// Status writes of the offline sale queue, shared by the POS flush and the queue panel.

/** Fired on window after a status write, so an open queue panel re-reads. */
export const QUEUE_EVENT = "pos:offline-queue-changed";

const rotl = (value, shift) => ((value << shift) | (value >>> (32 - shift))) >>> 0;

/**
 * Synchronous SHA-1, hex. `crypto.subtle` is async and absent on a plain-HTTP shop LAN, and this key only
 * groups cart lines, it is not a security hash. Mirrors PHP `ModifierSelection::lineKey`.
 */
export function sha1Hex(text) {
    const bytes = Array.from(new TextEncoder().encode(text));
    const length = bytes.length;
    bytes.push(0x80);
    while (bytes.length % 64 !== 56) bytes.push(0);
    const high = Math.floor(length / 0x20000000);
    const low = (length << 3) >>> 0;
    bytes.push((high >>> 24) & 255, (high >>> 16) & 255, (high >>> 8) & 255, high & 255);
    bytes.push((low >>> 24) & 255, (low >>> 16) & 255, (low >>> 8) & 255, low & 255);

    let h0 = 0x67452301;
    let h1 = 0xefcdab89;
    let h2 = 0x98badcfe;
    let h3 = 0x10325476;
    let h4 = 0xc3d2e1f0;

    for (let chunk = 0; chunk < bytes.length; chunk += 64) {
        const w = new Array(80);
        for (let i = 0; i < 16; i++) {
            w[i] = (bytes[chunk + i * 4] << 24) | (bytes[chunk + i * 4 + 1] << 16) | (bytes[chunk + i * 4 + 2] << 8) | bytes[chunk + i * 4 + 3];
        }
        for (let i = 16; i < 80; i++) w[i] = rotl(w[i - 3] ^ w[i - 8] ^ w[i - 14] ^ w[i - 16], 1);

        let a = h0;
        let b = h1;
        let c = h2;
        let d = h3;
        let e = h4;
        for (let i = 0; i < 80; i++) {
            let f;
            let k;
            if (i < 20) {
                f = (b & c) | (~b & d);
                k = 0x5a827999;
            } else if (i < 40) {
                f = b ^ c ^ d;
                k = 0x6ed9eba1;
            } else if (i < 60) {
                f = (b & c) | (b & d) | (c & d);
                k = 0x8f1bbcdc;
            } else {
                f = b ^ c ^ d;
                k = 0xca62c1d6;
            }
            const temp = (rotl(a, 5) + (f >>> 0) + e + k + (w[i] >>> 0)) >>> 0;
            e = d;
            d = c;
            c = rotl(b, 30);
            b = a;
            a = temp;
        }
        h0 = (h0 + a) >>> 0;
        h1 = (h1 + b) >>> 0;
        h2 = (h2 + c) >>> 0;
        h3 = (h3 + d) >>> 0;
        h4 = (h4 + e) >>> 0;
    }

    return [h0, h1, h2, h3, h4].map((word) => word.toString(16).padStart(8, "0")).join("");
}

/** The cart merge key (#417): same sorted option ids and note is the same line. Mirrors PHP `ModifierSelection::lineKey`. */
export function lineKey(optionIds = [], note = null) {
    const ids = optionIds.map(Number).sort((a, b) => a - b);

    return ids.length === 0 && note === null ? "" : sha1Hex(JSON.stringify([ids, note]));
}

/** The `items` of an offline sale payload: each cart line with its options and note (#418). */
export function buildQueueItems(carts = []) {
    return carts.map((item) => {
        const optionIds = (item.modifier_option_ids ?? []).map(Number).sort((a, b) => a - b);
        const note = item.note ?? null;

        return {
            product_id: item.product_id,
            unit_id: item.unit?.id ?? item.unit_id ?? null,
            qty: Number(item.qty),
            modifier_option_ids: optionIds,
            note,
            line_key: lineKey(optionIds, note),
        };
    });
}

const REMOVABLE = ["failed", "conflict", "discarding"];

const changed = () => window.dispatchEvent(new Event(QUEUE_EVENT));
const now = () => new Date().toISOString();

async function write(id, changes) {
    await updatePendingTransaction(id, changes);
    changed();
}

/** Marks every row the flush may send as syncing and returns them. A discarding row is never taken. */
export async function claimSendable(scopeKey) {
    const at = now();
    const claimed = await Promise.all(
        (await getPendingTransactions(scopeKey)).map((row) =>
            claimPendingTransaction(row.id, ["pending", "failed"], (current) => ({
                status: "syncing",
                attempts: current.attempts + 1,
                last_attempt_at: at,
            }))
        )
    );
    changed();

    return claimed.filter(Boolean);
}

export function markFailed(row, reason) {
    return write(row.id, { status: "failed", last_error: reason, last_attempt_at: now() });
}

/** The server refused the sale: keeps the row with the reason, which is returned. */
export async function markRefused(row, result) {
    const reason = result.reason || "kesalahan tidak diketahui";
    await write(row.id, {
        status: result.status === "conflict" ? "conflict" : "failed",
        last_error: reason,
        last_attempt_at: now(),
    });

    return reason;
}

/** The server has the sale: records that, then drops the row. */
export async function markSynced(row, status) {
    await updatePendingTransaction(row.id, {
        status: status === "pending_approval" ? "synced" : status,
        synced_at: now(),
        last_attempt_at: now(),
        last_error: null,
    });
    await removePendingTransaction(row.id);
    changed();
}

/** Takes a row for removal. Returns it as it was, or null when it can no longer be removed. */
export async function beginDiscard(id) {
    const row = await claimPendingTransaction(id, REMOVABLE, (current) => ({
        status: "discarding",
        discard_from: current.status === "discarding" ? current.discard_from : current.status,
    }));
    if (row) changed();

    return row;
}

export function restore(id, status) {
    return write(id, { status });
}

export async function finishDiscard(id) {
    await removePendingTransaction(id);
    changed();
}
