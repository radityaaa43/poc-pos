<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bill_payment_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bill_payment_id')->constrained()->cascadeOnDelete();
            $table->foreignId('transaction_id')->constrained();
            $table->unsignedBigInteger('amount');

            $table->index('transaction_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bill_payment_allocations');
    }
};
