<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // #690: when the sale became paid, for the payment-fee line. No backfill: an older sale reads its created_at.
        Schema::table('transactions', function (Blueprint $table) {
            $table->timestamp('paid_at')->nullable();
            $table->index(['warehouse_id', 'paid_at'], 'transactions_warehouse_paid_at_index');
        });

        Schema::table('transaction_tenders', function (Blueprint $table) {
            $table->index(['payment_status', 'paid_at'], 'transaction_tenders_status_paid_at_index');
        });
    }

    public function down(): void
    {
        Schema::table('transaction_tenders', function (Blueprint $table) {
            $table->dropIndex('transaction_tenders_status_paid_at_index');
        });

        Schema::table('transactions', function (Blueprint $table) {
            // The warehouse_id foreign key keeps its own (warehouse_id, created_at) index, so this one can go first.
            $table->dropIndex('transactions_warehouse_paid_at_index');
            $table->dropColumn('paid_at');
        });
    }
};
