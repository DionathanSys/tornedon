<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('service_order_pdf_exports', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('status', 32)->default('pending')->index();
            $table->json('order_ids');
            $table->unsignedTinyInteger('orders_per_pdf')->default(25);
            $table->boolean('include_service_photos')->default(false);
            $table->unsignedInteger('total_parts');
            $table->string('zip_path')->nullable();
            $table->timestamp('download_expires_at')->nullable()->index();
            $table->text('error_message')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('service_order_pdf_exports');
    }
};
