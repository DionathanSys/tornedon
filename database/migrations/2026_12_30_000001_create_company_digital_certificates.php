<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('company_digital_certificates', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->string('storage_key');
            $table->text('encrypted_data_key');
            $table->string('key_version', 32);
            $table->string('fingerprint_sha256', 64);
            $table->string('holder_document', 14);
            $table->string('holder_name');
            $table->string('issuer');
            $table->timestamp('valid_from');
            $table->timestamp('valid_until');
            $table->string('status', 40)->index();
            $table->unsignedTinyInteger('integranotas_environment')->nullable();
            $table->string('token_hash', 64)->nullable();
            $table->timestamp('integranotas_synced_at')->nullable();
            $table->timestamp('activated_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('legacy_reference')->nullable();
            $table->string('legacy_file_sha256', 64)->nullable();
            $table->timestamps();
            $table->index(['company_id', 'status']);
        });
        Schema::table('companies', function (Blueprint $table) {
            $table->foreignId('active_digital_certificate_id')->nullable()
                ->constrained('company_digital_certificates')->restrictOnDelete();
        });
        Schema::create('digital_certificate_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->foreignId('certificate_id')->constrained('company_digital_certificates')->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('event', 64);
            $table->string('ip', 45)->nullable();
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('digital_certificate_events');
        Schema::table('companies', fn (Blueprint $table) => $table->dropConstrainedForeignId('active_digital_certificate_id'));
        Schema::dropIfExists('company_digital_certificates');
    }
};
