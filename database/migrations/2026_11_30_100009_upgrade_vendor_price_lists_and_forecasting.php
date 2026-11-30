<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('vendor_price_lists')) {
            Schema::table('vendor_price_lists', function (Blueprint $table) {
                if (!Schema::hasColumn('vendor_price_lists', 'price_tiers')) {
                    $table->json('price_tiers')->nullable()->after('unit_price');
                }
                if (!Schema::hasColumn('vendor_price_lists', 'lead_time_std_days')) {
                    $table->decimal('lead_time_std_days', 6, 2)->default(0.00)->after('lead_time_days');
                }
            });
        }

        if (!Schema::hasTable('demand_forecast_runs')) {
            Schema::create('demand_forecast_runs', function (Blueprint $table) {
                $table->id();
                $table->uuid('run_uuid')->unique();
                $table->string('run_number', 64)->unique();
                $table->unsignedBigInteger('company_id')->nullable()->index();
                $table->unsignedBigInteger('branch_id')->nullable()->index();
                $table->unsignedInteger('lookback_days')->default(90);
                $table->unsignedInteger('horizon_days')->default(30);
                $table->decimal('service_level_z', 6, 3)->default(1.650);
                $table->decimal('seasonality_factor', 6, 3)->default(1.000);
                $table->unsignedInteger('total_skus_analyzed')->default(0);
                $table->decimal('total_suggested_purchase_value', 18, 2)->default(0);
                $table->unsignedInteger('bom_raw_materials_count')->default(0);
                $table->json('summary_json')->nullable();
                $table->string('created_by', 120)->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('demand_forecast_runs');

        if (Schema::hasTable('vendor_price_lists')) {
            Schema::table('vendor_price_lists', function (Blueprint $table) {
                if (Schema::hasColumn('vendor_price_lists', 'lead_time_std_days')) {
                    $table->dropColumn('lead_time_std_days');
                }
                if (Schema::hasColumn('vendor_price_lists', 'price_tiers')) {
                    $table->dropColumn('price_tiers');
                }
            });
        }
    }
};

