import { useEffect, useRef } from "react";
import { computeBill } from "@/Utils/billTotals";
import { useOnlineStatus } from "@/Context/OnlineStatusContext";

const billSettingsKey = (outletId) => `pos.billSettings.${outletId}`;
const readBillSettings = (outletId) => {
    try {
        return outletId ? JSON.parse(localStorage.getItem(billSettingsKey(outletId))) : null;
    } catch {
        return null;
    }
};

/**
 * The offline POS recomputes its total from the last bill basis and the outlet's cached settings (#418): while online
 * it caches the settings, and offline it rewrites the summary whenever the order type or the shipping changes.
 * Shipping is read live — it is what the queued sale sends, so the total must follow it too.
 */
export default function useOfflineBillTotals({ outletId, activeCashierShift, orderType, shipping, setPricingPreview }) {
    const online = useOnlineStatus();

    // Cache the outlet's bill settings while online, so an offline order-type change can recompute the total.
    useEffect(() => {
        if (!online || !outletId || !activeCashierShift) return;

        try {
            localStorage.setItem(
                billSettingsKey(outletId),
                JSON.stringify({
                    service_charge_rate: activeCashierShift.service_charge_rate,
                    tax_kind: activeCashierShift.tax_kind,
                    pb1_rate: activeCashierShift.pb1_rate,
                })
            );
        } catch {
            // Storage can be blocked; the screen then keeps the last server total.
        }
    }, [online, outletId, activeCashierShift]);

    // The totals the server last answered with are the truth while online. Offline, recompute only WHEN the order
    // type or the shipping changes: the offline transition itself must never move a total the cashier has seen.
    const lastAnswer = useRef({ orderType, shipping });
    useEffect(() => {
        if (online) {
            lastAnswer.current = { orderType, shipping };
            return;
        }

        if (lastAnswer.current.orderType === orderType && lastAnswer.current.shipping === shipping) return;

        const settings = readBillSettings(outletId);
        if (!settings) return;

        lastAnswer.current = { orderType, shipping };
        setPricingPreview((previous) => {
            const basis = previous?.summary?.bill_basis;
            if (!basis) return previous;

            return {
                ...previous,
                summary: { ...previous.summary, ...computeBill({ ...basis, shipping }, settings, orderType === "in_store") },
            };
        });
    }, [online, outletId, orderType, shipping, setPricingPreview]);

    return { online };
}
