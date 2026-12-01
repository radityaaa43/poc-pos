<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bill_payments', function (Blueprint $table) {
            // #429: an attempt's row finds its part after a retry; null for cash, transfer (#427) and pay-together (#430) rows.
            $table->foreignId('bill_split_part_id')->nullable()->after('bank_account_id')->constrained('bill_split_parts')->nullOnDelete();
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
            $table->dropConstrainedForeignId('bill_split_part_id');
            $table->dropConstrainedForeignId('confirmed_by');
            $table->dropColumn(['failure_reason', 'refund_flagged_at', 'paid_after_close_at', 'confirmed_at']);
        });
    }
};
