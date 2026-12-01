// What the client derives from a sale's bill.

const amount = (value) => Number(value || 0);

// Mirrors BillTotalService::compute (#418) from the last `bill_basis` the server returned. The per-line tax is
// fixed, so only the service charge and the tax that follows the order type move. Same rounding as PHP.
export function computeBill(basis, settings, dineIn) {
    const afterDiscount = amount(basis?.after_discount);
    const shipping = amount(basis?.shipping);
    const service = dineIn ? Math.round((afterDiscount * Number(settings?.service_charge_rate || 0)) / 100) : 0;

    if (settings?.tax_kind === "pb1") {
        const taxTotal = Math.round(((afterDiscount + service) * Number(settings?.pb1_rate || 0)) / 100);

        return {
            service_charge: service,
            tax_total: taxTotal,
            tax_included: 0,
            grand_total: afterDiscount + shipping + service + taxTotal,
        };
    }

    const effectiveRate = Number(basis?.effective_rate || 0);
    const taxIncluded = amount(basis?.line_tax_included);
    const taxAdded =
        amount(basis?.line_tax_added) +
        Math.round((shipping * effectiveRate) / 100) +
        Math.round((service * effectiveRate) / 100);

    return {
        service_charge: service,
        tax_total: taxAdded + taxIncluded,
        tax_included: taxIncluded,
        grand_total: afterDiscount + shipping + service + taxAdded,
    };
}

// A sale stores no subtotal: every receipt derives it from the total. Only the PPN added on top stands in the
// total; the part inside a tax-inclusive price is already in the items (#576).
export const billSubtotal = (sale, { promo = 0, loyalty = 0, voucher = 0 } = {}) =>
    amount(sale?.grand_total) +
    amount(sale?.discount) -
    amount(sale?.shipping_cost) -
    addedTax(sale) -
    amount(sale?.service_charge) +
    promo +
    loyalty +
    voucher;

// The PPN charged on top of the prices, and the part a tax-inclusive price already carries.
export const addedTax = (sale) => Math.max(0, amount(sale?.tax_total) - amount(sale?.tax_included));
export const includedTax = (sale) => amount(sale?.tax_included);

const rateText = (rate) => String(Number(Number(rate || 0).toFixed(2)));

// "Termasuk PPN 11%" / "Includes 11% PPN"; without a rate when the inclusive lines carried more than one
// (`tax_included_rate` is null then), so a mixed-rate sale never shows a wrong one (#576 BR-6).
export const includedTaxLabel = (sale, t) => {
    const rate = sale?.tax_included_rate;
    return Number(rate || 0) > 0
        ? t("pos.bill.taxIncluded", { rate: rateText(rate) })
        : t("pos.bill.taxIncludedNoRate");
};

// A null kind (a sale from before the bill rules) reads as PPN; `withPpnRate` keeps each surface's PPN wording.
export function taxLabel(sale, t, { withPpnRate = false } = {}) {
    if (sale?.tax_kind === "pb1") return t("pos.bill.taxPb1", { rate: amount(sale.tax_rate) });

    return withPpnRate ? `${t("pos.bill.taxPpn")} ${Number(sale?.tax_rate || 11).toFixed(0)}%` : t("pos.bill.taxPpn");
}

// The thermal printer's bytes are built without i18n, so the labels travel with the data.
export const receiptBillData = (sale, t) => ({
    // The printed queue number, when the sale has one (REQ-012 AC-04).
    ...(sale.queue_number ? { queue_number: sale.queue_number, queue_number_label: t("receipt.queueNumber") } : {}),
    service_charge: amount(sale.service_charge),
    service_charge_label: t("pos.bill.serviceCharge"),
    tax_added: addedTax(sale),
    tax_label: taxLabel(sale, t),
    tax_included: includedTax(sale),
    tax_included_label: includedTaxLabel(sale, t),
});
