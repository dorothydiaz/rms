<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('stock_reservations')) {
            Schema::create('stock_reservations', function (Blueprint $table) {
                $table->id();
                $table->string('reservation_uuid', 64)->unique();
                $table->string('reservation_number', 60)->unique();
                $table->unsignedBigInteger('company_id')->nullable()->index();
                $table->unsignedBigInteger('branch_id')->nullable()->index();
                $table->string('warehouse_id', 64)->nullable()->index();
                $table->unsignedBigInteger('inventory_item_id')->index();
                $table->string('sku', 100);
                $table->string('item_name', 255);
                $table->string('reservation_type', 16)->default('HARD')->index();
                $table->unsignedInteger('priority')->default(5);
                $table->string('reference_type', 40)->default('MANUAL');
                $table->string('reference_id', 64)->nullable()->index();
                $table->string('reference_no', 80)->nullable()->index();
                $table->decimal('reserved_qty', 18, 4);
                $table->decimal('fulfilled_qty', 18, 4)->default(0);
                $table->string('status', 24)->default('ACTIVE')->index();
                $table->timestamp('expires_at')->nullable();
                $table->string('reserved_by', 120)->nullable();
                $table->string('released_by', 120)->nullable();
                $table->timestamp('released_at')->nullable();
                $table->string('notes', 500)->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('outbound_pick_waves')) {
            Schema::create('outbound_pick_waves', function (Blueprint $table) {
                $table->id();
                $table->string('wave_uuid', 64)->unique();
                $table->string('wave_number', 60)->unique();
                $table->unsignedBigInteger('company_id')->nullable()->index();
                $table->unsignedBigInteger('branch_id')->nullable()->index();
                $table->string('warehouse_id', 64)->nullable()->index();
                $table->string('wave_name', 160);
                $table->string('pick_strategy', 24)->default('ZONE_BIN');
                $table->string('assigned_picker', 120)->nullable();
                $table->string('status', 24)->default('DRAFT')->index();
                $table->unsignedInteger('total_orders')->default(0);
                $table->unsignedInteger('total_lines')->default(0);
                $table->decimal('total_requested_qty', 18, 4)->default(0);
                $table->decimal('total_picked_qty', 18, 4)->default(0);
                $table->timestamp('released_at')->nullable();
                $table->timestamp('completed_at')->nullable();
                $table->string('created_by', 120)->nullable();
                $table->text('notes')->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('outbound_pick_wave_orders')) {
            Schema::create('outbound_pick_wave_orders', function (Blueprint $table) {
                $table->id();
                $table->foreignId('outbound_pick_wave_id')
                    ->constrained('outbound_pick_waves')
                    ->cascadeOnDelete();
                $table->unsignedBigInteger('stock_out_order_id')->index();
                $table->string('order_number', 80);
                $table->string('order_status', 30)->nullable();
                $table->timestamps();

                $table->unique(['outbound_pick_wave_id', 'stock_out_order_id'], 'uq_wave_order');
            });
        }

        if (!Schema::hasTable('outbound_pick_wave_tasks')) {
            Schema::create('outbound_pick_wave_tasks', function (Blueprint $table) {
                $table->id();
                $table->foreignId('outbound_pick_wave_id')
                    ->constrained('outbound_pick_waves')
                    ->cascadeOnDelete();
                $table->unsignedBigInteger('inventory_item_id')->nullable()->index();
                $table->string('sku', 100);
                $table->string('item_name', 255);
                $table->string('uom', 50)->default('PCS');
                $table->string('storage_location', 160)->nullable();
                $table->decimal('requested_qty', 18, 4);
                $table->decimal('picked_qty', 18, 4)->default(0);
                $table->string('status', 24)->default('PENDING');
                $table->json('source_order_ids')->nullable();
                $table->string('picked_by', 120)->nullable();
                $table->timestamp('picked_at')->nullable();
                $table->timestamps();
            });
        }

        if (Schema::hasTable('stock_transfer_header')) {
            Schema::table('stock_transfer_header', function (Blueprint $table) {
                if (!Schema::hasColumn('stock_transfer_header', 'deficit_po_id')) {
                    $table->unsignedBigInteger('deficit_po_id')->nullable()->index();
                }
                if (!Schema::hasColumn('stock_transfer_header', 'deficit_po_number')) {
                    $table->string('deficit_po_number', 60)->nullable();
                }
            });
        }

        if (Schema::hasTable('stock_out_header')) {
            Schema::table('stock_out_header', function (Blueprint $table) {
                if (!Schema::hasColumn('stock_out_header', 'pick_wave_id')) {
                    $table->unsignedBigInteger('pick_wave_id')->nullable()->index();
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('stock_out_header')) {
            Schema::table('stock_out_header', function (Blueprint $table) {
                if (Schema::hasColumn('stock_out_header', 'pick_wave_id')) {
                    try {
                        $table->dropIndex(['pick_wave_id']);
                    } catch (\Throwable $e) {
                    }
                    $table->dropColumn('pick_wave_id');
                }
            });
        }

        if (Schema::hasTable('stock_transfer_header')) {
            Schema::table('stock_transfer_header', function (Blueprint $table) {
                if (Schema::hasColumn('stock_transfer_header', 'deficit_po_id')) {
                    try {
                        $table->dropIndex(['deficit_po_id']);
                    } catch (\Throwable $e) {
                    }
                }
                $cols = array_filter(['deficit_po_id', 'deficit_po_number'], fn ($c) => Schema::hasColumn('stock_transfer_header', $c));
                if (!empty($cols)) {
                    $table->dropColumn($cols);
                }
            });
        }

        Schema::dropIfExists('outbound_pick_wave_tasks');
        Schema::dropIfExists('outbound_pick_wave_orders');
        Schema::dropIfExists('outbound_pick_waves');
        Schema::dropIfExists('stock_reservations');
    }
};

