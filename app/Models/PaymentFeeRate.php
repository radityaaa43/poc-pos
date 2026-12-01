<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * The payment-fee rate of one outlet and method from a date on (REQ-013). Rows are only ever added: a new rate never
 * rewrites an old one. `effective_from` stays a plain `Y-m-d` string, so comparing it with a day works the same on
 * SQLite and MySQL.
 */
class PaymentFeeRate extends Model
{
    protected $fillable = [
        'outlet_id',
        'method',
        'rate_percent',
        'fixed_amount',
        'effective_from',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'outlet_id' => 'integer',
            'rate_percent' => 'decimal:2',
            'fixed_amount' => 'integer',
        ];
    }

    /**
     * The rate in force on a day (`Y-m-d`) among the rows of one outlet and method: the newest effective date, then
     * the last saved. Null means no rate yet, so no fee.
     *
     * @param  Collection<int, self>  $rates
     */
    public static function effectiveOn(Collection $rates, string $day): ?self
    {
        return $rates->where('effective_from', '<=', $day)
            ->sortBy([['effective_from', 'desc'], ['id', 'desc']])
            ->first();
    }
}
