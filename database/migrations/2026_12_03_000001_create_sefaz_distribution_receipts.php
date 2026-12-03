<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sefaz_distribution_nsus', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->string('nsu', 15);
            $table->foreignId('sefaz_distribution_document_id')->nullable()->constrained('sefaz_distribution_documents', indexName: 'sdn_document_fk')->restrictOnDelete();
            $table->string('schema')->nullable();
            $table->string('query_status')->default('received');
            $table->timestamp('query_requested_at')->nullable();
            $table->timestamp('queried_at')->nullable();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('last_error')->nullable();
            $table->string('raw_response_path')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'nsu'], 'sdn_company_nsu_unique');
        });
        Schema::create('sefaz_distribution_receipts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->foreignId('sefaz_distribution_nsu_id')->nullable()->constrained('sefaz_distribution_nsus', indexName: 'sdr_nsu_fk')->restrictOnDelete();
            $table->foreignId('sefaz_distribution_document_id')->nullable()->constrained('sefaz_distribution_documents', indexName: 'sdr_document_fk')->restrictOnDelete();
            $table->string('nsu', 15)->nullable();
            $table->string('schema');
            $table->string('document_key', 44)->nullable();
            $table->string('xml_hash', 64);
            $table->string('fingerprint', 64);
            $table->string('xml_path');
            $table->string('raw_response_path')->nullable();
            $table->string('status');
            $table->text('error')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'fingerprint'], 'sdr_company_fingerprint_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sefaz_distribution_receipts');
        Schema::dropIfExists('sefaz_distribution_nsus');
    }
};
