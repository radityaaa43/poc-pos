import { useEffect } from "react";
import axios from "axios";
import toast from "react-hot-toast";

/**
 * The POS page's pricing-preview request (#418 extraction from the page): an empty cart shows zeros, and offline the
 * request is skipped because the offline hook recomputes the total from the last bill basis instead.
 */
export default function usePricingPreview({
    online,
    cartsEmpty,
    initialPricingPreview,
    setPricingPreview,
    setIsLoadingPricing,
    customerId,
    pricingDependency,
    discount,
    shipping,
    redeemPointsInput,
    selectedVoucherId,
    orderType,
}) {
    useEffect(() => {
        if (cartsEmpty) {
            setPricingPreview({
                items: [],
                summary: {
                    base_subtotal: 0,
                    promo_discount_total: 0,
                    subtotal_after_promo: 0,
                    voucher_discount_total: 0,
                    loyalty_discount_total: 0,
                    manual_discount_total: 0,
                    shipping_cost: 0,
                    tax_total: 0,
                    grand_total: 0,
                },
            });
            setIsLoadingPricing(false);

            return;
        }

        // Offline a request in flight was cancelled by the cleanup above, so its finally never clears the loading
        // state; left set, the submit button stays a spinner and the cashier cannot finish the sale.
        if (!online) {
            setIsLoadingPricing(false);

            return;
        }

        let cancelled = false;
        setIsLoadingPricing(true);

        axios
            .post(route("transactions.pricing-preview"), {
                customer_id: customerId ?? null,
                discount,
                shipping_cost: shipping,
                redeem_points: Number(redeemPointsInput || 0),
                customer_voucher_id: selectedVoucherId || null,
                order_type: orderType,
            })
            .then((response) => {
                if (!cancelled) {
                    setPricingPreview(response.data?.data ?? initialPricingPreview);
                }
            })
            .catch(() => {
                if (!cancelled) {
                    toast.error("Gagal memuat promo aktif");
                }
            })
            .finally(() => {
                if (!cancelled) {
                    setIsLoadingPricing(false);
                }
            });

        return () => {
            cancelled = true;
        };
    }, [
        customerId,
        cartsEmpty,
        online,
        pricingDependency,
        discount,
        shipping,
        redeemPointsInput,
        selectedVoucherId,
        orderType,
        initialPricingPreview,
        setPricingPreview,
        setIsLoadingPricing,
    ]);
}
