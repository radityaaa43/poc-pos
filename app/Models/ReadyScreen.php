<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One order-ready screen of an outlet (REQ-012). Its link token is shown once and only its hash is kept.
 *
 * @property Carbon|null $last_seen_at
 * @property Carbon|null $revoked_at
 */
class ReadyScreen extends Model
{
    protected $fillable = ['outlet_id', 'name', 'language', 'token_hash', 'last_seen_at', 'revoked_at', 'created_by'];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return [
            'last_seen_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Outlet, $this> */
    public function outlet(): BelongsTo
    {
        return $this->belongsTo(Outlet::class);
    }
}
