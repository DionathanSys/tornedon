<?php

use App\Enum\Tax\FiscalActivity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fiscal_revenue_categories', fn (Blueprint $table) => $table->string('activity_scope', 32)->nullable());
        Schema::table('fiscal_profiles', function (Blueprint $table) {
            foreach (FiscalActivity::cases() as $activity) {
                $table->foreignId($activity->profileField())->nullable()->constrained('fiscal_revenue_categories')->restrictOnDelete();
            }
        });
        foreach (['products', 'services'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->foreignId('fiscal_revenue_category_id')->nullable()->constrained()->restrictOnDelete();
                $table->string('ibs_cbs_classification_code', 6)->nullable();
            });
        }
        Schema::table('products', fn (Blueprint $table) => $table->string('fiscal_activity', 32)->nullable());
        Schema::table('services', fn (Blueprint $table) => $table->string('ibs_cbs_operation_code', 6)->nullable());
    }

    public function down(): void
    {
        Schema::table('services', fn (Blueprint $table) => $table->dropColumn('ibs_cbs_operation_code'));
        Schema::table('products', fn (Blueprint $table) => $table->dropColumn('fiscal_activity'));
        foreach (['products', 'services'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropConstrainedForeignId('fiscal_revenue_category_id');
                $table->dropColumn('ibs_cbs_classification_code');
            });
        }
        Schema::table('fiscal_profiles', function (Blueprint $table) {
            foreach (FiscalActivity::cases() as $activity) {
                $table->dropConstrainedForeignId($activity->profileField());
            }
        });
        Schema::table('fiscal_revenue_categories', fn (Blueprint $table) => $table->dropColumn('activity_scope'));
    }
};
