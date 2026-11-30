<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('inventory_policies')) {
            Schema::create('inventory_policies', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('company_id')->nullable()->index();
                $table->string('scope_type', 20)->default('GLOBAL'); // GLOBAL, WAREHOUSE, BIN, CATEGORY
                $table->string('scope_id', 100)->nullable();
                $table->string('scope_label', 160)->nullable();
                $table->boolean('allow_negative_stock')->default(false);
                $table->boolean('block_lot_serial_negative')->default(true);
                $table->string('negative_fallback_cost_mode', 30)->default('WEIGHTED_AVG'); // WEIGHTED_AVG, LAST_PURCHASE
                $table->string('default_valuation_method', 30)->default('WEIGHTED_AVERAGE'); // FIFO, WEIGHTED_AVERAGE, STANDARD_COST
                $table->string('gl_posting_mode', 20)->default('AUTO_POST'); // AUTO_POST, DRAFT, DISABLED
                $table->boolean('enforce_period_lock')->default(true);
                $table->decimal('adjustment_approval_threshold', 14, 2)->default(5000.00);
                $table->boolean('is_active')->default(true);
                $table->string('updated_by', 120)->nullable();
                $table->timestamps();

                $table->unique(['company_id', 'scope_type', 'scope_id'], 'inv_policy_scope_uq');
            });
        }

        if (!Schema::hasTable('stock_cost_layers')) {
            Schema::create('stock_cost_layers', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('company_id')->nullable();
                $table->unsignedBigInteger('branch_id')->nullable();
                $table->string('warehouse_id', 64)->nullable();
                $table->string('location_id', 64)->nullable();
                $table->unsignedBigInteger('inventory_item_id')->index();
                $table->string('sku', 100);
                $table->string('valuation_method', 30)->default('WEIGHTED_AVERAGE');
                $table->string('source_doc_type', 60);
                $table->string('source_doc_id', 64);
                $table->string('source_doc_no', 80);
                $table->string('lot_number', 120)->nullable();
                $table->timestamp('received_at');
                $table->decimal('initial_qty', 14, 4);
                $table->decimal('remaining_qty', 14, 4);
                $table->decimal('unit_cost', 14, 4);
                $table->decimal('total_initial_value', 14, 2);
                $table->boolean('is_negative_deficit')->default(false);
                $table->boolean('is_closed')->default(false);
                $table->text('notes')->nullable();
                $table->timestamps();

                $table->index(['inventory_item_id', 'branch_id', 'is_closed', 'received_at'], 'scl_fifo_lookup_idx');
                $table->index(['source_doc_type', 'source_doc_id'], 'scl_source_doc_idx');
            });
        }

        if (!Schema::hasTable('stock_cost_layer_consumptions')) {
            Schema::create('stock_cost_layer_consumptions', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('cost_layer_id')->index();
                $table->unsignedBigInteger('inventory_item_id')->index();
                $table->string('consuming_doc_type', 60);
                $table->string('consuming_doc_id', 64);
                $table->string('consuming_doc_no', 80);
                $table->decimal('consumed_qty', 14, 4);
                $table->decimal('unit_cost', 14, 4);
                $table->decimal('total_cost', 14, 2);
                $table->boolean('is_reversed')->default(false);
                $table->string('reversal_doc_no', 80)->nullable();
                $table->timestamps();

                $table->index(['consuming_doc_type', 'consuming_doc_id'], 'sclc_consuming_doc_idx');
            });
        }

        if (!Schema::hasTable('inventory_document_reversals')) {
            Schema::create('inventory_document_reversals', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('company_id')->nullable();
                $table->unsignedBigInteger('branch_id')->nullable();
                $table->string('original_doc_type', 60);
                $table->string('original_doc_id', 64);
                $table->string('original_doc_no', 80);
                $table->string('reversal_doc_no', 90)->unique();
                $table->date('reversal_date');
                $table->string('reversal_reason', 500);
                $table->decimal('total_qty_reversed', 14, 4)->default(0);
                $table->decimal('total_value_reversed', 14, 2)->default(0);
                $table->string('journal_id', 64)->nullable();
                $table->string('reversed_by', 120);
                $table->timestamp('reversed_at');
                $table->timestamps();

                $table->unique(['original_doc_type', 'original_doc_id'], 'inv_doc_rev_orig_uq');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_document_reversals');
        Schema::dropIfExists('stock_cost_layer_consumptions');
        Schema::dropIfExists('stock_cost_layers');
        Schema::dropIfExists('inventory_policies');
    }
};

