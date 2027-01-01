<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('service_order_items', function (Blueprint $table): void {
            // MoneyCast stores monetary values in cents.
            $table->decimal('unit_cost', 15, 4)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('service_order_items', function (Blueprint $table): void {
            $table->dropColumn('unit_cost');
        });
    }
};
