<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('bom_outputs')) {
            Schema::create('bom_outputs', function (Blueprint $table) {
                $table->id();
                $table->foreignId('bill_of_materials_id')->constrained('bom_header')->cascadeOnDelete();
                $table->string('output_type', 24)->default('BY_PRODUCT'); // QUALITY_GRADE | CO_PRODUCT | BY_PRODUCT
                $table->foreignId('output_item_id')->nullable()->constrained('item_master')->nullOnDelete();
                $table->string('sku', 100)->default('');
                $table->string('item_name', 255);
                $table->string('uom', 50)->default('PCS');
                $table->decimal('expected_quantity', 12, 4)->default(1);
                $table->decimal('cost_allocation_pct', 5, 2)->default(0);
                $table->boolean('shares_same_recipe')->default(false);
                $table->text('notes')->nullable();
                $table->timestamps();

                $table->index(['bill_of_materials_id', 'output_type'], 'bom_outputs_bom_type_idx');
                $table->index('output_item_id', 'bom_outputs_item_idx');
            });
        }

        if (Schema::hasTable('bom_header')) {
            Schema::table('bom_header', function (Blueprint $table) {
                if (!Schema::hasColumn('bom_header', 'explode_on_sale')) {
                    $table->boolean('explode_on_sale')->default(true)->after('is_active');
                }
                if (!Schema::hasColumn('bom_header', 'has_uom_warning')) {
                    $table->boolean('has_uom_warning')->default(false)->after('explode_on_sale');
                }
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('bom_outputs');

        if (Schema::hasTable('bom_header')) {
            Schema::table('bom_header', function (Blueprint $table) {
                if (Schema::hasColumn('bom_header', 'has_uom_warning')) {
                    $table->dropColumn('has_uom_warning');
                }
                if (Schema::hasColumn('bom_header', 'explode_on_sale')) {
                    $table->dropColumn('explode_on_sale');
                }
            });
        }
    }
};

