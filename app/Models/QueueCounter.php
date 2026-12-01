<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * An outlet's running queue number (REQ-012). `queue_day` stays a plain Y-m-d string: it is compared as one.
 */
class QueueCounter extends Model
{
    protected $fillable = ['outlet_id', 'queue_day', 'last_seq'];

    protected function casts(): array
    {
        return ['outlet_id' => 'integer', 'last_seq' => 'integer'];
    }
}
