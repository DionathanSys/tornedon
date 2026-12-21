<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasIndex('bank_statement_lines', 'bsl_account_transaction_key_idx')) {
            Schema::table('bank_statement_lines', function (Blueprint $table) {
                $table->index(['financial_account_id', 'transaction_key'], 'bsl_account_transaction_key_idx');
            });
        }

        if (! Schema::hasTable('bank_statement_import_run_lines')) {
            Schema::create('bank_statement_import_run_lines', function (Blueprint $table) {
                $table->id();
                $table->foreignId('bank_statement_import_run_id');
                $table->foreignId('bank_statement_line_id');
            });
        }

        // MySQL DDL is not transactional: a failed attempt may leave the table
        // behind without its constraints. Complete only the missing structures.
        if (! Schema::hasIndex('bank_statement_import_run_lines', 'bsirl_run_line_unique')) {
            Schema::table('bank_statement_import_run_lines', function (Blueprint $table) {
                $table->unique(['bank_statement_import_run_id', 'bank_statement_line_id'], 'bsirl_run_line_unique');
            });
        }

        foreach ([
            'bank_statement_import_run_id' => ['bank_statement_import_runs', 'bsirl_run_fk'],
            'bank_statement_line_id' => ['bank_statement_lines', 'bsirl_line_fk'],
        ] as $column => [$referencedTable, $name]) {
            $exists = collect(Schema::getForeignKeys('bank_statement_import_run_lines'))
                ->contains(fn (array $foreignKey): bool => $foreignKey['columns'] === [$column]);

            if (! $exists) {
                Schema::table('bank_statement_import_run_lines', function (Blueprint $table) use ($column, $referencedTable, $name) {
                    $table->foreign($column, $name)->references('id')->on($referencedTable)->cascadeOnDelete();
                });
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('bank_statement_import_run_lines');

        if (Schema::hasIndex('bank_statement_lines', 'bsl_account_transaction_key_idx')) {
            Schema::table('bank_statement_lines', function (Blueprint $table) {
                $table->dropIndex('bsl_account_transaction_key_idx');
            });
        }
    }
};
