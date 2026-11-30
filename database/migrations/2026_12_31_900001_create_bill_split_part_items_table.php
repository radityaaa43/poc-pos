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

            // An explicit short name: MySQL refuses the generated 71-character identifier (SQLite accepts it).
            $table->unique(['bill_split_part_id', 'transaction_detail_id'], 'bill_split_part_items_part_detail_unique');
            $table->index('transaction_detail_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bill_split_part_items');
    }
};
