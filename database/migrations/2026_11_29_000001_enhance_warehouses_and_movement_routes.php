<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('warehouses')) {
            Schema::table('warehouses', function (Blueprint $table) {
                if (!Schema::hasColumn('warehouses', 'is_default')) {
                    $table->boolean('is_default')->default(false)->after('is_transit_warehouse');
                }
                if (!Schema::hasColumn('warehouses', 'notes')) {
                    $table->text('notes')->nullable()->after('is_default');
                }
            });
        }

        if (Schema::hasTable('warehouse_locations')) {
            Schema::table('warehouse_locations', function (Blueprint $table) {
                if (!Schema::hasColumn('warehouse_locations', 'parent_id')) {
                    $table->string('parent_id')->nullable()->index()->after('warehouse_id');
                }
                if (!Schema::hasColumn('warehouse_locations', 'location_kind')) {
                    $table->string('location_kind')->default('Physical')->after('location_type');
                }
                if (!Schema::hasColumn('warehouse_locations', 'area_type')) {
                    $table->string('area_type')->default('Zone')->after('location_kind');
                }
                if (!Schema::hasColumn('warehouse_locations', 'behavior')) {
                    $table->string('behavior')->default('Storage')->after('area_type');
                }
                if (!Schema::hasColumn('warehouse_locations', 'barcode')) {
                    $table->string('barcode')->nullable()->after('behavior');
                }
                if (!Schema::hasColumn('warehouse_locations', 'is_default')) {
                    $table->boolean('is_default')->default(false)->after('is_quarantine');
                }
            });
        }

        if (!Schema::hasTable('warehouse_movement_routes')) {
            Schema::create('warehouse_movement_routes', function (Blueprint $table) {
                $table->string('id')->primary();
                $table->string('code');
                $table->string('name');
                $table->string('warehouse_id')->index();
                $table->unsignedBigInteger('branch_id')->nullable()->index();
                $table->unsignedBigInteger('company_id')->nullable()->index();
                $table->string('operation_kind');
                $table->string('stock_effect');
                $table->string('route_preset')->default('1-Step Direct');
                $table->json('steps');
                $table->json('categories')->nullable();
                $table->boolean('is_default')->default(false);
                $table->boolean('is_active')->default(true);
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('warehouse_movement_routes');

        if (Schema::hasTable('warehouse_locations')) {
            Schema::table('warehouse_locations', function (Blueprint $table) {
                $cols = array_filter(
                    ['parent_id', 'location_kind', 'area_type', 'behavior', 'barcode', 'is_default'],
                    fn ($col) => Schema::hasColumn('warehouse_locations', $col)
                );
                if (!empty($cols)) {
                    $table->dropColumn($cols);
                }
            });
        }

        if (Schema::hasTable('warehouses')) {
            Schema::table('warehouses', function (Blueprint $table) {
                $cols = array_filter(
                    ['is_default', 'notes'],
                    fn ($col) => Schema::hasColumn('warehouses', $col)
                );
                if (!empty($cols)) {
                    $table->dropColumn($cols);
                }
            });
        }
    }
};

