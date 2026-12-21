<?php

namespace Tests\Feature\Models;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class BankStatementImportRunLinesMigrationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'migration_test',
            'database.connections.migration_test' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'foreign_key_constraints' => true,
            ],
        ]);

        Schema::create('bank_statement_import_runs', function (Blueprint $table) {
            $table->id();
        });
        Schema::create('bank_statement_lines', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('financial_account_id');
            $table->string('transaction_key');
        });
    }

    protected function tearDown(): void
    {
        DB::purge('migration_test');

        parent::tearDown();
    }

    public function test_it_can_run_twice_and_roll_back(): void
    {
        $migration = $this->migration();
        $migration->up();
        $migration->up();

        $this->assertTrue(Schema::hasIndex('bank_statement_lines', 'bsl_account_transaction_key_idx'));
        $this->assertTrue(Schema::hasIndex('bank_statement_import_run_lines', 'bsirl_run_line_unique', 'unique'));
        $this->assertCount(2, Schema::getForeignKeys('bank_statement_import_run_lines'));

        $migration->down();
        $migration->down();

        $this->assertFalse(Schema::hasTable('bank_statement_import_run_lines'));
        $this->assertFalse(Schema::hasIndex('bank_statement_lines', 'bsl_account_transaction_key_idx'));
    }

    public function test_it_resumes_after_the_account_index_was_created(): void
    {
        $this->createAccountIndex();

        $this->migration()->up();

        $this->assertTrue(Schema::hasTable('bank_statement_import_run_lines'));
        $this->assertCount(2, Schema::getForeignKeys('bank_statement_import_run_lines'));
    }

    public function test_it_repairs_a_partial_table_preserving_data_and_enforcing_constraints(): void
    {
        $this->createAccountIndex();
        Schema::create('bank_statement_import_run_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bank_statement_import_run_id');
            $table->foreignId('bank_statement_line_id');
        });
        DB::table('bank_statement_import_runs')->insert(['id' => 1]);
        DB::table('bank_statement_lines')->insert([
            'id' => 1, 'financial_account_id' => 1, 'transaction_key' => 'test',
        ]);
        $link = ['bank_statement_import_run_id' => 1, 'bank_statement_line_id' => 1];
        DB::table('bank_statement_import_run_lines')->insert($link);

        $this->migration()->up();

        $this->assertDatabaseHas('bank_statement_import_run_lines', $link);
        $this->assertCount(2, Schema::getForeignKeys('bank_statement_import_run_lines'));

        DB::table('bank_statement_import_runs')->where('id', 1)->delete();
        $this->assertDatabaseCount('bank_statement_import_run_lines', 0);

        $this->expectException(QueryException::class);
        DB::table('bank_statement_import_run_lines')->insert($link);
    }

    private function createAccountIndex(): void
    {
        Schema::table('bank_statement_lines', function (Blueprint $table) {
            $table->index(['financial_account_id', 'transaction_key'], 'bsl_account_transaction_key_idx');
        });
    }

    private function migration(): Migration
    {
        return require database_path('migrations/2026_12_15_000002_create_bank_statement_import_run_lines_table.php');
    }
}
