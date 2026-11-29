<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLES = [
        'account_payables', 'account_receivables',
        'account_payable_installments', 'account_receivable_installments',
        'account_payable_installment_payments', 'account_receivable_installment_payments',
        'cash_movements', 'financial_accounts',
    ];

    public function up(): void
    {
        foreach (self::TABLES as $name) {
            $hasCreator = Schema::hasColumn($name, 'created_by');
            $hasUpdater = Schema::hasColumn($name, 'updated_by');

            Schema::table($name, function (Blueprint $table) use ($hasCreator, $hasUpdater): void {
                if (! $hasCreator) {
                    $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                }
                if (! $hasUpdater) {
                    $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
                }
                $table->string('created_by_name')->nullable();
                $table->string('updated_by_name')->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table) use ($name): void {
                $table->dropColumn(['created_by_name', 'updated_by_name']);
                if (! in_array($name, ['account_payables', 'account_receivables', 'cash_movements', 'financial_accounts'], true)) {
                    $table->dropConstrainedForeignId('created_by');
                }
                if (! in_array($name, ['cash_movements', 'financial_accounts'], true)) {
                    $table->dropConstrainedForeignId('updated_by');
                }
            });
        }
    }
};
