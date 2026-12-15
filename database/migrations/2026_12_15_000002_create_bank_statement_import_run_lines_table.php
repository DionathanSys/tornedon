<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bank_statement_lines', function (Blueprint $table) {
            $table->index(['financial_account_id', 'transaction_key'], 'bsl_account_transaction_key_idx');
        });

        Schema::create('bank_statement_import_run_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bank_statement_import_run_id')->constrained()->cascadeOnDelete();
            $table->foreignId('bank_statement_line_id')->constrained()->cascadeOnDelete();
            $table->unique(['bank_statement_import_run_id', 'bank_statement_line_id'], 'bsirl_run_line_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bank_statement_import_run_lines');

        Schema::table('bank_statement_lines', function (Blueprint $table) {
            $table->dropIndex('bsl_account_transaction_key_idx');
        });
    }
};
