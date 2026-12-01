<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// REQ-012: an outlet's order-ready screens. Only the sha256 of a screen's link token is stored (#678).
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ready_screens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('outlet_id')->constrained()->cascadeOnDelete();
            $table->string('name', 60);
            $table->string('language', 2);
            $table->char('token_hash', 64)->unique();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            // No unique key on the name: a revoked screen keeps its row, and its name is free again.
            $table->index(['outlet_id', 'revoked_at'], 'ready_screens_outlet_revoked_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ready_screens');
    }
};
