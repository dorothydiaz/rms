<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('inventory_returns')) {
            Schema::create('inventory_returns', function (Blueprint $table) {
                $table->id();
                $table->uuid('return_uuid')->unique();
                $table->string('return_number', 64)->unique();
                $table->string('return_type', 20)->index(); // CUSTOMER_RMA | VENDOR_RTV
                $table->string('status', 20)->default('DRAFT')->index(); // DRAFT | QUARANTINE | POSTED | CANCELLED
                $table->unsignedBigInteger('company_id')->nullable()->index();
                $table->unsignedBigInteger('branch_id')->nullable()->index();
                $table->uuid('warehouse_id')->nullable()->index();

                // Customer RMA references
                $table->uuid('customer_id')->nullable()->index();
                $table->string('customer_name', 255)->nullable();
                $table->unsignedBigInteger('sales_order_id')->nullable();
                $table->uuid('sales_invoice_id')->nullable();
                $table->string('invoice_number', 64)->nullable();

                // Vendor RTV references
                $table->unsignedBigInteger('vendor_id')->nullable();
                $table->string('vendor_code', 64)->nullable();
                $table->string('vendor_name', 255)->nullable();
                $table->unsignedBigInteger('purchase_order_id')->nullable();
                $table->unsignedBigInteger('goods_receipt_id')->nullable();
                $table->string('grn_number', 64)->nullable();

                // Totals & Financial Memo Link
                $table->decimal('total_qty', 18, 4)->default(0);
                $table->decimal('total_cost_value', 18, 2)->default(0);
                $table->decimal('total_credit_debit_amount', 18, 2)->default(0);
                $table->uuid('accounting_memo_id')->nullable()->index();
                $table->string('accounting_memo_number', 64)->nullable();
                $table->uuid('journal_id')->nullable()->index();

                $table->string('reason_summary', 255)->nullable();
                $table->text('notes')->nullable();
                $table->string('created_by', 120)->nullable();
                $table->string('inspected_by', 120)->nullable();
                $table->timestamp('inspected_at')->nullable();
                $table->string('posted_by', 120)->nullable();
                $table->timestamp('posted_at')->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('inventory_return_lines')) {
            Schema::create('inventory_return_lines', function (Blueprint $table) {
                $table->id();
                $table->foreignId('inventory_return_id')->constrained('inventory_returns')->cascadeOnDelete();
                $table->unsignedBigInteger('inventory_item_id')->nullable()->index();
                $table->string('sku', 100)->index();
                $table->string('item_name', 255);
                $table->string('uom', 40)->default('PCS');
                $table->decimal('return_qty', 18, 4);
                $table->decimal('unit_cost', 18, 4)->default(0);
                $table->decimal('unit_credit_price', 18, 4)->default(0);
                $table->decimal('line_total', 18, 2)->default(0);
                $table->string('batch_lot_no', 100)->nullable()->index();
                $table->string('serial_number', 120)->nullable()->index();
                $table->date('expiry_date')->nullable();
                $table->string('disposition', 30)->default('PENDING'); // PENDING | RESTOCK | REPAIR | SCRAP | RETURN_TO_VENDOR
                $table->text('qc_notes')->nullable();
                $table->string('destination_bin', 120)->nullable();
                $table->decimal('inspected_qty', 18, 4)->default(0);
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('inventory_serial_numbers')) {
            Schema::create('inventory_serial_numbers', function (Blueprint $table) {
                $table->id();
                $table->uuid('serial_uuid')->unique();
                $table->string('serial_number', 120)->unique();
                $table->unsignedBigInteger('company_id')->nullable()->index();
                $table->unsignedBigInteger('branch_id')->nullable()->index();
                $table->uuid('warehouse_id')->nullable()->index();
                $table->unsignedBigInteger('inventory_item_id')->index();
                $table->string('sku', 100)->index();
                $table->string('item_name', 255);
                $table->string('batch_lot_no', 100)->nullable()->index();
                $table->date('expiry_date')->nullable()->index();
                $table->decimal('unit_cost', 18, 4)->default(0);
                $table->string('status', 30)->default('IN_STOCK')->index(); // IN_STOCK | QUARANTINE | SOLD | RETURNED_TO_VENDOR | SCRAPPED | RECALLED
                $table->string('storage_location', 120)->nullable();
                $table->string('vendor_name', 255)->nullable();
                $table->string('source_po_number', 64)->nullable();
                $table->string('source_grn_number', 64)->nullable();
                $table->string('production_batch_no', 64)->nullable();
                $table->string('last_transfer_no', 64)->nullable();
                $table->string('last_stock_out_no', 64)->nullable();
                $table->string('customer_name', 255)->nullable();
                $table->boolean('recall_flag')->default(false)->index();
                $table->string('recall_reason', 255)->nullable();
                $table->timestamp('recalled_at')->nullable();
                $table->text('notes')->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('inventory_serial_events')) {
            Schema::create('inventory_serial_events', function (Blueprint $table) {
                $table->id();
                $table->foreignId('serial_number_id')->constrained('inventory_serial_numbers')->cascadeOnDelete();
                $table->string('serial_number', 120)->index();
                $table->string('event_type', 40); // REGISTERED | GRN_IN | PRODUCTION | TRANSFER | STOCK_OUT | CUSTOMER_RMA | RESTOCK | VENDOR_RTV | SCRAPPED | RECALL_HOLD
                $table->string('reference_type', 60)->nullable();
                $table->string('reference_no', 80)->nullable()->index();
                $table->unsignedBigInteger('branch_id')->nullable();
                $table->string('counterparty', 255)->nullable();
                $table->string('location', 120)->nullable();
                $table->string('performed_by', 120)->nullable();
                $table->text('notes')->nullable();
                $table->timestamp('created_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_serial_events');
        Schema::dropIfExists('inventory_serial_numbers');
        Schema::dropIfExists('inventory_return_lines');
        Schema::dropIfExists('inventory_returns');
    }
};

