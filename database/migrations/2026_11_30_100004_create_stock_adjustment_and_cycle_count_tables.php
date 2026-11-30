<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('warehouse_locations')) {
            Schema::table('warehouse_locations', function (Blueprint $table) {
                if (!Schema::hasColumn('warehouse_locations', 'is_count_frozen')) {
                    $table->boolean('is_count_frozen')->default(false)->index();
                }
                if (!Schema::hasColumn('warehouse_locations', 'frozen_by_cycle_count_id')) {
                    $table->unsignedBigInteger('frozen_by_cycle_count_id')->nullable()->index();
                }
                if (!Schema::hasColumn('warehouse_locations', 'frozen_at')) {
                    $table->timestamp('frozen_at')->nullable();
                }
            });
        }

        if (Schema::hasTable('item_master')) {
            Schema::table('item_master', function (Blueprint $table) {
                if (!Schema::hasColumn('item_master', 'abc_class')) {
                    $table->string('abc_class', 1)->nullable()->index();
                }
                if (!Schema::hasColumn('item_master', 'abc_last_computed_at')) {
                    $table->timestamp('abc_last_computed_at')->nullable();
                }
            });
        }

        if (!Schema::hasTable('stock_adjustment_reasons')) {
            Schema::create('stock_adjustment_reasons', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('company_id')->nullable()->index();
                $table->string('reason_code', 40);
                $table->string('reason_name', 120);
                $table->string('direction_mode', 20)->default('BOTH');
                $table->string('gl_account_id', 64)->nullable();
                $table->string('gl_account_code', 40)->nullable();
                $table->string('gl_account_name', 180)->nullable();
                $table->boolean('requires_notes')->default(false);
                $table->boolean('is_system')->default(false);
                $table->boolean('is_active')->default(true);
                $table->timestamps();

                $table->unique(['company_id', 'reason_code'], 'uq_adj_reason_company_code');
            });
        }

        if (!Schema::hasTable('stock_adjustments')) {
            Schema::create('stock_adjustments', function (Blueprint $table) {
                $table->id();
                $table->string('adjustment_uuid', 64)->unique();
                $table->string('adjustment_number', 60)->unique();
                $table->unsignedBigInteger('company_id')->nullable()->index();
                $table->unsignedBigInteger('branch_id')->nullable()->index();
                $table->string('warehouse_id', 64)->nullable()->index();
                $table->string('warehouse_name', 180)->nullable();
                $table->date('adjustment_date');
                $table->unsignedBigInteger('reason_id')->nullable()->index();
                $table->string('reason_code', 40);
                $table->string('reason_name', 120);
                $table->string('offset_gl_account_id', 64)->nullable();
                $table->string('offset_gl_account_code', 40)->nullable();
                $table->string('offset_gl_account_name', 180)->nullable();
                $table->unsignedBigInteger('source_cycle_count_id')->nullable()->index();
                $table->string('status', 30)->default('DRAFT')->index();
                $table->boolean('requires_approval')->default(false);
                $table->decimal('approval_threshold_snapshot', 18, 2)->default(5000.00);
                $table->unsignedInteger('total_lines')->default(0);
                $table->decimal('total_abs_value', 18, 2)->default(0);
                $table->decimal('net_value_impact', 18, 2)->default(0);
                $table->string('gl_journal_id', 64)->nullable();
                $table->string('gl_journal_number', 60)->nullable();
                $table->string('reversal_doc_no', 60)->nullable();
                $table->text('notes')->nullable();
                $table->string('created_by', 120)->nullable();
                $table->string('submitted_by', 120)->nullable();
                $table->timestamp('submitted_at')->nullable();
                $table->string('approved_by', 120)->nullable();
                $table->timestamp('approved_at')->nullable();
                $table->text('rejected_reason')->nullable();
                $table->string('posted_by', 120)->nullable();
                $table->timestamp('posted_at')->nullable();
                $table->string('reversed_by', 120)->nullable();
                $table->timestamp('reversed_at')->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('stock_adjustment_items')) {
            Schema::create('stock_adjustment_items', function (Blueprint $table) {
                $table->id();
                $table->foreignId('stock_adjustment_id')
                    ->constrained('stock_adjustments')
                    ->cascadeOnDelete();
                $table->unsignedBigInteger('inventory_item_id')->index();
                $table->string('sku', 100);
                $table->string('item_name', 255);
                $table->string('location_id', 64)->nullable();
                $table->string('location_code', 120)->nullable();
                $table->string('batch_lot_no', 120)->nullable();
                $table->string('uom', 50)->default('PCS');
                $table->decimal('system_qty_snapshot', 18, 4)->default(0);
                $table->decimal('qty_delta', 18, 4);
                $table->decimal('unit_cost', 18, 4)->default(0);
                $table->decimal('total_value', 18, 2);
                $table->string('line_reason_note', 500)->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('cycle_count_sessions')) {
            Schema::create('cycle_count_sessions', function (Blueprint $table) {
                $table->id();
                $table->string('session_uuid', 64)->unique();
                $table->string('count_number', 60)->unique();
                $table->unsignedBigInteger('company_id')->nullable()->index();
                $table->unsignedBigInteger('branch_id')->nullable()->index();
                $table->string('warehouse_id', 64)->nullable()->index();
                $table->string('warehouse_name', 180)->nullable();
                $table->date('count_date');
                $table->string('count_type', 24)->default('CYCLE_ABC');
                $table->string('abc_filter', 10)->nullable();
                $table->boolean('is_blind_count')->default(true);
                $table->boolean('freeze_inventory')->default(true);
                $table->string('status', 30)->default('DRAFT')->index();
                $table->json('frozen_location_ids')->nullable();
                $table->unsignedBigInteger('generated_adjustment_id')->nullable()->index();
                $table->string('generated_adjustment_no', 60)->nullable();
                $table->unsignedInteger('total_items')->default(0);
                $table->unsignedInteger('counted_items')->default(0);
                $table->unsignedInteger('variance_items')->default(0);
                $table->decimal('total_variance_value', 18, 2)->default(0);
                $table->text('notes')->nullable();
                $table->string('created_by', 120)->nullable();
                $table->string('started_by', 120)->nullable();
                $table->timestamp('started_at')->nullable();
                $table->string('submitted_by', 120)->nullable();
                $table->timestamp('submitted_at')->nullable();
                $table->string('approved_by', 120)->nullable();
                $table->timestamp('approved_at')->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('cycle_count_lines')) {
            Schema::create('cycle_count_lines', function (Blueprint $table) {
                $table->id();
                $table->foreignId('cycle_count_session_id')
                    ->constrained('cycle_count_sessions')
                    ->cascadeOnDelete();
                $table->unsignedBigInteger('inventory_item_id')->index();
                $table->string('sku', 100);
                $table->string('item_name', 255);
                $table->string('abc_class', 1)->nullable();
                $table->string('location_id', 64)->nullable();
                $table->string('location_code', 120)->nullable();
                $table->string('batch_lot_no', 120)->nullable();
                $table->string('uom', 50)->default('PCS');
                $table->decimal('system_qty', 18, 4)->default(0);
                $table->decimal('counted_qty', 18, 4)->nullable();
                $table->decimal('variance_qty', 18, 4)->default(0);
                $table->decimal('unit_cost', 18, 4)->default(0);
                $table->decimal('variance_value', 18, 2)->default(0);
                $table->string('counted_by', 120)->nullable();
                $table->timestamp('counted_at')->nullable();
                $table->string('notes', 500)->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('cycle_count_lines');
        Schema::dropIfExists('cycle_count_sessions');
        Schema::dropIfExists('stock_adjustment_items');
        Schema::dropIfExists('stock_adjustments');
        Schema::dropIfExists('stock_adjustment_reasons');

        if (Schema::hasTable('item_master')) {
            Schema::table('item_master', function (Blueprint $table) {
                if (Schema::hasColumn('item_master', 'abc_class')) {
                    try {
                        $table->dropIndex(['abc_class']);
                    } catch (\Throwable $e) {
                    }
                }
                $cols = array_filter(['abc_class', 'abc_last_computed_at'], fn ($c) => Schema::hasColumn('item_master', $c));
                if (!empty($cols)) {
                    $table->dropColumn($cols);
                }
            });
        }

        if (Schema::hasTable('warehouse_locations')) {
            Schema::table('warehouse_locations', function (Blueprint $table) {
                foreach (['is_count_frozen', 'frozen_by_cycle_count_id'] as $idxCol) {
                    if (Schema::hasColumn('warehouse_locations', $idxCol)) {
                        try {
                            $table->dropIndex([$idxCol]);
                        } catch (\Throwable $e) {
                        }
                    }
                }
                $cols = array_filter(['is_count_frozen', 'frozen_by_cycle_count_id', 'frozen_at'], fn ($c) => Schema::hasColumn('warehouse_locations', $c));
                if (!empty($cols)) {
                    $table->dropColumn($cols);
                }
            });
        }
    }
};
