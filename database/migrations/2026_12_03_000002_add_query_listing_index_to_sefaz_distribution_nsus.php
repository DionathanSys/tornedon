<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sefaz_distribution_nsus', function (Blueprint $table): void {
            $table->index(['company_id', 'query_status', 'nsu'], 'sdn_company_query_nsu_idx');
        });
    }

    public function down(): void
    {
        Schema::table('sefaz_distribution_nsus', function (Blueprint $table): void {
            $table->dropIndex('sdn_company_query_nsu_idx');
        });
    }
};
