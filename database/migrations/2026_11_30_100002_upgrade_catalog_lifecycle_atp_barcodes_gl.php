<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('item_master')) {
            Schema::table('item_master', function (Blueprint $table) {
                if (!Schema::hasColumn('item_master', 'inventory_class')) {
                    $table->string('inventory_class', 30)->default('FINISHED_GOOD');
                }
                if (!Schema::hasColumn('item_master', 'lifecycle_status')) {
                    $table->string('lifecycle_status', 20)->default('ACTIVE')->index();
                }
                if (!Schema::hasColumn('item_master', 'block_purchasing')) {
                    $table->boolean('block_purchasing')->default(false);
                }
                if (!Schema::hasColumn('item_master', 'block_sales')) {
                    $table->boolean('block_sales')->default(false);
                }
                if (!Schema::hasColumn('item_master', 'block_movements')) {
                    $table->boolean('block_movements')->default(false);
                }
                if (!Schema::hasColumn('item_master', 'gl_inventory_account_id')) {
                    $table->string('gl_inventory_account_id', 64)->nullable();
                }
                if (!Schema::hasColumn('item_master', 'gl_cogs_account_id')) {
                    $table->string('gl_cogs_account_id', 64)->nullable();
                }
                if (!Schema::hasColumn('item_master', 'gl_revenue_account_id')) {
                    $table->string('gl_revenue_account_id', 64)->nullable();
                }
                if (!Schema::hasColumn('item_master', 'gl_variance_account_id')) {
                    $table->string('gl_variance_account_id', 64)->nullable();
                }
                if (!Schema::hasColumn('item_master', 'gl_scrap_account_id')) {
                    $table->string('gl_scrap_account_id', 64)->nullable();
                }
            });
        }

        if (Schema::hasTable('item_categories')) {
            Schema::table('item_categories', function (Blueprint $table) {
                if (!Schema::hasColumn('item_categories', 'default_valuation_method')) {
                    $table->string('default_valuation_method', 30)->default('WEIGHTED_AVERAGE');
                }
                if (!Schema::hasColumn('item_categories', 'default_gl_inventory_account_id')) {
                    $table->string('default_gl_inventory_account_id', 64)->nullable();
                }
                if (!Schema::hasColumn('item_categories', 'default_gl_cogs_account_id')) {
                    $table->string('default_gl_cogs_account_id', 64)->nullable();
                }
                if (!Schema::hasColumn('item_categories', 'default_gl_revenue_account_id')) {
                    $table->string('default_gl_revenue_account_id', 64)->nullable();
                }
            });
        }

        if (!Schema::hasTable('item_barcodes')) {
            Schema::create('item_barcodes', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('inventory_item_id')->index();
                $table->string('barcode_value', 120)->unique();
                $table->string('barcode_type', 20)->default('EAN'); // UPC, EAN, INTERNAL, RFID
                $table->string('uom_code', 30)->nullable();
                $table->boolean('is_primary')->default(false);
                $table->string('notes', 255)->nullable();
                $table->timestamps();
            });
        }

        if (Schema::hasTable('branch_stock_balances')) {
            Schema::table('branch_stock_balances', function (Blueprint $table) {
                if (!Schema::hasColumn('branch_stock_balances', 'quarantined_qty')) {
                    $table->decimal('quarantined_qty', 14, 4)->default(0);
                }
                if (!Schema::hasColumn('branch_stock_balances', 'on_order_qty')) {
                    $table->decimal('on_order_qty', 14, 4)->default(0);
                }
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('item_barcodes');
    }
};

