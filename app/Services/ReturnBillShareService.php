<?php

namespace App\Services;

use App\Models\SalesReturn;
use App\Models\SalesReturnItem;
use App\Models\Transaction;
use App\Models\TransactionDetail;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * What a return gives back of a sale's items, service charge and tax, in proportion to the item value returned
 * (REQ-010 AC-10). Items refund net of the bill-level discounts (#545). PPN charged on top is shared only by the
 * exclusive lines and the service charge, so an inclusive price never refunds its PPN twice (#576); the PPN inside
 * such a price is recorded apart as given back (`includedTax`, #611). Cumulative integer rounding: the shares of all
 * returns of a sale add up to what it charged, and the last return takes the remainder. Cash rounding is never part
 * of it, and no return refunds more than the sale took.
 */
class ReturnBillShareService
{
    public function __construct(private readonly TaxService $taxService) {}

    /**
     * The sale's figures a return shares out, plus what its completed returns already gave back (excluding
     * $exceptReturnId).
     *
     * @return array{base:int, net_base:int, exclusive_base:int, service_charge:int, service_tax:int, refundable_line_tax:int, refundable_tax:int, points_redeemed:int, points_earned:int, returned_value:int, returned_exclusive_value:int, returned_included_tax:int}
     */
    public function billShare(Transaction $sale, ?int $exceptReturnId = null, bool $lock = false): array
    {
        // The sum of the line totals: the base PPN is charged on, and what a share is proportional to.
        $base = (int) $sale->details()->sum('price');
        // A pre-release sale (tax_kind null) is treated as PPN with no service charge (BR-2/A1).
        $service = $sale->tax_kind === null ? 0 : max(0, (int) $sale->service_charge);

        // The money paid for the items: their gross price less the bill-level discounts. Line and group promotions
        // are already in `price`; `transaction_details.discount_total` is information only and never subtracted (#545).
        $netBase = max(0, $base
            - (int) $sale->discount
            - (int) $sale->loyalty_discount_total
            - (int) $sale->customer_voucher_discount);

        $completed = $this->completedReturns($sale, $exceptReturnId, $lock);

        $refundableTax = $this->refundableTax($sale);
        $serviceTax = $this->serviceTax($sale, $service);

        return [
            'base' => $base,
            'net_base' => $netBase,
            // PPN added on top belongs to the exclusive lines only; a return weights its tax share by their value.
            'exclusive_base' => $this->exclusiveBase($sale, $base),
            'service_charge' => $service,
            // PPN on the added lines and on the service charge, apart: the first follows the exclusive lines, the
            // second the service share, so a full return gives back the whole bill without the shipping tax (#576).
            'service_tax' => $serviceTax,
            'refundable_line_tax' => max(0, $refundableTax - $serviceTax),
            'refundable_tax' => $refundableTax,
            'points_redeemed' => (int) $sale->loyalty_points_redeemed,
            'points_earned' => (int) $sale->loyalty_points_earned,
            // Gross item value returned so far, so the shares stay proportional to the gross base.
            'returned_value' => min($base, max(0, (int) $completed->sum(
                fn (SalesReturn $return) => (int) $return->total_return_amount
                    - (int) $return->service_refunded
                    - (int) $return->tax_refunded
                    + (int) $return->discount_deducted
            ))),
            'returned_exclusive_value' => $this->returnedExclusiveValue($sale, $completed, $base),
            // The PPN already given back from inclusive prices, kept apart from the refund amount (#611).
            'returned_included_tax' => (int) $completed->sum(fn (SalesReturn $return) => (int) $return->tax_included_refunded),
        ];
    }

    /**
     * The PPN inside the tax-inclusive prices this return gives back, in proportion to the units returned (#611).
     * Per line, the running share `ppn(before + now) - ppn(before)`, so all returns of a line add up to the PPN the
     * sale recorded on it. Exclusive lines, PB1 and pre-#576 sales give 0. Gross of bill-level discounts: the sale
     * charged its PPN before them (REQ-010). Clamped to the sale's included PPN not yet given back. Call inside the
     * completion's transaction, after the qty map was read under its lock.
     *
     * @param  Collection<int, int|string>  $qtyBefore  returned units per sale line by the other completed returns
     */
    public function includedTax(Transaction $sale, SalesReturn $return, Collection $qtyBefore, ?int $exceptReturnId = null, bool $lock = false): int
    {
        if ((int) $sale->tax_included === 0) {
            return 0;
        }

        $computed = 0;

        // Grouped by sale line: a draft may hold the same line twice, and it counts once, like the requested qty.
        $returnItems = $return->items()->with('transactionDetail')->get()->groupBy('transaction_detail_id');

        foreach ($returnItems as $detailId => $items) {
            $detail = $items->first()->transactionDetail;

            if (! $detail || $this->isExclusiveLine($sale, $detail)) {
                continue;
            }

            $before = (int) ($qtyBefore[$detailId] ?? 0);
            $now = (int) $items->sum('qty_return');
            $rate = $detail->chargedTaxRate();
            $ppn = fn (int $units): int => (int) $this->taxService
                ->calculateLineItem($detail->returnAmount(0, $units), 'inclusive', $rate)['tax_amount'];

            $computed += $ppn($before + $now) - $ppn($before);
        }

        $already = $this->billShare($sale, $exceptReturnId, $lock)['returned_included_tax'];
        $kept = max(0, min($computed, (int) $sale->tax_included - $already));

        if ($kept < $computed) {
            // A legacy line whose product rate was edited after the sale can compute more than the sale recorded.
            Log::warning('sales_return.included_ppn_clamped', [
                'sales_return_id' => $return->id,
                'sale_id' => $sale->id,
                'computed' => $computed,
                'kept' => $kept,
            ]);
        }

        return $kept;
    }

    /**
     * What returning $itemValue more of $sale gives back: the items' net share (their gross price less the discount
     * that share carries), the service charge, tax, redeemed points and earned points. `$exclusiveValue` is the part
     * of $itemValue that sits on exclusive lines: only their value carries PPN charged on top, so an inclusive line
     * never refunds tax twice. Null reads as the whole value on a sale without included PPN, and 0 on one with it.
     * Integer cumulative rounding, so successive returns never over- or under-refund.
     *
     * @return array{discount_deducted:int, service_refunded:int, tax_refunded:int, points_restored:int, points_reversed:int}
     */
    public function forReturn(Transaction $sale, int $itemValue, ?int $exceptReturnId = null, bool $lock = false, ?int $exclusiveValue = null): array
    {
        $bill = $this->billShare($sale, $exceptReturnId, $lock);
        $base = $bill['base'];

        if ($base < 1) {
            return [
                'discount_deducted' => 0,
                'service_refunded' => 0,
                'tax_refunded' => 0,
                'points_restored' => 0,
                'points_reversed' => 0,
            ];
        }

        $from = $bill['returned_value'];
        $to = min($base, $from + max(0, $itemValue));

        // The item refund is the net share, not the gross price: a discounted sale no longer pays back the discount.
        $net = $this->share($bill['net_base'], $to, $base) - $this->share($bill['net_base'], $from, $base);
        $service = $this->share($bill['service_charge'], $to, $base) - $this->share($bill['service_charge'], $from, $base);

        $exclusive = $exclusiveValue ?? ((int) $sale->tax_included === 0 ? max(0, $itemValue) : 0);
        $taxFrom = $bill['returned_exclusive_value'];
        $taxTo = min($bill['exclusive_base'], $taxFrom + max(0, $exclusive));
        $lineTax = $bill['exclusive_base'] > 0
            ? $this->share($bill['refundable_line_tax'], $taxTo, $bill['exclusive_base']) - $this->share($bill['refundable_line_tax'], $taxFrom, $bill['exclusive_base'])
            : 0;
        // The PPN on the service charge follows the service share.
        $serviceTax = $this->share($bill['service_tax'], $to, $base) - $this->share($bill['service_tax'], $from, $base);
        $tax = $lineTax + $serviceTax;

        return [
            'discount_deducted' => max(0, max(0, $itemValue) - $net),
            'service_refunded' => $service,
            'tax_refunded' => $tax,
            // Redeemed points come back as points; earned points are taken back, both in proportion to the return.
            'points_restored' => $this->share($bill['points_redeemed'], $to, $base) - $this->share($bill['points_redeemed'], $from, $base),
            'points_reversed' => $this->share($bill['points_earned'], $to, $base) - $this->share($bill['points_earned'], $from, $base),
        ];
    }

    /** Round half up of $total x $cumulative / $base, integer only: the rule TransactionDetail::returnAmount uses. */
    private function share(int $total, int $cumulative, int $base): int
    {
        return intdiv(2 * $total * $cumulative + $base, 2 * $base);
    }

    /**
     * The PPN the sale added on top of its lines, without the part charged on shipping: shipping is not a line, so a
     * return never refunds its tax. A tax-inclusive price already holds its PPN, which the item refund carries inside
     * the price; refunding `tax_included` again would give it back twice (#576). PB1 never taxes shipping.
     */
    private function refundableTax(Transaction $sale): int
    {
        return max(0, max(0, (int) $sale->tax_total - (int) $sale->tax_included) - $this->shippingTax($sale));
    }

    /** Whether a line's price carried PPN on top: every line does on a sale without included PPN (#576). */
    public function isExclusiveLine(Transaction $sale, TransactionDetail $detail): bool
    {
        return (int) $sale->tax_included === 0 || $detail->chargedTaxType() !== 'inclusive';
    }

    /** The sale's value on exclusive lines: the base the added PPN was charged on. */
    private function exclusiveBase(Transaction $sale, int $base): int
    {
        if ((int) $sale->tax_included === 0) {
            return $base;
        }

        return (int) $sale->details()->with('product:id,tax_type')->get()
            ->filter(fn (TransactionDetail $detail) => $detail->chargedTaxType() !== 'inclusive')
            ->sum('price');
    }

    /** The gross value of the exclusive lines its completed returns already gave back, for the same reason. */
    private function returnedExclusiveValue(Transaction $sale, Collection $completed, int $base): int
    {
        if ((int) $sale->tax_included === 0) {
            return min($base, max(0, (int) $completed->sum(
                fn (SalesReturn $return) => (int) $return->total_return_amount
                    - (int) $return->service_refunded
                    - (int) $return->tax_refunded
                    + (int) $return->discount_deducted
            )));
        }

        $ids = $completed->pluck('id')->all();
        if ($ids === []) {
            return 0;
        }

        return (int) SalesReturnItem::whereIn('sales_return_id', $ids)
            ->with('transactionDetail.product:id,tax_type')
            ->get()
            ->filter(fn (SalesReturnItem $item) => $item->transactionDetail?->chargedTaxType() !== 'inclusive')
            ->sum('subtotal');
    }

    /** PPN charged on the service charge: part of the added tax, refunded with the service share. */
    private function serviceTax(Transaction $sale, int $service): int
    {
        if ($service < 1 || $sale->tax_kind === 'pb1') {
            return 0;
        }

        return (int) round($service * (float) $sale->tax_rate / 100);
    }

    /** PPN on shipping, or 0 when no tax was charged or PB1 never taxes shipping. */
    private function shippingTax(Transaction $sale): int
    {
        if ((int) $sale->tax_total < 1 || $sale->tax_kind === 'pb1' || (int) $sale->shipping_cost < 1) {
            return 0;
        }

        return (int) round((int) $sale->shipping_cost * (float) $sale->tax_rate / 100);
    }

    /**
     * The sale's completed returns, excluding $exceptReturnId. When locking, the id is filtered in PHP: a
     * `where id != ?` under FOR UPDATE is the pattern that deadlocked on MySQL (#486).
     */
    private function completedReturns(Transaction $sale, ?int $exceptReturnId, bool $lock): Collection
    {
        $query = SalesReturn::query()
            ->where('transaction_id', $sale->id)
            ->where('status', 'completed');

        if ($lock) {
            $query->lockForUpdate();
        }

        return $query
            ->get(['id', 'total_return_amount', 'service_refunded', 'tax_refunded', 'tax_included_refunded', 'discount_deducted'])
            ->reject(fn (SalesReturn $return) => $exceptReturnId !== null && (int) $return->id === $exceptReturnId)
            ->values();
    }
}
