<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bill_splits', function (Blueprint $table) {
            $table->id();
            // Null for a legacy table with no area/outlet; otherwise the cashier's shift outlet.
            $table->foreignId('outlet_id')->nullable()->constrained()->nullOnDelete();
            // Never cascade a split away with its payments: a table can be retired while its money is still owed.
            $table->foreignId('dine_table_id')->constrained('dine_tables')->restrictOnDelete();
            // `equal`; `item` arrives with #428.
            $table->string('type', 10);
            $table->unsignedTinyInteger('parts_count');
            $table->string('status', 12)->default('open');
            $table->foreignId('created_by')->constrained('users');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bill_splits');
    }
};
