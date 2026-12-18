<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->string('pricing_method')->default('markup');
            $table->json('pricing_settings')->nullable();
        });
        Schema::table('fiscal_documents', function (Blueprint $table) {
            $table->json('acquisition_costs')->nullable();
        });
        Schema::table('requisition_items', function (Blueprint $table) {
            $table->json('pricing_snapshot')->nullable();
        });
        Schema::create('acquisition_cost_adjustments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->foreignId('fiscal_document_id')->constrained()->restrictOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->foreignId('entry_movement_id')->constrained('stock_movements')->restrictOnDelete();
            $table->foreignId('adjustment_movement_id')->nullable()->constrained('stock_movements')->restrictOnDelete();
            $table->uuid('request_key');
            $table->bigInteger('amount');
            $table->bigInteger('inventory_amount');
            $table->bigInteger('consumed_amount');
            $table->string('reason', 500);
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['company_id', 'request_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('acquisition_cost_adjustments');
        Schema::table('requisition_items', fn (Blueprint $table) => $table->dropColumn('pricing_snapshot'));
        Schema::table('fiscal_documents', fn (Blueprint $table) => $table->dropColumn('acquisition_costs'));
        Schema::table('products', fn (Blueprint $table) => $table->dropColumn(['pricing_method', 'pricing_settings']));
    }
};
