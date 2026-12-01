<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * REQ-012: the queue number of a counter or takeaway sale. Additive: earlier sales keep NULL, no backfill (AC-31).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            // The outlet, day and running number sit on the order's first sale only; queue_number is the printed text,
            // which each add-on of the order copies.
            $table->foreignId('queue_outlet_id')->nullable()->constrained('outlets')->nullOnDelete();
            $table->date('queue_day')->nullable();
            $table->unsignedInteger('queue_seq')->nullable();
            $table->string('queue_number', 8)->nullable();
            // The database guard: two sales of one outlet and day can never share a running number.
            $table->unique(['queue_outlet_id', 'queue_day', 'queue_seq'], 'transactions_queue_outlet_day_seq_unique');
        });

        // One row per outlet: its current business day and the last running number of that day. Locked at checkout.
        Schema::create('queue_counters', function (Blueprint $table) {
            $table->id();
            $table->foreignId('outlet_id')->unique()->constrained('outlets')->cascadeOnDelete();
            $table->date('queue_day');
            $table->unsignedInteger('last_seq')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('queue_counters');

        // The foreign key goes before the unique index MySQL may be using for it.
        Schema::table('transactions', function (Blueprint $table) {
            $table->dropForeign(['queue_outlet_id']);
            $table->dropUnique('transactions_queue_outlet_day_seq_unique');
            $table->dropColumn(['queue_outlet_id', 'queue_day', 'queue_seq', 'queue_number']);
        });
    }
};
