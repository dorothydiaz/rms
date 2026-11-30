<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('opening_stock_batches')) {
            Schema::create('opening_stock_batches', function (Blueprint $table) {
                $table->id();
                $table->string('batch_uuid', 64)->unique();
                $table->string('batch_number', 60)->unique();
                $table->unsignedBigInteger('company_id')->nullable()->index();
                $table->unsignedBigInteger('branch_id')->nullable()->index();
                $table->string('warehouse_id', 64)->nullable()->index();
                $table->string('warehouse_name', 180)->nullable();
                $table->date('cutover_date');
                $table->string('status', 24)->default('DRAFT')->index();
                $table->string('offset_gl_account_id', 64)->nullable();
                $table->string('offset_gl_account_code', 40)->nullable();
                $table->string('offset_gl_account_name', 180)->nullable();
                $table->string('gl_journal_id', 64)->nullable();
                $table->string('gl_journal_number', 60)->nullable();
                $table->string('reversal_doc_no', 60)->nullable();
                $table->unsignedInteger('total_lines')->default(0);
                $table->decimal('total_quantity', 18, 4)->default(0);
                $table->decimal('total_value', 18, 2)->default(0);
                $table->text('notes')->nullable();
                $table->string('created_by', 120)->nullable();
                $table->string('posted_by', 120)->nullable();
                $table->timestamp('posted_at')->nullable();
                $table->string('reversed_by', 120)->nullable();
                $table->timestamp('reversed_at')->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('opening_stock_lines')) {
            Schema::create('opening_stock_lines', function (Blueprint $table) {
                $table->id();
                $table->foreignId('opening_stock_batch_id')
                    ->constrained('opening_stock_batches')
                    ->cascadeOnDelete();
                $table->unsignedBigInteger('inventory_item_id')->index();
                $table->string('sku', 100);
                $table->string('item_name', 255);
                $table->string('warehouse_id', 64)->nullable();
                $table->string('location_id', 64)->nullable();
                $table->string('location_code', 120)->nullable();
                $table->string('batch_lot_no', 120)->nullable();
                $table->string('serial_no', 120)->nullable();
                $table->date('expiry_date')->nullable();
                $table->string('uom', 50)->default('PCS');
                $table->decimal('quantity', 18, 4);
                $table->decimal('unit_cost', 18, 4);
                $table->decimal('total_value', 18, 2);
                $table->string('notes', 500)->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('vendor_price_lists')) {
            Schema::create('vendor_price_lists', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('vendor_id')->nullable()->index();
                $table->string('vendor_code', 80)->index();
                $table->string('vendor_name', 255);
                $table->unsignedBigInteger('inventory_item_id')->nullable()->index();
                $table->string('sku', 100)->index();
                $table->string('uom', 50)->default('PCS');
                $table->decimal('unit_price', 18, 4)->default(0);
                $table->string('currency_code', 10)->default('PHP');
                $table->decimal('moq', 18, 4)->default(1);
                $table->unsignedInteger('lead_time_days')->default(3);
                $table->unsignedInteger('rank_priority')->default(1);
                $table->date('effective_from')->nullable();
                $table->date('effective_to')->nullable();
                $table->boolean('is_active')->default(true);
                $table->string('notes', 500)->nullable();
                $table->timestamps();

                $table->unique(['vendor_code', 'sku', 'uom'], 'uq_vpl_vendor_sku_uom');
            });
        }

        if (!Schema::hasTable('inventory_import_logs')) {
            Schema::create('inventory_import_logs', function (Blueprint $table) {
                $table->id();
                $table->string('import_uuid', 64)->unique();
                $table->unsignedBigInteger('company_id')->nullable();
                $table->unsignedBigInteger('branch_id')->nullable();
                $table->string('entity_type', 50)->index();
                $table->string('file_name', 255)->nullable();
                $table->string('mode', 20)->default('COMMIT');
                $table->string('status', 30)->default('COMPLETED');
                $table->unsignedInteger('total_rows')->default(0);
                $table->unsignedInteger('created_count')->default(0);
                $table->unsignedInteger('updated_count')->default(0);
                $table->unsignedInteger('skipped_count')->default(0);
                $table->unsignedInteger('error_count')->default(0);
                $table->json('error_summary')->nullable();
                $table->string('imported_by', 120)->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_import_logs');
        Schema::dropIfExists('vendor_price_lists');
        Schema::dropIfExists('opening_stock_lines');
        Schema::dropIfExists('opening_stock_batches');
    }
};

