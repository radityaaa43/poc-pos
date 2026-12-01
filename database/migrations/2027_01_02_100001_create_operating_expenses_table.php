<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // #685 (REQ-013): daily operating expenses of an outlet. A record is never edited or deleted, only voided (#674).
        Schema::create('operating_expenses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('outlet_id')->constrained()->restrictOnDelete();
            $table->string('category', 30);
            // The business day the user typed: a DATE, so no time zone can move it.
            $table->date('expense_date');
            $table->unsignedBigInteger('amount');
            $table->string('note')->nullable();
            $table->string('status', 20);
            $table->string('client_key', 36)->unique();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
            // The day the void lands in: its month gets the reversal.
            $table->date('voided_on')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->string('void_reason', 500)->nullable();
            $table->timestamps();

            $table->index(['outlet_id', 'expense_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('operating_expenses');
    }
};
