<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class StockOpnameItem extends Model
{
    use HasFactory;

    protected $fillable = [
        'stock_opname_id',
        'product_id',
        'system_stock',
        'physical_stock',
        'difference',
        'adjustment_reason',
    ];

    protected $casts = [
        'id' => 'integer',
        'stock_opname_id' => 'integer',
        'product_id' => 'integer',
        'system_stock' => 'integer',
        'physical_stock' => 'integer',
        'difference' => 'integer',
    ];

    /**
     * The count columns for a counted quantity: the difference against the stock recorded when the item was
     * added, and the reason, dropped when nothing differs. The screen edit and the Excel upload share it.
     *
     * @return array{physical_stock: ?int, difference: ?int, adjustment_reason: ?string}
     */
    public static function countAttributes(int $systemStock, ?int $physicalStock, ?string $reason): array
    {
        $difference = $physicalStock !== null ? $physicalStock - $systemStock : null;

        return [
            'physical_stock' => $physicalStock,
            'difference' => $difference,
            'adjustment_reason' => $difference === 0 ? null : $reason,
        ];
    }

    public function stockOpname()
    {
        return $this->belongsTo(StockOpname::class);
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }
}
