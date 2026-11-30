<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bill_split_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bill_split_id')->constrained()->cascadeOnDelete();
            $table->foreignId('transaction_id')->constrained();
            $table->unique(['bill_split_id', 'transaction_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bill_split_transactions');
    }
};
