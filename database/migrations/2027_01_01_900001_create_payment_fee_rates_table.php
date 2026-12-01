<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** REQ-013: payment-fee rates per outlet and method. Insert-only history, so no unique key. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_fee_rates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('outlet_id')->constrained('outlets')->restrictOnDelete();
            $table->string('method', 20);
            $table->decimal('rate_percent', 5, 2);
            $table->unsignedBigInteger('fixed_amount')->default(0);
            $table->date('effective_from');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['outlet_id', 'method', 'effective_from'], 'payment_fee_rates_outlet_method_from_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_fee_rates');
    }
};
