<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A menu marked sold out at one outlet for one WIB date (REQ-014). MenuSoldOutService alone reads and writes it. */
class MenuSoldOut extends Model
{
    protected $fillable = ['outlet_id', 'product_id', 'sold_out_on', 'marked_by'];

    protected function casts(): array
    {
        return ['sold_out_on' => 'date'];
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
