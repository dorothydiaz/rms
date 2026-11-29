<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('work_order_header')) {
            Schema::table('work_order_header', function (Blueprint $table) {
                $cols = [
                    'allocation_method' => fn() => $table->string('allocation_method', 24)->default('FIXED_PCT')->after('status'),
                    'execution_mode' => fn() => $table->string('execution_mode', 24)->default('BACKFLUSH')->after('allocation_method'),
                    'work_center' => fn() => $table->string('work_center', 120)->nullable()->after('kitchen_station'),
                    'destination_location_id' => fn() => $table->string('destination_location_id', 64)->nullable()->after('work_center'),
                    'subcontractor_vendor_id' => fn() => $table->unsignedBigInteger('subcontractor_vendor_id')->nullable()->after('destination_location_id'),
                    'byproduct_credit_total' => fn() => $table->decimal('byproduct_credit_total', 14, 2)->default(0)->after('overhead_cost'),
                    'disposal_cost_total' => fn() => $table->decimal('disposal_cost_total', 14, 2)->default(0)->after('byproduct_credit_total'),
                    'net_production_cost' => fn() => $table->decimal('net_production_cost', 14, 2)->default(0)->after('total_production_cost'),
                    'scrap_quantity' => fn() => $table->decimal('scrap_quantity', 12, 4)->default(0)->after('actual_quantity'),
                    'scrap_reason' => fn() => $table->string('scrap_reason', 120)->nullable()->after('scrap_quantity'),
                    'qc_hold_required' => fn() => $table->boolean('qc_hold_required')->default(false)->after('quality_notes'),
                    'qc_status' => fn() => $table->string('qc_status', 24)->default('NONE')->after('qc_hold_required'),
                    'qc_released_at' => fn() => $table->timestamp('qc_released_at')->nullable()->after('qc_status'),
                    'qc_released_by' => fn() => $table->string('qc_released_by', 150)->nullable()->after('qc_released_at'),
                    'qc_metrics' => fn() => $table->text('qc_metrics')->nullable()->after('qc_released_by'),
                    'downtime_minutes' => fn() => $table->integer('downtime_minutes')->default(0)->after('qc_metrics'),
                    'downtime_reason' => fn() => $table->string('downtime_reason', 160)->nullable()->after('downtime_minutes'),
                    'variance_summary' => fn() => $table->text('variance_summary')->nullable()->after('downtime_reason'),
                ];
                foreach ($cols as $col => $def) {
                    if (!Schema::hasColumn('work_order_header', $col)) {
                        $def();
                    }
                }
            });
        }

        if (Schema::hasTable('work_order_components')) {
            Schema::table('work_order_components', function (Blueprint $table) {
                $cols = [
                    'base_uom' => fn() => $table->string('base_uom', 50)->nullable()->after('uom'),
                    'uom_conversion_factor' => fn() => $table->decimal('uom_conversion_factor', 12, 6)->default(1)->after('base_uom'),
                    'variance_qty' => fn() => $table->decimal('variance_qty', 12, 4)->default(0)->after('actual_consumed_qty'),
                    'source_lot_number' => fn() => $table->string('source_lot_number', 120)->nullable()->after('variance_qty'),
                    'variant_sku' => fn() => $table->string('variant_sku', 120)->nullable()->after('source_lot_number'),
                    'variant_name' => fn() => $table->string('variant_name', 160)->nullable()->after('variant_sku'),
                    'variant_group' => fn() => $table->string('variant_group', 80)->nullable()->after('variant_name'),
                    'is_substitute' => fn() => $table->boolean('is_substitute')->default(false)->after('variant_group'),
                    'notes' => fn() => $table->text('notes')->nullable()->after('total_cost'),
                ];
                foreach ($cols as $col => $def) {
                    if (!Schema::hasColumn('work_order_components', $col)) {
                        $def();
                    }
                }
            });
        }

        if (Schema::hasTable('work_order_outputs')) {
            Schema::table('work_order_outputs', function (Blueprint $table) {
                $cols = [
                    'production_order_id' => fn() => $table->unsignedBigInteger('production_order_id')->nullable()->after('work_order_id'),
                    'output_item_id' => fn() => $table->unsignedBigInteger('output_item_id')->nullable()->after('production_order_id'),
                    'sku' => fn() => $table->string('sku', 100)->default('')->after('output_item_id'),
                    'item_name' => fn() => $table->string('item_name', 255)->default('')->after('sku'),
                    'output_type' => fn() => $table->string('output_type', 24)->default('PRIMARY')->after('item_name'),
                    'grade_label' => fn() => $table->string('grade_label', 60)->nullable()->after('output_type'),
                    'expected_quantity' => fn() => $table->decimal('expected_quantity', 12, 4)->default(0)->after('grade_label'),
                    'cost_allocation_pct' => fn() => $table->decimal('cost_allocation_pct', 6, 2)->default(0)->after('output_scrap_quantity'),
                    'salvage_unit_value' => fn() => $table->decimal('salvage_unit_value', 12, 4)->default(0)->after('cost_allocation_pct'),
                    'salvage_credit_total' => fn() => $table->decimal('salvage_credit_total', 14, 2)->default(0)->after('salvage_unit_value'),
                    'disposal_cost' => fn() => $table->decimal('disposal_cost', 14, 2)->default(0)->after('salvage_credit_total'),
                    'allocated_total_cost' => fn() => $table->decimal('allocated_total_cost', 14, 2)->default(0)->after('output_unit_cost'),
                    'disposition' => fn() => $table->string('disposition', 24)->default('INVENTORY')->after('allocated_total_cost'),
                    'scrap_reason_code' => fn() => $table->string('scrap_reason_code', 80)->nullable()->after('disposition'),
                    'qc_status' => fn() => $table->string('qc_status', 24)->default('PASSED')->after('scrap_reason_code'),
                    'qc_metrics' => fn() => $table->text('qc_metrics')->nullable()->after('qc_status'),
                    'expiry_date' => fn() => $table->date('expiry_date')->nullable()->after('qc_metrics'),
                    'catch_weight_kg' => fn() => $table->decimal('catch_weight_kg', 12, 4)->nullable()->after('expiry_date'),
                    'regraded_from_output_id' => fn() => $table->string('regraded_from_output_id', 64)->nullable()->after('catch_weight_kg'),
                ];
                foreach ($cols as $col => $def) {
                    if (!Schema::hasColumn('work_order_outputs', $col)) {
                        $def();
                    }
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('work_order_outputs')) {
            Schema::table('work_order_outputs', function (Blueprint $table) {
                foreach ([
                    'regraded_from_output_id', 'catch_weight_kg', 'expiry_date', 'qc_metrics',
                    'qc_status', 'scrap_reason_code', 'disposition', 'allocated_total_cost',
                    'disposal_cost', 'salvage_credit_total', 'salvage_unit_value', 'cost_allocation_pct',
                    'expected_quantity', 'grade_label', 'output_type', 'item_name', 'sku',
                    'output_item_id', 'production_order_id',
                ] as $col) {
                    if (Schema::hasColumn('work_order_outputs', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }

        if (Schema::hasTable('work_order_components')) {
            Schema::table('work_order_components', function (Blueprint $table) {
                foreach ([
                    'notes', 'is_substitute', 'variant_group', 'variant_name', 'variant_sku',
                    'source_lot_number', 'variance_qty', 'uom_conversion_factor', 'base_uom',
                ] as $col) {
                    if (Schema::hasColumn('work_order_components', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }

        if (Schema::hasTable('work_order_header')) {
            Schema::table('work_order_header', function (Blueprint $table) {
                foreach ([
                    'variance_summary', 'downtime_reason', 'downtime_minutes', 'qc_metrics',
                    'qc_released_by', 'qc_released_at', 'qc_status', 'qc_hold_required',
                    'scrap_reason', 'scrap_quantity', 'net_production_cost', 'disposal_cost_total',
                    'byproduct_credit_total', 'subcontractor_vendor_id', 'destination_location_id',
                    'work_center', 'execution_mode', 'allocation_method',
                ] as $col) {
                    if (Schema::hasColumn('work_order_header', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }
    }
};

