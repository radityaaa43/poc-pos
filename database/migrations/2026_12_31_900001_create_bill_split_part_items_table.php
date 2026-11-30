<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bill_split_part_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bill_split_part_id')->constrained()->cascadeOnDelete();
            $table->foreignId('transaction_detail_id')->constrained();
            $table->unsignedInteger('qty');
            // Row gross (g) and row adjustment (a), frozen at create (#428 §5).
            $table->unsignedBigInteger('amount');
            $table->bigInteger('adjustment');
            $table->timestamps();

            $table->unique(['bill_split_part_id', 'transaction_detail_id']);
            $table->index('transaction_detail_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bill_split_part_items');
    }
};
