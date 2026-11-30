<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** How much of one ledger payment went to one bill. */
class BillPaymentAllocation extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'bill_payment_id',
        'transaction_id',
        'amount',
    ];

    protected function casts(): array
    {
        return [
            'bill_payment_id' => 'integer',
            'transaction_id' => 'integer',
            'amount' => 'integer',
        ];
    }

    /** @return BelongsTo<BillPayment, $this> */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(BillPayment::class, 'bill_payment_id');
    }

    /** @return BelongsTo<Transaction, $this> */
    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }
}
