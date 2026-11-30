<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * #611: the PPN a return gives back from the tax-inclusive prices it returned. Kept apart from `tax_refunded`
 * (which is PPN added on top and is part of the refund amount). NULL means the return was completed before
 * this release and gave no included PPN back; no old row is rewritten.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales_returns', function (Blueprint $table) {
            $table->unsignedBigInteger('tax_included_refunded')->nullable()->after('tax_refunded');
        });
    }

    public function down(): void
    {
        Schema::table('sales_returns', function (Blueprint $table) {
            $table->dropColumn('tax_included_refunded');
        });
    }
};
