<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cash rounding (Pembulatan, REQ-010): the difference between the sale value and the cash handed over, kept apart
 * from it. Signed, because a payment can round down too; the sale's own totals never move.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            if (! Schema::hasColumn('transactions', 'cash_rounding')) {
                $table->bigInteger('cash_rounding')->default(0)->after('change');
            }
        });

        Schema::table('transaction_tenders', function (Blueprint $table) {
            if (! Schema::hasColumn('transaction_tenders', 'rounding')) {
                $table->bigInteger('rounding')->default(0)->after('change');
            }
        });

        Schema::table('cashier_shifts', function (Blueprint $table) {
            if (! Schema::hasColumn('cashier_shifts', 'cash_rounding_total')) {
                $table->bigInteger('cash_rounding_total')->default(0)->after('cash_out_total');
            }
        });
    }

    public function down(): void
    {
        Schema::table('cashier_shifts', function (Blueprint $table) {
            if (Schema::hasColumn('cashier_shifts', 'cash_rounding_total')) {
                $table->dropColumn('cash_rounding_total');
            }
        });

        Schema::table('transaction_tenders', function (Blueprint $table) {
            if (Schema::hasColumn('transaction_tenders', 'rounding')) {
                $table->dropColumn('rounding');
            }
        });

        Schema::table('transactions', function (Blueprint $table) {
            if (Schema::hasColumn('transactions', 'cash_rounding')) {
                $table->dropColumn('cash_rounding');
            }
        });
    }
};
