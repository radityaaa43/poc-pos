<?php

namespace Tests\Feature\Settings;

use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// #734: the discount approval timeout was stored but never read; its removal migration is reversible.
class DiscountApprovalTimeoutMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'migrations/2027_01_05_300001_remove_discount_approval_timeout_setting.php';

    public function test_after_migrating_the_setting_is_absent_and_the_rollback_restores_it(): void
    {
        $this->assertNull(Setting::where('key', 'discount_approval_timeout')->first());

        $migration = require database_path(self::MIGRATION);
        $migration->down();

        $this->assertSame('300', Setting::get('discount_approval_timeout'));

        $migration->up();

        $this->assertNull(Setting::where('key', 'discount_approval_timeout')->first());
    }

    public function test_the_other_discount_approval_settings_stay(): void
    {
        $this->assertNotNull(Setting::where('key', 'discount_approval_threshold')->first());
        $this->assertNotNull(Setting::where('key', 'discount_approval_percent_threshold')->first());
    }
}
