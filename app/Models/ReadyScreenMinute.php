<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;

/** A minute in which an outlet had a connected order-ready screen. */
class ReadyScreenMinute extends Model
{
    use MassPrunable;

    public $timestamps = false;

    protected $fillable = ['outlet_id', 'minute'];

    protected function casts(): array
    {
        return ['minute' => 'datetime'];
    }

    /** The screens page reads seven days; the eighth is slack for the daily run. */
    public function prunable(): Builder
    {
        return static::where('minute', '<', now()->subDays(8));
    }
}
