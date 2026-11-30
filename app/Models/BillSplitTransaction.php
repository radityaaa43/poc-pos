<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** The bills a split covered when it was made. */
class BillSplitTransaction extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'bill_split_id',
        'transaction_id',
    ];

    protected function casts(): array
    {
        return [
            'bill_split_id' => 'integer',
            'transaction_id' => 'integer',
        ];
    }

    /** @return BelongsTo<BillSplit, $this> */
    public function billSplit(): BelongsTo
    {
        return $this->belongsTo(BillSplit::class);
    }

    /** @return BelongsTo<Transaction, $this> */
    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }
}
