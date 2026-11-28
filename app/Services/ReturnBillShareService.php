<?php

namespace App\Services;

use App\Models\SalesReturn;
use App\Models\SalesReturnItem;
use App\Models\Transaction;
use App\Models\TransactionDetail;
use Illuminate\Support\Collection;

/**
 * What a return gives back of a sale's service charge and tax, in proportion to the item value returned (REQ-010
 * AC-10). Cumulative integer rounding: the shares of all returns of a sale add up to what it charged, and the last
 * return takes the remainder. Cash rounding is never part of it, and no return refunds more than the sale took.
 */
class ReturnBillShareService
{
    /**
     * The sale's figures a return shares out, plus the item value and the full total its completed returns already
     * gave back (excluding $exceptReturnId), and what the sale actually took.
     *
     * @return array{base:int, exclusive_base:int, service_charge:int, service_tax:int, refundable_line_tax:int, refundable_tax:int, returned_value:int, returned_exclusive_value:int, returned_total:int, paid:int}
     */
    public function billShare(Transaction $sale, ?int $exceptReturnId = null, bool $lock = false): array
    {
        // The sum of the line totals: the base PPN is charged on, and what a share is proportional to.
        $base = (int) $sale->details()->sum('price');
        // A pre-release sale (tax_kind null) is treated as PPN with no service charge (BR-2/A1).
        $service = $sale->tax_kind === null ? 0 : max(0, (int) $sale->service_charge);

        $completed = $this->completedReturns($sale, $exceptReturnId, $lock);

        $refundableTax = $this->refundableTax($sale);
        $serviceTax = $this->serviceTax($sale, $service);

        return [
            'base' => $base,
            // PPN added on top belongs to the exclusive lines only; a return weights its tax share by their value.
            'exclusive_base' => $this->exclusiveBase($sale, $base),
            'service_charge' => $service,
            // PPN on the added lines and on the service charge, apart: the first follows the exclusive lines, the
            // second the service share, so a full return gives back the whole bill without the shipping tax (#576).
            'service_tax' => $serviceTax,
            'refundable_line_tax' => max(0, $refundableTax - $serviceTax),
            'refundable_tax' => $refundableTax,
            'returned_value' => min($base, max(0, (int) $completed->sum(
                fn (SalesReturn $return) => (int) $return->total_return_amount
                    - (int) $return->service_refunded
                    - (int) $return->tax_refunded
            ))),
            'returned_exclusive_value' => $this->returnedExclusiveValue($sale, $completed, $base),
            'returned_total' => (int) $completed->sum(fn (SalesReturn $return) => (int) $return->total_return_amount),
            // What the sale actually took: shipping and its tax are never refunded.
            'paid' => max(0, (int) $sale->grand_total - (int) $sale->shipping_cost - $this->shippingTax($sale)),
        ];
    }

    /**
     * The service charge and tax to refund for returning $itemValue more of $sale, over what its completed returns
     * already took. `$exclusiveValue` is the part of $itemValue that sits on exclusive lines: only their value
     * carries PPN charged on top, so an inclusive line never refunds tax twice. Null reads as the whole value on a
     * sale without included PPN, and 0 on one with it. Integer cumulative rounding, so successive returns never
     * over- or under-refund.
     *
     * @return array{service_refunded:int, tax_refunded:int}
     */
    public function forReturn(Transaction $sale, int $itemValue, ?int $exceptReturnId = null, bool $lock = false, ?int $exclusiveValue = null): array
    {
        $bill = $this->billShare($sale, $exceptReturnId, $lock);
        $base = $bill['base'];

        if ($base < 1) {
            return ['service_refunded' => 0, 'tax_refunded' => 0];
        }

        $from = $bill['returned_value'];
        $to = min($base, $from + max(0, $itemValue));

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

        // Items refund at pre-discount line prices, so a discounted sale can already give back more than it took. Cap
        // the share at what is left of the paid amount after the completed returns and this return's actual item
        // value ($to - $from, not the requested $itemValue, which may overshoot the remaining base).
        $cap = max(0, $bill['paid'] - $bill['returned_total'] - ($to - $from));
        if ($service + $tax > $cap) {
            $service = min($service, $cap);
            $tax = min($tax, $cap - $service);
        }

        return ['service_refunded' => $service, 'tax_refunded' => $tax];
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
        return (int) $sale->tax_included === 0 || $detail->product?->tax_type !== 'inclusive';
    }

    /** The sale's value on exclusive lines: the base the added PPN was charged on. */
    private function exclusiveBase(Transaction $sale, int $base): int
    {
        if ((int) $sale->tax_included === 0) {
            return $base;
        }

        return (int) $sale->details()->with('product:id,tax_type')->get()
            ->filter(fn (TransactionDetail $detail) => $detail->product?->tax_type !== 'inclusive')
            ->sum('price');
    }

    /** The value of the exclusive lines its completed returns already gave back, for the same reason. */
    private function returnedExclusiveValue(Transaction $sale, Collection $completed, int $base): int
    {
        if ((int) $sale->tax_included === 0) {
            return min($base, max(0, (int) $completed->sum(
                fn (SalesReturn $return) => (int) $return->total_return_amount
                    - (int) $return->service_refunded
                    - (int) $return->tax_refunded
            )));
        }

        $ids = $completed->pluck('id')->all();
        if ($ids === []) {
            return 0;
        }

        return (int) SalesReturnItem::whereIn('sales_return_id', $ids)
            ->with('transactionDetail.product:id,tax_type')
            ->get()
            ->filter(fn (SalesReturnItem $item) => $item->transactionDetail?->product?->tax_type !== 'inclusive')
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
            ->get(['id', 'total_return_amount', 'service_refunded', 'tax_refunded'])
            ->reject(fn (SalesReturn $return) => $exceptReturnId !== null && (int) $return->id === $exceptReturnId)
            ->values();
    }
}
