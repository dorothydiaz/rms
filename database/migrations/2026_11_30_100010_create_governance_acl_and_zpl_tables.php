<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('inventory_policies')) {
            Schema::table('inventory_policies', function (Blueprint $table) {
                if (!Schema::hasColumn('inventory_policies', 'enforce_segregation_of_duties')) {
                    $table->boolean('enforce_segregation_of_duties')->default(false)->after('enforce_period_lock');
                }
                if (!Schema::hasColumn('inventory_policies', 'enforce_branch_warehouse_acl')) {
                    $table->boolean('enforce_branch_warehouse_acl')->default(false)->after('enforce_segregation_of_duties');
                }
            });
        }

        if (!Schema::hasTable('inventory_user_access_scopes')) {
            Schema::create('inventory_user_access_scopes', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('company_id')->nullable()->index();
                $table->unsignedBigInteger('user_id')->index();
                $table->unsignedBigInteger('branch_id')->nullable()->index();
                $table->uuid('warehouse_id')->nullable()->index();
                $table->boolean('can_view')->default(true);
                $table->boolean('can_transact')->default(true);
                $table->boolean('can_approve')->default(false);
                $table->boolean('can_post_adjustment')->default(false);
                $table->boolean('is_active')->default(true);
                $table->string('granted_by', 120)->nullable();
                $table->timestamps();

                $table->index(['user_id', 'branch_id', 'warehouse_id'], 'idx_inv_acl_user_branch_wh');
            });
        }

        if (!Schema::hasTable('inventory_label_templates')) {
            Schema::create('inventory_label_templates', function (Blueprint $table) {
                $table->id();
                $table->string('template_code', 64)->unique();
                $table->string('template_name', 160);
                $table->string('label_type', 20)->index(); // ITEM | LOT | BIN | SHIPPING
                $table->unsignedInteger('printer_dpi')->default(203);
                $table->decimal('width_mm', 6, 2)->default(50.80);
                $table->decimal('height_mm', 6, 2)->default(25.40);
                $table->text('zpl_body');
                $table->boolean('is_default')->default(false);
                $table->boolean('is_active')->default(true);
                $table->string('created_by', 120)->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_label_templates');
        Schema::dropIfExists('inventory_user_access_scopes');

        if (Schema::hasTable('inventory_policies')) {
            Schema::table('inventory_policies', function (Blueprint $table) {
                if (Schema::hasColumn('inventory_policies', 'enforce_branch_warehouse_acl')) {
                    $table->dropColumn('enforce_branch_warehouse_acl');
                }
                if (Schema::hasColumn('inventory_policies', 'enforce_segregation_of_duties')) {
                    $table->dropColumn('enforce_segregation_of_duties');
                }
            });
        }
    }
};

