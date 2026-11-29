<?php

namespace App\Console\Commands;

use App\Models\Branch;
use App\Services\InventoryWarehouseService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class CleanInventoryPurchaseData extends Command
{
    protected $signature = 'rms:clean-inventory-purchase {--force : Skip confirmation prompt}';
    protected $description = 'Clear all Inventory and Purchase products, vendors, and transactions while preserving UOMs and provisioning default branch warehouses/routes.';

    public function handle(InventoryWarehouseService $warehouseService): int
    {
        if (!$this->option('force') && !$this->confirm('This will delete ALL Inventory & Purchase items, vendors, and transactions. Continue?')) {
            $this->info('Aborted.');
            return self::SUCCESS;
        }

        $tablesToClear = [
            'inventory_ledger',
            'branch_stock_balances',
            'stock_balances',
            'lots',
            'stock_in_lines',
            'stock_in_header',
            'stock_out_lines',
            'stock_out_header',
            'stock_transfer_lines',
            'stock_transfer_header',
            'stock_waste_lines',
            'stock_waste_header',
            'stock_adjustment_lines',
            'stock_adjustment_header',
            'work_order_outputs',
            'work_order_components',
            'work_order_header',
            'reordering_rules',
            'bom_lines',
            'bom_header',
            'item_master',
            'item_categories',
            'rfq_lines',
            'rfq_header',
            'purchase_order_lines',
            'purchase_order_header',
            'acct_vendor_payment_lines',
            'acct_vendor_payments',
            'acct_vendor_memos',
            'acct_bir_2307_certificates',
            'vendor_bill_lines',
            'vendor_bill_header',
            'vendor_contacts',
            'vendor_banks',
            'vendor_addresses',
            'vendor_master',
            'warehouse_movement_routes',
            'warehouse_locations',
            'warehouses',
        ];

        $driver = DB::getDriverName();

        if ($driver === 'sqlite') {
            DB::statement('PRAGMA foreign_keys = OFF');
        } elseif ($driver === 'mysql') {
            DB::statement('SET FOREIGN_KEY_CHECKS=0');
        }

        try {
            DB::transaction(function () use ($tablesToClear, $driver) {
                foreach ($tablesToClear as $table) {
                    if (Schema::hasTable($table)) {
                        DB::table($table)->delete();
                        if ($driver === 'sqlite' && Schema::hasTable('sqlite_sequence')) {
                            DB::table('sqlite_sequence')->where('name', $table)->delete();
                        }
                    }
                }
            });
        } finally {
            if ($driver === 'sqlite') {
                DB::statement('PRAGMA foreign_keys = ON');
            } elseif ($driver === 'mysql') {
                DB::statement('SET FOREIGN_KEY_CHECKS=1');
            }
        }

        $branches = Branch::active()->get();
        foreach ($branches as $branch) {
            $warehouseService->ensureDefaultWarehouseForBranch($branch);
        }

        $this->info('Cleared Inventory & Purchase products, vendors, and transactions.');
        $this->info("Provisioned default warehouse, Stock + Virtual Stock locations, and 4 default movement routes for {$branches->count()} active branch(es).");

        return self::SUCCESS;
    }
}

