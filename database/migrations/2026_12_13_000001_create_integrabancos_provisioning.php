<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('bank_account_connections')->select('company_id', 'bank_id', 'environment')
            ->groupBy('company_id', 'bank_id', 'environment')->havingRaw('COUNT(*) > 1')->exists()) {
            throw new RuntimeException('Existem conexões duplicadas por empresa/banco/ambiente. Revise os vínculos e históricos antes de aplicar a unicidade; nenhum registro foi removido.');
        }

        Schema::create('integra_bancos_integrations', function (Blueprint $table): void {
            $table->id();
            $table->string('environment', 30)->unique();
            $table->text('credentials')->nullable();
            $table->timestamps();
        });
        Schema::create('integra_bancos_issuers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->foreignId('integra_bancos_integration_id')->constrained()->restrictOnDelete();
            $table->json('registration');
            $table->text('credentials')->nullable();
            $table->string('status', 30)->default('pending');
            $table->timestamp('registered_at')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'integra_bancos_integration_id'], 'ib_issuer_company_integration_unique');
        });
        Schema::table('bank_account_connections', function (Blueprint $table): void {
            $table->foreignId('integra_bancos_issuer_id')->nullable()->constrained()->restrictOnDelete();
            $table->unique(['company_id', 'bank_id', 'environment'], 'bank_connection_company_bank_environment_unique');
        });
    }

    public function down(): void
    {
        Schema::table('bank_account_connections', function (Blueprint $table): void {
            $table->dropUnique('bank_connection_company_bank_environment_unique');
            $table->dropConstrainedForeignId('integra_bancos_issuer_id');
        });
        Schema::dropIfExists('integra_bancos_issuers');
        Schema::dropIfExists('integra_bancos_integrations');
    }
};
