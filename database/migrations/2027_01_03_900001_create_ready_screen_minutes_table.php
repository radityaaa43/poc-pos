<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per outlet per minute in which an order-ready screen was connected (REQ-012). No viewer data.
        Schema::create('ready_screen_minutes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('outlet_id')->constrained()->cascadeOnDelete();
            // dateTime, not timestamp: MySQL would give the first timestamp column an automatic default.
            $table->dateTime('minute');
            $table->unique(['outlet_id', 'minute']);
            // The daily prune and the report's first recorded minute read by minute alone.
            $table->index('minute');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ready_screen_minutes');
    }
};
