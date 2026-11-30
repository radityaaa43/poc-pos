<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bill_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('outlet_id')->nullable()->constrained()->nullOnDelete();
            // The shift that took it.
            $table->foreignId('cashier_shift_id')->constrained();
            $table->foreignId('cashier_id')->constrained('users');
            $table->unsignedBigInteger('amount');
            $table->string('method', 20);
            $table->string('status', 12);
            $table->unsignedBigInteger('cash_received')->nullable();
            $table->unsignedBigInteger('change')->nullable();
            // Cash rounding (#452): signed, filled by REQ-010's builder; the part's amount and allocations never change.
            $table->bigInteger('rounding')->default(0);
            $table->foreignId('bank_account_id')->nullable()->constrained()->nullOnDelete();
            // Gateway fields for #429.
            $table->string('payment_reference')->nullable();
            $table->string('payment_url')->nullable();
            $table->text('qr_string')->nullable();
            $table->unsignedInteger('attempt')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();

            $table->index(['cashier_shift_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bill_payments');
    }
};
