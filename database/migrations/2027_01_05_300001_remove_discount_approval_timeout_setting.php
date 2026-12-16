<?php

use App\Models\Setting;
use Illuminate\Database\Migrations\Migration;

/**
 * #734: nothing reads `discount_approval_timeout`, and a pending approval never times out. A timeout has no agreed
 * behaviour (cancel a sale whose cash is in the drawer, or approve it by itself), so the setting goes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Setting::where('key', 'discount_approval_timeout')->delete();
    }

    public function down(): void
    {
        Setting::set('discount_approval_timeout', '300', 'Timeout approval dalam detik');
    }
};
