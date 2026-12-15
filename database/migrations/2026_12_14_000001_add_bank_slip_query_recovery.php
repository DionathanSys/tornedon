<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bank_slips', function (Blueprint $table): void {
            $table->timestamp('next_query_at')->nullable();
            $table->timestamp('last_query_attempt_at')->nullable();
            $table->unsignedInteger('recovery_attempts')->default(0);
            $table->timestamp('recovery_exhausted_at')->nullable();
            $table->index(['status', 'recovery_exhausted_at', 'next_query_at'], 'bank_slips_recovery_due_index');
        });
    }

    public function down(): void
    {
        Schema::table('bank_slips', function (Blueprint $table): void {
            $table->dropIndex('bank_slips_recovery_due_index');
            $table->dropColumn(['next_query_at', 'last_query_attempt_at', 'recovery_attempts', 'recovery_exhausted_at']);
        });
    }
};
