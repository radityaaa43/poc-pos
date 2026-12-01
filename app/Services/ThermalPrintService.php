<?php

namespace App\Services;

use App\Models\BillPayment;
use App\Models\BillSplitPart;
use App\Models\CashierShift;
use App\Models\Setting;
use App\Models\ShiftCashMovement;
use App\Models\Transaction;
use Illuminate\Support\Carbon;

class ThermalPrintService
{
    public function generateReceiptText(Transaction $transaction, string $paperSize = '80mm'): string
    {
        $outlet = $transaction->warehouse?->outlet;
        $storeName = Setting::getForOutlet('store_name', $outlet, 'Toko Anda');
        $storeAddress = Setting::getForOutlet('store_address', $outlet, '');
        $storePhone = Setting::getForOutlet('store_phone', $outlet, '');
        $maxWidth = $paperSize === '58mm' ? 32 : 48;

        $lines = [];
        $lines[] = '';
        $lines[] = $this->center(strtoupper($storeName ?? 'TOKO ANDA'), $maxWidth);
        if ($storeAddress) {
            $lines[] = $this->center($storeAddress, $maxWidth);
        }
        if ($storePhone) {
            $lines[] = $this->center('Telp: '.$storePhone, $maxWidth);
        }
        $lines[] = $this->line($maxWidth);
        // Plain text cannot scale, so the queue number stands on its own centred line (REQ-012, #655 Q6).
        if (filled($transaction->queue_number)) {
            $lines[] = $this->center(__('pdf/labels.receipt.queue_number').': '.$transaction->queue_number, $maxWidth);
        }
        $lines[] = $this->left('No: '.($transaction->invoice ?? ''), $maxWidth);
        if (filled($transaction->order_name)) {
            $lines[] = $this->left(__('pdf/labels.receipt.order_name').': '.$transaction->order_name, $maxWidth);
        }
        $lines[] = $this->left('Tgl: '.($transaction->created_at?->format('d/m/Y H:i') ?? ''), $maxWidth);
        $lines[] = $this->left('Kasir: '.($transaction->cashier?->name ?? '-'), $maxWidth);
        $lines[] = $this->left('Pelanggan: '.($transaction->customer?->name ?? 'Umum'), $maxWidth);
        if ($transaction->order_type) {
            $labels = ['in_store' => 'Di Tempat', 'takeaway' => 'Bawa Pulang', 'delivery' => 'Diantar'];
            $lines[] = $this->left('Tipe: '.($labels[$transaction->order_type] ?? $transaction->order_type), $maxWidth);
        }
        $lines[] = $this->line($maxWidth);

        foreach ($transaction->details->loadMissing('modifiers') as $detail) {
            $title = mb_substr($detail->product?->title ?? 'Produk', 0, $maxWidth - 10);
            $linePrice = number_format((int) $detail->price, 0, ',', '.');
            $lineTotal = "{$detail->qty}x @ ".number_format((int) ($detail->unit_price ?: $detail->price / max(1, $detail->qty)), 0, ',', '.');
            $lines[] = $this->left($title, $maxWidth);
            $lines[] = $this->leftRight($lineTotal, $linePrice, $maxWidth);
            foreach ($detail->receiptExtras() as $extra) {
                foreach (explode("\n", wordwrap($extra, $maxWidth - 2, "\n", true)) as $part) {
                    $lines[] = $this->left('  '.$part, $maxWidth);
                }
            }
        }

        $lines[] = $this->line($maxWidth);
        // Only the PPN added on top stands in the total; the included part is already in the line prices (#576).
        $addedTax = (int) ($transaction->tax_total ?? 0) - (int) ($transaction->tax_included ?? 0);
        $subtotal = ($transaction->grand_total ?? 0) + ($transaction->discount ?? 0) - ($transaction->shipping_cost ?? 0) - $addedTax - ($transaction->service_charge ?? 0);
        $lines[] = $this->leftRight('Subtotal', number_format($subtotal, 0, ',', '.'), $maxWidth);
        if (($transaction->discount ?? 0) > 0) {
            $lines[] = $this->leftRight('Diskon', '-'.number_format((int) $transaction->discount, 0, ',', '.'), $maxWidth);
        }
        if ($transaction->service_charge > 0) {
            $lines[] = $this->leftRight(__('pdf/labels.receipt.service_charge'), number_format($transaction->service_charge, 0, ',', '.'), $maxWidth);
        }
        if ($addedTax > 0) {
            $lines[] = $this->leftRight($transaction->pb1Label() ?? 'PPN', number_format($addedTax, 0, ',', '.'), $maxWidth);
        }
        if (($includedTax = (int) ($transaction->tax_included ?? 0)) > 0) {
            $lines[] = $this->leftRight($this->includedTaxLabel($transaction), number_format($includedTax, 0, ',', '.'), $maxWidth);
        }
        if (($transaction->shipping_cost ?? 0) > 0) {
            $lines[] = $this->leftRight('Ongkir', number_format((int) $transaction->shipping_cost, 0, ',', '.'), $maxWidth);
        }
        $lines[] = $this->line($maxWidth);
        $lines[] = $this->leftRight('TOTAL', number_format((int) $transaction->grand_total, 0, ',', '.'), $maxWidth);
        if (($due = $transaction->reducedAmountDue()) !== null) {
            $lines[] = $this->leftRight('SISA TAGIHAN', number_format($due, 0, ',', '.'), $maxWidth);
        }

        $tenders = $transaction->relationLoaded('tenders')
            ? $transaction->tenders
            : $transaction->tenders()->get();

        if ((int) $transaction->cash_rounding !== 0) {
            $sign = $transaction->cash_rounding > 0 ? '+' : '-';
            $lines[] = $this->leftRight(__('pdf/labels.receipt.cash_due'), number_format((int) $transaction->cash - (int) $transaction->change, 0, ',', '.'), $maxWidth);
            $lines[] = $this->leftRight(__('pdf/labels.receipt.cash_rounding'), $sign.number_format(abs((int) $transaction->cash_rounding), 0, ',', '.'), $maxWidth);
        }

        if ($tenders->isNotEmpty()) {
            foreach ($tenders as $tender) {
                $label = match ($tender->method) {
                    'cash' => 'Tunai',
                    'bank_transfer' => 'Transfer Bank',
                    'midtrans' => 'Midtrans',
                    'xendit' => 'Xendit',
                    'qris' => 'QRIS',
                    default => ucfirst(str_replace('_', ' ', $tender->method)),
                };
                $lines[] = $this->leftRight($label, number_format((int) $tender->amount, 0, ',', '.'), $maxWidth);
                if ($tender->method === 'cash' && $tender->change > 0) {
                    $lines[] = $this->leftRight('Kembali', number_format((int) $tender->change, 0, ',', '.'), $maxWidth);
                }
            }
        } elseif ($transaction->payment_method === 'cash' && $transaction->cash > 0) {
            $lines[] = $this->leftRight('Tunai', number_format((int) $transaction->cash, 0, ',', '.'), $maxWidth);
            if (($transaction->change ?? 0) > 0) {
                $lines[] = $this->leftRight('Kembali', number_format((int) $transaction->change, 0, ',', '.'), $maxWidth);
            }
        }

        $lines[] = $this->line($maxWidth);
        if ($transaction->note) {
            foreach (explode("\n", wordwrap($transaction->note, $maxWidth, "\n", true)) as $noteLine) {
                $lines[] = $this->left('Cat: '.$noteLine, $maxWidth);
            }
        }
        $lines[] = $this->center('Terima kasih', $maxWidth);
        $lines[] = $this->center('Barang yang sudah dibeli', $maxWidth);
        $lines[] = $this->center('tidak dapat ditukar/dikembalikan', $maxWidth);
        $lines[] = '';
        $lines[] = '';

        return implode("\n", $lines);
    }

    public function generateReceiptHtml(Transaction $transaction): string
    {
        $text = $this->generateReceiptText($transaction, '80mm');

        return '<pre style="font-family:monospace;font-size:12px;line-height:1.4;width:80mm;margin:0;padding:4mm;">'.e($text).'</pre>';
    }

    /** The receipt for one paid split part: table, "Bagian k dari N", amount, method, change, time and cashier (AC-09). */
    public function generatePartReceiptText(BillSplitPart $part, BillPayment $payment, string $paperSize = '80mm'): string
    {
        $outlet = $payment->outlet ?? $payment->cashierShift?->warehouse?->outlet;
        $storeName = Setting::getForOutlet('store_name', $outlet, 'Toko Anda');
        $storeAddress = Setting::getForOutlet('store_address', $outlet, '');
        $maxWidth = $paperSize === '58mm' ? 32 : 48;
        $split = $part->billSplit;
        $paidAt = $payment->paid_at ? Carbon::parse($payment->paid_at)->format('d/m/Y H:i') : '';
        $methodLabel = match ($payment->method) {
            'cash' => 'Tunai',
            'bank_transfer' => 'Transfer Bank',
            'qris' => 'QRIS',
            default => ucfirst((string) $payment->method),
        };

        $lines = [];
        $lines[] = '';
        $lines[] = $this->center(strtoupper($storeName ?? 'TOKO ANDA'), $maxWidth);
        if ($storeAddress) {
            $lines[] = $this->center($storeAddress, $maxWidth);
        }
        $lines[] = $this->line($maxWidth);
        $lines[] = $this->left('Meja: '.$split->dineTable->name, $maxWidth);
        $lines[] = $this->left("Bagian {$part->position} dari {$split->parts_count}", $maxWidth);
        $lines[] = $this->left('Waktu: '.$paidAt, $maxWidth);
        $lines[] = $this->left('Kasir: '.$payment->cashier->name, $maxWidth);
        $lines[] = $this->line($maxWidth);
        // An equal split has portions, not items; an item split (#428) prints its items instead.
        $items = $part->partItems()->with('transactionDetail.product')->get();
        if ($items->isNotEmpty()) {
            foreach ($items as $item) {
                $lines[] = $this->leftRight(
                    $item->qty.'x '.(optional($item->transactionDetail->product)->title ?? '-'),
                    number_format((int) $item->amount + (int) $item->adjustment, 0, ',', '.'),
                    $maxWidth,
                );
            }

            // BR-4: the part's share of the bill's discount (negative) or its service charge and tax (positive).
            $lines[] = $this->line($maxWidth);
            $lines[] = $this->leftRight(__('pdf/labels.receipt.item_subtotal'), number_format((int) $items->sum('amount'), 0, ',', '.'), $maxWidth);
            $adjustment = (int) $items->sum('adjustment');
            if ($adjustment !== 0) {
                $label = $adjustment < 0 ? __('pdf/labels.receipt.item_discount') : __('pdf/labels.receipt.item_charges');
                $lines[] = $this->leftRight($label, number_format(abs($adjustment), 0, ',', '.'), $maxWidth);
            }
        } else {
            $lines[] = $this->leftRight('Porsi', number_format((int) $payment->amount, 0, ',', '.'), $maxWidth);
        }
        array_push($lines, ...$this->cashRoundingLines($payment, $maxWidth));
        $lines[] = $this->leftRight($methodLabel, number_format((int) $payment->amount, 0, ',', '.'), $maxWidth);
        if (($payment->change ?? 0) > 0) {
            $lines[] = $this->leftRight('Kembali', number_format((int) $payment->change, 0, ',', '.'), $maxWidth);
        }
        $lines[] = $this->line($maxWidth);
        $lines[] = $this->leftRight('TOTAL', number_format((int) $payment->amount, 0, ',', '.'), $maxWidth);
        $lines[] = $this->center('Terima kasih', $maxWidth);
        $lines[] = '';
        $lines[] = '';

        return implode("\n", $lines);
    }

    /** The receipt for one payment of several tables (#430): each table's invoice and amount, then method, change and total. */
    public function generateTogetherReceiptText(BillPayment $payment, string $paperSize = '80mm'): string
    {
        $outlet = $payment->outlet ?? $payment->cashierShift?->warehouse?->outlet;
        $storeName = Setting::getForOutlet('store_name', $outlet, 'Toko Anda');
        $storeAddress = Setting::getForOutlet('store_address', $outlet, '');
        $maxWidth = $paperSize === '58mm' ? 32 : 48;
        $paidAt = $payment->paid_at ? Carbon::parse($payment->paid_at)->format('d/m/Y H:i') : '';
        $methodLabel = match ($payment->method) {
            'cash' => 'Tunai',
            'bank_transfer' => 'Transfer Bank',
            default => ucfirst(str_replace('_', ' ', (string) $payment->method)),
        };

        $lines = [];
        $lines[] = '';
        $lines[] = $this->center(strtoupper($storeName ?? 'TOKO ANDA'), $maxWidth);
        if ($storeAddress) {
            $lines[] = $this->center($storeAddress, $maxWidth);
        }
        $lines[] = $this->line($maxWidth);
        $lines[] = $this->left('Bayar bersama', $maxWidth);
        $lines[] = $this->left('Waktu: '.$paidAt, $maxWidth);
        $lines[] = $this->left('Kasir: '.$payment->cashier->name, $maxWidth);
        $lines[] = $this->line($maxWidth);

        foreach ($payment->allocations()->with('transaction.dineOrder.table')->orderBy('id')->get() as $allocation) {
            $table = $allocation->transaction->dineOrder?->table->name ?? '-';
            $lines[] = $this->left($table.' · '.$allocation->transaction->invoice, $maxWidth);
            $lines[] = $this->left('  '.number_format((int) $allocation->amount, 0, ',', '.'), $maxWidth);
        }

        $lines[] = $this->line($maxWidth);
        array_push($lines, ...$this->cashRoundingLines($payment, $maxWidth));
        $lines[] = $this->leftRight($methodLabel, number_format((int) $payment->amount, 0, ',', '.'), $maxWidth);
        if (($payment->change ?? 0) > 0) {
            $lines[] = $this->leftRight('Kembali', number_format((int) $payment->change, 0, ',', '.'), $maxWidth);
        }
        $lines[] = $this->line($maxWidth);
        $lines[] = $this->leftRight('TOTAL', number_format((int) $payment->amount, 0, ',', '.'), $maxWidth);
        $lines[] = $this->center('Terima kasih', $maxWidth);
        $lines[] = '';
        $lines[] = '';

        return implode("\n", $lines);
    }

    /**
     * A rounded cash ledger payment's cash due and Pembulatan (REQ-010 AC-08); nothing when it was not rounded.
     *
     * @return array<int, string>
     */
    private function cashRoundingLines(BillPayment $payment, int $maxWidth): array
    {
        $rounding = (int) $payment->rounding;
        if ($rounding === 0) {
            return [];
        }

        return [
            $this->leftRight(__('pdf/labels.receipt.cash_due'), number_format((int) $payment->amount + $rounding, 0, ',', '.'), $maxWidth),
            $this->leftRight(__('pdf/labels.receipt.cash_rounding'), ($rounding > 0 ? '+' : '-').number_format(abs($rounding), 0, ',', '.'), $maxWidth),
        ];
    }

    public function generateShiftReportText(CashierShift $shift, string $paperSize = '80mm', string $reportType = 'X'): string
    {
        $outlet = $shift->warehouse?->outlet;
        $storeName = Setting::getForOutlet('store_name', $outlet, 'Toko Anda');
        $storeAddress = Setting::getForOutlet('store_address', $outlet, '');
        $maxWidth = $paperSize === '58mm' ? 32 : 48;
        $isX = $reportType === 'X';

        $lines = [];
        $lines[] = '';
        $lines[] = $this->center(strtoupper($storeName ?? 'TOKO ANDA'), $maxWidth);
        if ($storeAddress) {
            $lines[] = $this->center($storeAddress, $maxWidth);
        }
        $lines[] = $this->line($maxWidth);
        $lines[] = $this->center("LAPORAN {$reportType} — SHIFT #{$shift->id}", $maxWidth);
        $lines[] = $this->line($maxWidth);
        $lines[] = $this->left('Kasir: '.($shift->user?->name ?? '-'), $maxWidth);
        $lines[] = $this->left('Gudang: '.($shift->warehouse?->name ?? '-'), $maxWidth);
        $lines[] = $this->left('Buka: '.($shift->opened_at?->format('d/m/Y H:i') ?? '-'), $maxWidth);

        if ($shift->closed_at) {
            $lines[] = $this->left('Tutup: '.$shift->closed_at->format('d/m/Y H:i'), $maxWidth);
        }

        $lines[] = $this->line($maxWidth);
        $lines[] = $this->leftRight('Penjualan Tunai', number_format((int) $shift->cash_sales_total, 0, ',', '.'), $maxWidth);
        $lines[] = $this->leftRight('Penjualan Non Tunai', number_format((int) $shift->non_cash_sales_total, 0, ',', '.'), $maxWidth);
        $lines[] = $this->leftRight('Retur Tunai', '-'.number_format((int) $shift->cash_refund_total, 0, ',', '.'), $maxWidth);
        $lines[] = $this->leftRight('Retur Non Tunai', '-'.number_format((int) $shift->non_cash_refund_total, 0, ',', '.'), $maxWidth);

        if ((int) $shift->cash_rounding_total !== 0) {
            $sign = $shift->cash_rounding_total > 0 ? '+' : '-';
            $lines[] = $this->leftRight(__('pdf/labels.receipt.shift_cash_rounding'), $sign.number_format(abs((int) $shift->cash_rounding_total), 0, ',', '.'), $maxWidth);
        }

        if ($shift->relationLoaded('cashMovements')) {
            $movements = $shift->cashMovements;
        } else {
            $movements = $shift->cashMovements()->get();
        }

        foreach ($movements as $movement) {
            $label = $movement->type === ShiftCashMovement::TYPE_IN ? 'Kas Masuk' : 'Kas Keluar';
            $lines[] = $this->leftRight($label, number_format((int) $movement->amount, 0, ',', '.'), $maxWidth);
            if ($movement->note) {
                $lines[] = $this->left('  ('.mb_substr($movement->note, 0, $maxWidth - 3).')', $maxWidth);
            }
        }

        $lines[] = $this->line($maxWidth);
        $lines[] = $this->leftRight('Total Transaksi', (string) $shift->transactions_count, $maxWidth);
        $lines[] = $this->leftRight('Total Retur', (string) $shift->sales_returns_count, $maxWidth);
        $lines[] = $this->line($maxWidth);
        $lines[] = $this->leftRight('MODAL AWAL', number_format((int) $shift->opening_cash, 0, ',', '.'), $maxWidth);
        $lines[] = $this->leftRight('EXPECTED CASH', number_format((int) $shift->expected_cash, 0, ',', '.'), $maxWidth);
        if ($shift->unpaid_bills_total > 0) {
            $lines[] = $this->leftRight('BELUM LUNAS', number_format((int) $shift->unpaid_bills_total, 0, ',', '.'), $maxWidth);
        }

        if ($shift->actual_cash !== null) {
            $lines[] = $this->leftRight('KAS FISIK', number_format((int) $shift->actual_cash, 0, ',', '.'), $maxWidth);
            $diffLabel = ($shift->cash_difference ?? 0) === 0
                ? 'SELISIH (BALANCE)'
                : 'SELISIH';
            $lines[] = $this->leftRight($diffLabel, number_format((int) $shift->cash_difference, 0, ',', '.'), $maxWidth);
        }

        $lines[] = $this->line($maxWidth);

        if ($shift->close_notes) {
            $lines[] = $this->left('Catatan: '.mb_substr($shift->close_notes, 0, $maxWidth - 9), $maxWidth);
        }

        $lines[] = $this->center($isX
            ? 'Laporan sementara — shift masih berjalan'
            : 'Laporan akhir penutupan shift',
            $maxWidth);
        $lines[] = $this->center('Dicetak '.now()->format('d/m/Y H:i'), $maxWidth);
        $lines[] = '';
        $lines[] = '';

        return implode("\n", $lines);
    }

    public function generateShiftReportHtml(CashierShift $shift, string $reportType = 'X'): string
    {
        $text = $this->generateShiftReportText($shift, '80mm', $reportType);

        return '<pre style="font-family:monospace;font-size:12px;line-height:1.4;width:80mm;margin:0;padding:4mm;">'.e($text).'</pre>';
    }

    private function center(string $text, int $width): string
    {
        $text = trim($text);
        $len = mb_strlen($text);
        if ($len >= $width) {
            return mb_substr($text, 0, $width);
        }
        $pad = (int) (($width - $len) / 2);

        return str_repeat(' ', max(0, $pad)).$text;
    }

    private function left(string $text, int $width): string
    {
        return mb_substr($text, 0, $width);
    }

    private function leftRight(string $left, string $right, int $width): string
    {
        $left = mb_substr($left, 0, $width - 15);
        $right = mb_substr($right, 0, 14);
        $dots = $width - mb_strlen($left) - mb_strlen($right);
        if ($dots < 1) {
            return $left.' '.$right;
        }

        return $left.str_repeat(' ', $dots).$right;
    }

    private function line(int $width): string
    {
        return str_repeat('-', $width);
    }

    /** "Termasuk PPN 11%" for the PPN inside the prices; no rate when the inclusive lines had more than one (#576). */
    private function includedTaxLabel(Transaction $transaction): string
    {
        $rate = (float) ($transaction->tax_included_rate ?? 0);

        return $rate > 0
            ? 'Termasuk PPN '.rtrim(rtrim(number_format($rate, 2, ',', ''), '0'), ',').'%'
            : 'Termasuk PPN';
    }
}
