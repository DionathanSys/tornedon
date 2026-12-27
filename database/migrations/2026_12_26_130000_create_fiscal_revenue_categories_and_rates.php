<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fiscal_revenue_categories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('code', 30);
            $table->string('name', 120);
            $table->string('item_type', 16);
            $table->string('activity_type', 60);
            $table->string('simples_annex', 4)->nullable();
            $table->string('simples_activity_code', 4)->nullable();
            $table->text('description')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['company_id', 'code']);
        });

        Schema::create('fiscal_effective_rates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('fiscal_revenue_category_id')->constrained()->restrictOnDelete();
            $table->foreignId('fiscal_regime_period_id')->constrained()->restrictOnDelete();
            $table->string('reference_period', 7)->nullable();
            $table->date('valid_from');
            $table->date('valid_until')->nullable();
            foreach (['ibs_rate', 'ibs_state_rate', 'ibs_city_rate', 'cbs_rate', 'icms_rate', 'iss_rate'] as $field) {
                $table->decimal($field, 7, 4)->nullable();
            }
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['fiscal_revenue_category_id', 'valid_from'], 'fiscal_rate_category_start');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fiscal_effective_rates');
        Schema::dropIfExists('fiscal_revenue_categories');
    }
};
