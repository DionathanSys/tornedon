<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fiscal_rules', function (Blueprint $table) {
            $table->string('document_type', 8)->default('nfe')->index();
            $table->foreignId('service_id')->nullable()->constrained('services')->restrictOnDelete();
            $table->string('nfse_operation_code', 6)->nullable();
            $table->boolean('nfse_personal_use')->nullable();
            $table->string('operation_nature', 100)->nullable()->change();
            $table->string('cfop', 4)->nullable()->change();
            $table->boolean('is_interestadual')->nullable()->default(false)->change();
        });
        foreach (['service_orders', 'fiscal_documents'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->date('service_provided_at')->nullable();
                $table->date('competence_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (DB::table('fiscal_rules')->where('document_type', 'nfse')->exists()) {
            throw new RuntimeException('Existem regras NFS-e. Revise os dados antes de reverter a estrutura; não convertê-las em regras NF-e.');
        }
        foreach (['service_orders', 'fiscal_documents'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn(['service_provided_at', 'competence_at']));
        }
        Schema::table('fiscal_rules', function (Blueprint $table) {
            $table->dropConstrainedForeignId('service_id');
            $table->dropColumn(['document_type', 'nfse_operation_code', 'nfse_personal_use']);
            $table->string('operation_nature', 100)->nullable(false)->change();
            $table->string('cfop', 4)->nullable(false)->change();
            $table->boolean('is_interestadual')->nullable(false)->default(false)->change();
        });
    }
};
