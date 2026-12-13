<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One staff member's shift at an outlet on a WIB date (REQ-015). `starts_at` and `ends_at` are wall-clock times;
 * `user_id` and `updated_by` carry no foreign key, so a deleted user leaves the row behind.
 *
 * @property string $starts_at
 * @property string $ends_at
 */
class AttendanceRoster extends Model
{
    protected $fillable = ['outlet_id', 'user_id', 'user_name', 'work_date', 'starts_at', 'ends_at', 'updated_by'];

    protected function casts(): array
    {
        // work_date stays a plain Y-m-d string: a date cast writes a time part on SQLite and breaks the unique key.
        return ['outlet_id' => 'integer', 'user_id' => 'integer'];
    }

    /** An end earlier than the start is the next day. Both are `H:i:s`, so a string comparison is a time comparison. */
    public function endsNextDay(): bool
    {
        return $this->ends_at < $this->starts_at;
    }
}
