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

    /**
     * The screens page reads seven days; the eighth is slack for the daily run. The oldest row stays: the report
     * takes it as the time minutes were first recorded.
     */
    public function prunable(): Builder
    {
        // shortcut: deleting the outlet that owns the oldest row moves that time forward; store it on its own if that matters.
        return static::where('minute', '<', now()->subDays(8))
            ->whereKeyNot(static::query()->orderBy('minute')->value('id') ?? 0);
    }
}
