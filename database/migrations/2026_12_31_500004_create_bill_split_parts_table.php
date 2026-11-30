<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bill_split_parts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bill_split_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('position');
            $table->unsignedBigInteger('amount');
            $table->string('status', 12)->default('unpaid');
            $table->foreignId('bill_payment_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->unique(['bill_split_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bill_split_parts');
    }
};
