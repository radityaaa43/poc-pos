<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bill_payments', function (Blueprint $table) {
            // #429: a gateway or transfer attempt finds its part; null for cash and pay-together (#430) rows. No foreign
            // key: bill_split_parts.bill_payment_id already points back, and a cycle breaks the demo reset's delete order.
            $table->unsignedBigInteger('bill_split_part_id')->nullable()->after('bank_account_id');
            // The screen says Kedaluwarsa or Gagal: the gateway's reason for a failed charge.
            $table->string('failure_reason', 20)->nullable()->after('status');
            // The "Bayar ganda — refund manual" marker, set once when a payment cannot be booked.
            $table->timestamp('refund_flagged_at')->nullable()->after('paid_at');
            // Paid after its shift closed: the closed recap is a stored snapshot and stays as it was.
            $table->timestamp('paid_after_close_at')->nullable()->after('refund_flagged_at');
            // A bank-transfer part: who confirmed it arrived, and when (plan A1).
            $table->timestamp('confirmed_at')->nullable()->after('paid_after_close_at');
            $table->foreignId('confirmed_by')->nullable()->after('confirmed_at')->constrained('users')->nullOnDelete();
            $table->index(['bill_split_part_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::table('bill_payments', function (Blueprint $table) {
            $table->dropIndex(['bill_split_part_id', 'status']);
            $table->dropConstrainedForeignId('confirmed_by');
            $table->dropColumn(['bill_split_part_id', 'failure_reason', 'refund_flagged_at', 'paid_after_close_at', 'confirmed_at']);
        });
    }
};
