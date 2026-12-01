<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * REQ-013: an outlet's monthly fixed costs. One row per effective period; nothing is backfilled.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fixed_costs', function (Blueprint $table) {
            $table->id();
            // Restrict: an outlet with cost history is deactivated, never deleted.
            $table->foreignId('outlet_id')->constrained('outlets')->restrictOnDelete();
            $table->string('name', 100);
            $table->unsignedBigInteger('monthly_amount');
            // Months as the 1st of the month; end_month is the last month covered.
            $table->date('start_month');
            $table->date('end_month')->nullable();
            $table->string('status', 12)->default('active');
            $table->string('cancel_reason')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fixed_costs');
    }
};
