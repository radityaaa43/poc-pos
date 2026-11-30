<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * REQ-008 success metric "Nilai baris" needs the day a modifier was first set up on a menu; the pivot has no
     * timestamps. Nullable, so links made before this release stay NULL and the report skips them (BR-6).
     */
    public function up(): void
    {
        Schema::table('product_modifier_group', function (Blueprint $table) {
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::table('product_modifier_group', function (Blueprint $table) {
            $table->dropTimestamps();
        });
    }
};
