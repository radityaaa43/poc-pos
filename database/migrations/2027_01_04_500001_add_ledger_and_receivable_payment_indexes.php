<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** REQ-013 (#676): the payment-fee line reads table-bill and receivable payments by the day they were paid. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bill_payments', function (Blueprint $table) {
            $table->index(['status', 'paid_at'], 'bill_payments_status_paid_at_index');
        });
        Schema::table('receivable_payments', function (Blueprint $table) {
            $table->index('paid_at', 'receivable_payments_paid_at_index');
        });
    }

    public function down(): void
    {
        Schema::table('bill_payments', function (Blueprint $table) {
            $table->dropIndex('bill_payments_status_paid_at_index');
        });
        Schema::table('receivable_payments', function (Blueprint $table) {
            $table->dropIndex('receivable_payments_paid_at_index');
        });
    }
};
