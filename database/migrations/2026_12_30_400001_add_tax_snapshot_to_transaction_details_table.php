<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * #582: the tax type and rate a sale line was charged with, frozen at sale time. Returns and the double-PPN
 * detection read these, so a product edited later can no longer change what a past sale refunds. Existing rows
 * stay NULL (no exact backfill is possible) and read as "before the snapshot": they fall back to the product.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transaction_details', function (Blueprint $table) {
            $table->string('tax_type', 20)->nullable();
            $table->decimal('tax_rate', 5, 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('transaction_details', function (Blueprint $table) {
            $table->dropColumn(['tax_type', 'tax_rate']);
        });
    }
};
