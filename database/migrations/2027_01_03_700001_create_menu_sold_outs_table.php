<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('menu_sold_outs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('outlet_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            // The WIB date the mark holds for: the next day it matches nothing, so no job clears it (REQ-014).
            $table->date('sold_out_on');
            $table->foreignId('marked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            // This column order also serves "every mark at this outlet today".
            $table->unique(['outlet_id', 'sold_out_on', 'product_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('menu_sold_outs');
    }
};
