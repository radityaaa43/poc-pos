<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/**
 * REQ-015 T2: the weekly work schedule, one row per staff member, outlet and WIB date.
 * Also creates the three attendance permissions when the clock-in ticket has not shipped them yet, and grants none.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attendance_rosters', function (Blueprint $table) {
            $table->id();
            // Restrict: an outlet with a schedule is deactivated, never deleted.
            $table->foreignId('outlet_id')->constrained('outlets')->restrictOnDelete();
            // No foreign keys on the two user columns: users are hard-deleted and the schedule keeps the id.
            $table->unsignedBigInteger('user_id');
            $table->string('user_name');
            $table->date('work_date');
            // WIB wall clock; an end earlier than the start means the shift ends the next day.
            $table->time('starts_at');
            $table->time('ends_at');
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'outlet_id', 'work_date'], 'attendance_rosters_staff_day_unique');
            $table->index(['outlet_id', 'work_date'], 'attendance_rosters_outlet_day_index');
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        foreach (['attendance-clock', 'attendance-roster-manage', 'attendance-manage'] as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // The permissions stay: they are harmless and the clock-in ticket may own them.
        Schema::dropIfExists('attendance_rosters');
    }
};
