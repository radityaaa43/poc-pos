<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attendance_entries', function (Blueprint $table) {
            $table->id();
            // Restrict: an outlet with entries cannot be deleted (REQ-015 BR-5).
            $table->foreignId('outlet_id')->constrained();
            // No FK on the user columns: users are hard-deleted, and history must neither cascade away nor
            // collapse into one null row. user_name keeps who it was (REQ-015 BR-4).
            $table->unsignedBigInteger('user_id');
            $table->string('user_name');
            $table->timestamp('clock_in_at');
            $table->timestamp('clock_out_at')->nullable();
            // clock | manager: the manager flows (REQ-015 T3) write `manager`.
            $table->string('source', 16)->default('clock');
            $table->timestamp('corrected_at')->nullable();
            $table->unsignedBigInteger('corrected_by')->nullable();
            $table->string('reason', 200)->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->unsignedBigInteger('voided_by')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'clock_out_at']);
            $table->index(['outlet_id', 'clock_in_at']);
            $table->index(['user_id', 'clock_in_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_entries');
    }
};
