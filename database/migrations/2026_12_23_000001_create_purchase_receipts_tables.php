<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('purchase_receipts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->foreignId('supplier_id')->constrained('partners')->restrictOnDelete();
            $table->string('order_number', 100);
            $table->date('received_at');
            $table->string('status', 30)->default('draft');
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('confirmed_at')->nullable();
            $table->foreignId('confirmed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('canceled_at')->nullable();
            $table->foreignId('canceled_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('cancellation_reason', 500)->nullable();
            $table->timestamps();
            $table->index(['company_id', 'supplier_id', 'status']);
        });
        Schema::create('purchase_receipt_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('purchase_receipt_id')->constrained()->restrictOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->string('operational_unit', 6);
            $table->decimal('quantity', 15, 3);
            $table->decimal('unit_price', 15, 4);
            $table->decimal('base_quantity', 15, 3)->nullable();
            $table->string('base_unit', 6)->nullable();
            $table->foreignId('stock_movement_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->foreignId('reversal_movement_id')->nullable()->constrained('stock_movements')->restrictOnDelete();
            $table->timestamps();
        });
        Schema::create('purchase_receipt_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('purchase_receipt_item_id')->constrained()->restrictOnDelete();
            $table->foreignId('fiscal_document_id')->constrained()->restrictOnDelete();
            $table->foreignId('fiscal_document_item_id')->constrained()->restrictOnDelete();
            $table->decimal('base_quantity', 15, 3);
            $table->decimal('provisional_amount', 15, 2)->nullable();
            $table->decimal('fiscal_amount', 15, 2)->nullable();
            $table->decimal('cost_difference', 15, 2)->nullable();
            $table->decimal('inventory_amount', 15, 2)->nullable();
            $table->decimal('consumed_amount', 15, 2)->nullable();
            $table->foreignId('adjustment_movement_id')->nullable()->constrained('stock_movements')->restrictOnDelete();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();
            $table->unique(['purchase_receipt_item_id', 'fiscal_document_item_id'], 'receipt_fiscal_item_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('purchase_receipt_allocations');
        Schema::dropIfExists('purchase_receipt_items');
        Schema::dropIfExists('purchase_receipts');
    }
};
