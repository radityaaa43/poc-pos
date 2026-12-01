<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One line's rows in an item split part: qty, row gross and row adjustment, frozen at create (#428). */
class BillSplitPartItem extends Model
{
    protected $fillable = [
        'bill_split_part_id',
        'transaction_detail_id',
        'qty',
        'amount',
        'adjustment',
    ];

    protected function casts(): array
    {
        return [
            'bill_split_part_id' => 'integer',
            'transaction_detail_id' => 'integer',
            'qty' => 'integer',
            'amount' => 'integer',
            'adjustment' => 'integer',
        ];
    }

    /** @return BelongsTo<BillSplitPart, $this> */
    public function billSplitPart(): BelongsTo
    {
        return $this->belongsTo(BillSplitPart::class);
    }

    /** @return BelongsTo<TransactionDetail, $this> */
    public function transactionDetail(): BelongsTo
    {
        return $this->belongsTo(TransactionDetail::class);
    }
}
