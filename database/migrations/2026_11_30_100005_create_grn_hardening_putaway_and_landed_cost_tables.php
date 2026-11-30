<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('stock_in_header')) {
            Schema::table('stock_in_header', function (Blueprint $table) {
                if (!Schema::hasColumn('stock_in_header', 'warehouse_id')) {
                    $table->string('warehouse_id', 64)->nullable()->index();
                }
                if (!Schema::hasColumn('stock_in_header', 'gl_journal_id')) {
                    $table->string('gl_journal_id', 64)->nullable();
                }
                if (!Schema::hasColumn('stock_in_header', 'gl_journal_number')) {
                    $table->string('gl_journal_number', 60)->nullable();
                }
                if (!Schema::hasColumn('stock_in_header', 'reversal_doc_no')) {
                    $table->string('reversal_doc_no', 60)->nullable();
                }
                if (!Schema::hasColumn('stock_in_header', 'reversed_by')) {
                    $table->string('reversed_by', 120)->nullable();
                }
                if (!Schema::hasColumn('stock_in_header', 'reversed_at')) {
                    $table->timestamp('reversed_at')->nullable();
                }
                if (!Schema::hasColumn('stock_in_header', 'three_way_match_status')) {
                    $table->string('three_way_match_status', 30)->nullable()->index();
                }
                if (!Schema::hasColumn('stock_in_header', 'landed_cost_allocated_total')) {
                    $table->decimal('landed_cost_allocated_total', 18, 2)->default(0);
                }
            });
        }

        if (Schema::hasTable('stock_in_lines')) {
            Schema::table('stock_in_lines', function (Blueprint $table) {
                if (!Schema::hasColumn('stock_in_lines', 'putaway_location_id')) {
                    $table->string('putaway_location_id', 64)->nullable();
                }
                if (!Schema::hasColumn('stock_in_lines', 'putaway_location_code')) {
                    $table->string('putaway_location_code', 120)->nullable();
                }
                if (!Schema::hasColumn('stock_in_lines', 'putaway_rule_id')) {
                    $table->unsignedBigInteger('putaway_rule_id')->nullable();
                }
                if (!Schema::hasColumn('stock_in_lines', 'allocated_landed_cost')) {
                    $table->decimal('allocated_landed_cost', 18, 2)->default(0);
                }
                if (!Schema::hasColumn('stock_in_lines', 'effective_landed_unit_cost')) {
                    $table->decimal('effective_landed_unit_cost', 18, 4)->nullable();
                }
                if (!Schema::hasColumn('stock_in_lines', 'weight_kg')) {
                    $table->decimal('weight_kg', 12, 4)->nullable();
                }
                if (!Schema::hasColumn('stock_in_lines', 'volume_cbm')) {
                    $table->decimal('volume_cbm', 12, 4)->nullable();
                }
            });
        }

        if (!Schema::hasTable('putaway_rules')) {
            Schema::create('putaway_rules', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('company_id')->nullable()->index();
                $table->string('warehouse_id', 64)->nullable()->index();
                $table->string('rule_name', 140);
                $table->unsignedInteger('priority')->default(10);
                $table->string('match_category', 150)->nullable();
                $table->string('match_inventory_class', 40)->nullable();
                $table->unsignedBigInteger('match_item_id')->nullable()->index();
                $table->boolean('requires_cold_chain')->default(false);
                $table->string('hazard_class', 40)->nullable();
                $table->string('target_location_id', 64);
                $table->string('target_location_code', 120);
                $table->string('target_location_name', 180)->nullable();
                $table->boolean('is_active')->default(true);
                $table->string('notes', 500)->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('landed_cost_vouchers')) {
            Schema::create('landed_cost_vouchers', function (Blueprint $table) {
                $table->id();
                $table->string('voucher_uuid', 64)->unique();
                $table->string('voucher_number', 60)->unique();
                $table->unsignedBigInteger('company_id')->nullable()->index();
                $table->unsignedBigInteger('branch_id')->nullable()->index();
                $table->unsignedBigInteger('goods_receipt_id')->index();
                $table->string('grn_number', 60)->index();
                $table->string('vendor_bill_ref', 120)->nullable();
                $table->date('allocation_date');
                $table->string('allocation_method', 24)->default('BY_VALUE');
                $table->decimal('freight_cost', 18, 2)->default(0);
                $table->decimal('customs_cost', 18, 2)->default(0);
                $table->decimal('insurance_cost', 18, 2)->default(0);
                $table->decimal('handling_cost', 18, 2)->default(0);
                $table->decimal('other_cost', 18, 2)->default(0);
                $table->decimal('total_landed_cost', 18, 2)->default(0);
                $table->decimal('allocated_to_inventory', 18, 2)->default(0);
                $table->decimal('allocated_to_cogs', 18, 2)->default(0);
                $table->string('status', 24)->default('POSTED')->index();
                $table->string('gl_journal_id', 64)->nullable();
                $table->string('gl_journal_number', 60)->nullable();
                $table->string('reversal_doc_no', 60)->nullable();
                $table->text('notes')->nullable();
                $table->string('created_by', 120)->nullable();
                $table->string('reversed_by', 120)->nullable();
                $table->timestamp('reversed_at')->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('landed_cost_allocations')) {
            Schema::create('landed_cost_allocations', function (Blueprint $table) {
                $table->id();
                $table->foreignId('landed_cost_voucher_id')
                    ->constrained('landed_cost_vouchers')
                    ->cascadeOnDelete();
                $table->unsignedBigInteger('goods_receipt_item_id')->index();
                $table->unsignedBigInteger('inventory_item_id')->nullable()->index();
                $table->string('sku', 100);
                $table->string('item_name', 255);
                $table->decimal('basis_value', 18, 4)->default(0);
                $table->decimal('share_percentage', 8, 4)->default(0);
                $table->decimal('allocated_amount', 18, 2)->default(0);
                $table->decimal('inventory_portion', 18, 2)->default(0);
                $table->decimal('cogs_portion', 18, 2)->default(0);
                $table->decimal('accepted_base_qty', 18, 4)->default(0);
                $table->decimal('unit_cost_before', 18, 4)->default(0);
                $table->decimal('unit_cost_after', 18, 4)->default(0);
                $table->unsignedBigInteger('cost_layer_id')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('landed_cost_allocations');
        Schema::dropIfExists('landed_cost_vouchers');
        Schema::dropIfExists('putaway_rules');

        if (Schema::hasTable('stock_in_lines')) {
            Schema::table('stock_in_lines', function (Blueprint $table) {
                $cols = array_filter([
                    'putaway_location_id',
                    'putaway_location_code',
                    'putaway_rule_id',
                    'allocated_landed_cost',
                    'effective_landed_unit_cost',
                    'weight_kg',
                    'volume_cbm',
                ], fn ($c) => Schema::hasColumn('stock_in_lines', $c));
                if (!empty($cols)) {
                    $table->dropColumn($cols);
                }
            });
        }

        if (Schema::hasTable('stock_in_header')) {
            Schema::table('stock_in_header', function (Blueprint $table) {
                foreach (['warehouse_id', 'three_way_match_status'] as $idxCol) {
                    if (Schema::hasColumn('stock_in_header', $idxCol)) {
                        try {
                            $table->dropIndex([$idxCol]);
                        } catch (\Throwable $e) {
                        }
                    }
                }
                $cols = array_filter([
                    'warehouse_id',
                    'gl_journal_id',
                    'gl_journal_number',
                    'reversal_doc_no',
                    'reversed_by',
                    'reversed_at',
                    'three_way_match_status',
                    'landed_cost_allocated_total',
                ], fn ($c) => Schema::hasColumn('stock_in_header', $c));
                if (!empty($cols)) {
                    $table->dropColumn($cols);
                }
            });
        }
    }
};

