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
                if (!Schema::hasColumn('item_master', 'metadata')) {
                    $table->text('metadata')->nullable()->after('storage_location');
                }
            });
        }

        if (Schema::hasTable('item_categories')) {
            Schema::table('item_categories', function (Blueprint $table) {
                if (!Schema::hasColumn('item_categories', 'parent_name')) {
                    $table->string('parent_name', 150)->nullable()->after('name');
                }
                if (!Schema::hasColumn('item_categories', 'level')) {
                    $table->integer('level')->default(1)->after('parent_name');
                }
                if (!Schema::hasColumn('item_categories', 'icon')) {
                    $table->string('icon', 60)->default('ph-tag')->after('level');
                }
            });
        }

        if (Schema::hasTable('vendor_master')) {
            Schema::table('vendor_master', function (Blueprint $table) {
                if (!Schema::hasColumn('vendor_master', 'profile_meta')) {
                    $table->text('profile_meta')->nullable()->after('sourcing_channel');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('item_master') && Schema::hasColumn('item_master', 'metadata')) {
            Schema::table('item_master', function (Blueprint $table) {
                $table->dropColumn('metadata');
            });
        }

        if (Schema::hasTable('item_categories')) {
            Schema::table('item_categories', function (Blueprint $table) {
                foreach (['icon', 'level', 'parent_name'] as $col) {
                    if (Schema::hasColumn('item_categories', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }

        if (Schema::hasTable('vendor_master') && Schema::hasColumn('vendor_master', 'profile_meta')) {
            Schema::table('vendor_master', function (Blueprint $table) {
                $table->dropColumn('profile_meta');
            });
        }
    }
};

