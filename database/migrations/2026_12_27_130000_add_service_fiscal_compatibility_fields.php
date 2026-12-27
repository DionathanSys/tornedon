<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('services', function (Blueprint $table) {
            $table->boolean('iss_withheld')->nullable();
            $table->boolean('ibs_cbs_personal_use')->nullable();
        });
        Schema::table('service_orders', fn (Blueprint $table) => $table->string('service_city_code', 7)->nullable());
    }

    public function down(): void
    {
        Schema::table('service_orders', fn (Blueprint $table) => $table->dropColumn('service_city_code'));
        Schema::table('services', fn (Blueprint $table) => $table->dropColumn(['iss_withheld', 'ibs_cbs_personal_use']));
    }
};
