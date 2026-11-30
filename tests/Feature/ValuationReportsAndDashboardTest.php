<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Accounting\ChartOfAccount;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Inventory\BranchStockBalance;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\StockLedger;
use App\Models\Inventory\StockOutOrder;
use App\Models\Purchase\PurchaseOrder;
use App\Models\User;
use App\Services\Accounting\AccountingPostingService;
use App\Services\Accounting\AccountingSeedService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class ValuationReportsAndDashboardTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;
    protected Branch $mainBranch;
    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::create([
            'company_code' => 'COMP-P8-01',
            'company_legal_name' => 'RMS Phase 8 Valuation Holdings Inc.',
            'company_trade_name' => 'RMS Valuation',
            'company_is_active' => true,
        ]);

        $this->mainBranch = Branch::create([
            'company_id' => $this->company->company_id,
            'branch_code' => 'BR-VAL',
            'branch_name' => 'Central Financial Warehouse',
            'branch_type' => 'Commissary',
            'branch_is_active' => true,
        ]);

        $this->user = User::create([
            'username' => 'finance.controller',
            'full_name' => 'Inventory Financial Controller',
            'email' => 'controller@rms-test.com',
            'password' => bcrypt('password123'),
            'role' => 'Admin',
            'status' => 'Active',
            'default_company_id' => $this->company->company_id,
            'default_branch_id' => $this->mainBranch->branch_id,
        ]);
    }

    protected function actingAsMainBranch(): self
    {
        return $this->actingAs($this->user)->withSession([
            'active_company_id' => $this->company->company_id,
            'active_branch_id' => $this->mainBranch->branch_id,
            'is_consolidated_view' => false,
        ]);
    }

    protected function makeItem(string $sku, string $name, float $stock, float $cost = 100.0, float $min = 5.0): InventoryItem
    {
        $item = InventoryItem::create([
            'sku' => $sku,
            'barcode' => '480' . str_pad((string) random_int(100000000, 999999999), 9, '0', STR_PAD_LEFT),
            'name' => $name,
            'category' => 'Proteins & Cold Chain',
            'uom' => 'Kg',
            'cost_price' => $cost,
            'selling_price' => round($cost * 1.4, 2),
            'current_stock' => $stock,
            'min_stock' => $min,
            'max_stock' => 200,
            'storage_location' => 'Chiller-01',
            'is_active' => true,
        ]);

        BranchStockBalance::create([
            'company_id' => $this->company->company_id,
            'branch_id' => $this->mainBranch->branch_id,
            'inventory_item_id' => $item->id,
            'sku' => $item->sku,
            'on_hand_qty' => $stock,
            'reserved_qty' => 0,
            'quarantined_qty' => 0,
            'avg_unit_cost' => $cost,
        ]);

        return $item;
    }

    public function test_inventory_dashboard_page_renders_executive_kpis_and_report_tabs(): void
    {
        $this->makeItem('DASH-STEAK-01', 'Striploin Beef Cut', 12.0, 500.0, 5.0);

        $res = $this->actingAsMainBranch()->get(route('inventory.dashboard'));

        $res->assertStatus(200);
        $res->assertSee('id="invDashRoot"', false);
        $res->assertSee('id="btnTabExecOverview"', false);
        $res->assertSee('id="btnTabStockCard"', false);
        $res->assertSee('id="btnTabPointInTime"', false);
        $res->assertSee('id="btnTabAgingStock"', false);
        $res->assertSee('id="kpiTotalValuation"', false);
        $res->assertSee('id="kpiTurnoverRatio"', false);
        $res->assertSee('initialDashboard:', false);
    }

    public function test_executive_dashboard_api_computes_valuation_turnover_low_stock_action_board_and_expiring_lots(): void
    {
        $beef = $this->makeItem('EXEC-BEEF-01', 'Angus Shortplate', 10.0, 300.0, 4.0);
        $lowItem = $this->makeItem('EXEC-BUTTER-02', 'Unsalted Butter Block', 2.0, 200.0, 10.0);

        // Outbound movement inside 30-day window drives turnover calculation
        StockLedger::create([
            'transaction_uuid' => (string) Str::uuid(),
            'branch_id' => $this->mainBranch->branch_id,
            'sku' => $beef->sku,
            'inventory_item_id' => $beef->id,
            'item_name' => $beef->name,
            'transaction_type' => 'STOCK_OUT',
            'reference_type' => 'stock_out_orders',
            'reference_no' => 'OUT-EXEC-01',
            'before_quantity' => 15,
            'quantity_change' => -5,
            'after_quantity' => 10,
            'unit_cost' => 300,
            'total_value' => 1500,
            'batch_lot_no' => 'LOT-EXP-SOON',
            'expiry_date' => now()->addDays(5)->toDateString(),
            'storage_location' => 'Chiller-01',
            'performed_by' => 'Picker',
            'created_at' => now()->subDays(2),
        ]);

        PurchaseOrder::create([
            'po_number' => 'PO-EXEC-9001',
            'po_type' => 'vendor',
            'vendor_name' => 'Highland Meats Corp.',
            'order_date' => now()->subDays(5)->toDateString(),
            'expected_delivery' => now()->subDays(1)->toDateString(),
            'status' => 'Approved',
            'gross_total' => 12500.00,
        ]);

        StockOutOrder::create([
            'company_id' => $this->company->company_id,
            'branch_id' => $this->mainBranch->branch_id,
            'order_number' => 'OUT-PEND-01',
            'order_type' => 'Customer Dispatch',
            'status' => 'PICKING',
            'priority' => 'Normal',
            'destination_type' => 'Customer',
            'destination_location' => 'BGC Kitchen',
            'requested_by' => 'Dispatcher',
            'total_items_count' => 1,
            'total_requested_qty' => 4,
            'required_at' => now()->addHours(4),
        ]);

        $res = $this->actingAsMainBranch()->getJson(
            route('inventory.api.dashboard.executive', ['period_days' => 30])
        );

        $res->assertOk()->assertJsonPath('success', true);
        // 10*300 + 2*200 = 3,400.00
        $this->assertEquals(3400.0, (float) $res->json('dashboard.kpis.total_valuation'));
        $this->assertEquals(1500.0, (float) $res->json('dashboard.kpis.period_cogs_value'));
        $this->assertGreaterThan(0.0, (float) $res->json('dashboard.kpis.turnover_ratio'));
        $this->assertSame('EXEC-BUTTER-02', $res->json('dashboard.low_stock_alerts.0.sku'));
        $this->assertSame('PO-EXEC-9001', $res->json('dashboard.action_board.pending_receipts.0.po_number'));
        $this->assertTrue((bool) $res->json('dashboard.action_board.pending_receipts.0.is_overdue'));
        $this->assertSame('OUT-PEND-01', $res->json('dashboard.action_board.pending_shipments.0.order_number'));
        $this->assertSame('LOT-EXP-SOON', $res->json('dashboard.action_board.expiring_lots.0.batch_lot_no'));
    }

    public function test_stock_card_report_replays_opening_balance_running_qty_and_running_value_with_csv_export(): void
    {
        $oil = $this->makeItem('SC-OIL-01', 'Extra Virgin Olive Oil', 7.0, 200.0);

        // 1. Opening movement strictly BEFORE from_date (15 days ago): +10 @ 200 = 2,000
        StockLedger::create([
            'transaction_uuid' => (string) Str::uuid(),
            'branch_id' => $this->mainBranch->branch_id,
            'sku' => $oil->sku,
            'inventory_item_id' => $oil->id,
            'item_name' => $oil->name,
            'transaction_type' => 'OPENING_BALANCE',
            'reference_type' => 'opening_stock',
            'reference_no' => 'OB-2026-0001',
            'before_quantity' => 0,
            'quantity_change' => 10,
            'after_quantity' => 10,
            'unit_cost' => 200,
            'total_value' => 2000,
            'storage_location' => 'Dry-A1',
            'performed_by' => 'Admin',
            'created_at' => now()->subDays(15),
        ]);

        // 2. Inside date window (5 days ago): -3 @ 200 = -600 -> Running: 7 qty, 1,400 value
        StockLedger::create([
            'transaction_uuid' => (string) Str::uuid(),
            'branch_id' => $this->mainBranch->branch_id,
            'sku' => $oil->sku,
            'inventory_item_id' => $oil->id,
            'item_name' => $oil->name,
            'transaction_type' => 'STOCK_OUT',
            'reference_type' => 'stock_out_orders',
            'reference_no' => 'OUT-SC-01',
            'before_quantity' => 10,
            'quantity_change' => -3,
            'after_quantity' => 7,
            'unit_cost' => 200,
            'total_value' => 600,
            'storage_location' => 'Dry-A1',
            'performed_by' => 'Picker',
            'created_at' => now()->subDays(5),
        ]);

        // 3. Inside date window (1 day ago): +5 @ 220 = +1,100 -> Closing: 12 qty, 2,500 value
        StockLedger::create([
            'transaction_uuid' => (string) Str::uuid(),
            'branch_id' => $this->mainBranch->branch_id,
            'sku' => $oil->sku,
            'inventory_item_id' => $oil->id,
            'item_name' => $oil->name,
            'transaction_type' => 'STOCK_IN',
            'reference_type' => 'goods_receipts',
            'reference_no' => 'GRN-SC-02',
            'before_quantity' => 7,
            'quantity_change' => 5,
            'after_quantity' => 12,
            'unit_cost' => 220,
            'total_value' => 1100,
            'storage_location' => 'Dry-A1',
            'performed_by' => 'Receiver',
            'created_at' => now()->subDays(1),
        ]);

        $fromDate = now()->subDays(10)->toDateString();
        $toDate = now()->toDateString();

        $res = $this->actingAsMainBranch()->getJson(route('inventory.api.reports.stock-card', [
            'item_id' => $oil->id,
            'from_date' => $fromDate,
            'to_date' => $toDate,
        ]));

        $res->assertOk()->assertJsonPath('success', true);
        $this->assertEquals(10.0, (float) $res->json('report.opening_qty'));
        $this->assertEquals(2000.0, (float) $res->json('report.opening_value'));
        $this->assertEquals(5.0, (float) $res->json('report.total_in_qty'));
        $this->assertEquals(3.0, (float) $res->json('report.total_out_qty'));
        $this->assertEquals(12.0, (float) $res->json('report.closing_qty'));
        $this->assertEquals(2500.0, (float) $res->json('report.closing_value'));
        $this->assertCount(2, $res->json('report.entries'));

        // Verify CSV download
        $csvRes = $this->actingAsMainBranch()->get(route('inventory.api.reports.stock-card', [
            'item_id' => $oil->id,
            'from_date' => $fromDate,
            'to_date' => $toDate,
            'format' => 'csv',
        ]));
        $csvRes->assertOk();
        $this->assertStringContainsString('text/csv', (string) $csvRes->headers->get('content-type'));
        $this->assertStringContainsString('GRN-SC-02', $csvRes->getContent());
    }

    public function test_historical_point_in_time_valuation_reconstructs_past_snapshot_and_reconciles_against_gl(): void
    {
        app(AccountingSeedService::class)->ensureSeeded((string) $this->company->company_id);

        $invAsset = ChartOfAccount::where('company_id', (string) $this->company->company_id)
            ->where('system_role', 'INVENTORY_ASSET')
            ->firstOrFail();
        $grniAcc = ChartOfAccount::where('company_id', (string) $this->company->company_id)
            ->where('system_role', 'GRNI_ACCRUED_PURCHASES')
            ->firstOrFail();

        $tuna = $this->makeItem('PIT-TUNA-01', 'Sashimi Grade Tuna', 15.0, 250.0);
        $t1Date = now()->subDays(10)->toDateString();
        $t2Date = now()->subDays(2)->toDateString();

        // Snapshot T1 (10 days ago): +10 @ 250 = 2,500
        StockLedger::create([
            'transaction_uuid' => (string) Str::uuid(),
            'branch_id' => $this->mainBranch->branch_id,
            'sku' => $tuna->sku,
            'inventory_item_id' => $tuna->id,
            'item_name' => $tuna->name,
            'transaction_type' => 'STOCK_IN',
            'reference_type' => 'goods_receipts',
            'reference_no' => 'GRN-PIT-01',
            'before_quantity' => 0,
            'quantity_change' => 10,
            'after_quantity' => 10,
            'unit_cost' => 250,
            'total_value' => 2500,
            'performed_by' => 'Receiver',
            'created_at' => $t1Date . ' 10:00:00',
        ]);

        // Matching GL Journal posted at T1 for PHP 2,500.00
        app(AccountingPostingService::class)->saveDraftOrPostJournal([
            'company_id' => (string) $this->company->company_id,
            'branch_id' => (string) $this->mainBranch->branch_id,
            'journal_date' => $t1Date,
            'journal_type' => 'SYSTEM_INVENTORY',
            'source_module' => 'INVENTORY',
            'source_document_type' => 'GOODS_RECEIPT',
            'source_document_number' => 'GRN-PIT-01',
            'description' => 'GRN PIT-01 Inventory Asset Intake',
            'currency_code' => 'PHP',
            'exchange_rate' => 1.0,
        ], [
            [
                'account_id' => $invAsset->account_id,
                'branch_id' => (string) $this->mainBranch->branch_id,
                'transaction_debit' => 2500.00,
                'transaction_credit' => 0,
                'description' => 'Inventory Asset',
            ],
            [
                'account_id' => $grniAcc->account_id,
                'branch_id' => (string) $this->mainBranch->branch_id,
                'transaction_debit' => 0,
                'transaction_credit' => 2500.00,
                'description' => 'GRNI Clearing',
            ],
        ], 'POSTED');

        // Snapshot T2 (2 days ago): +5 @ 300 = +1,500 (cumulative 15 qty, 4,000 valuation)
        StockLedger::create([
            'transaction_uuid' => (string) Str::uuid(),
            'branch_id' => $this->mainBranch->branch_id,
            'sku' => $tuna->sku,
            'inventory_item_id' => $tuna->id,
            'item_name' => $tuna->name,
            'transaction_type' => 'STOCK_IN',
            'reference_type' => 'goods_receipts',
            'reference_no' => 'GRN-PIT-02',
            'before_quantity' => 10,
            'quantity_change' => 5,
            'after_quantity' => 15,
            'unit_cost' => 300,
            'total_value' => 1500,
            'performed_by' => 'Receiver',
            'created_at' => $t2Date . ' 14:00:00',
        ]);

        // Query historical cutoff at T1 -> must match 2,500.00 to the penny against GL!
        $pastRes = $this->actingAsMainBranch()->getJson(route('inventory.api.reports.point-in-time', [
            'as_of' => $t1Date,
        ]));

        $pastRes->assertOk()->assertJsonPath('success', true);
        $this->assertEquals(10.0, (float) $pastRes->json('report.summary.total_qty'));
        $this->assertEquals(2500.0, (float) $pastRes->json('report.summary.total_valuation'));
        $this->assertEquals(2500.0, (float) $pastRes->json('report.summary.gl_inventory_balance'));
        $this->assertEquals(0.0, (float) $pastRes->json('report.summary.gl_variance'));
        $this->assertTrue((bool) $pastRes->json('report.summary.is_reconciled'));

        // Query cutoff at today -> includes T2 intake = 15 qty, 4,000.00
        $currRes = $this->actingAsMainBranch()->getJson(route('inventory.api.reports.point-in-time', [
            'as_of' => now()->toDateString(),
        ]));
        $currRes->assertOk();
        $this->assertEquals(15.0, (float) $currRes->json('report.summary.total_qty'));
        $this->assertEquals(4000.0, (float) $currRes->json('report.summary.total_valuation'));
    }

    public function test_inventory_aging_and_dead_stock_buckets_classify_idle_items_accurately(): void
    {
        $activeItem = $this->makeItem('AGE-ACTIVE-01', 'Fresh Garlic 1kg', 10.0, 100.0); // 1,000 in 0_30
        $slowItem = $this->makeItem('AGE-SLOW-02', 'Truffle Paste Jar', 4.0, 500.0);    // 2,000 in 91_180
        $deadItem = $this->makeItem('AGE-DEAD-03', 'Vintage Porcelain Charger', 2.0, 1500.0); // 3,000 in 365_PLUS

        StockLedger::create([
            'transaction_uuid' => (string) Str::uuid(),
            'branch_id' => $this->mainBranch->branch_id,
            'sku' => $activeItem->sku,
            'inventory_item_id' => $activeItem->id,
            'item_name' => $activeItem->name,
            'transaction_type' => 'STOCK_OUT',
            'reference_no' => 'OUT-AGE-1',
            'before_quantity' => 12,
            'quantity_change' => -2,
            'after_quantity' => 10,
            'unit_cost' => 100,
            'total_value' => 200,
            'performed_by' => 'Picker',
            'created_at' => now()->subDays(12),
        ]);

        StockLedger::create([
            'transaction_uuid' => (string) Str::uuid(),
            'branch_id' => $this->mainBranch->branch_id,
            'sku' => $slowItem->sku,
            'inventory_item_id' => $slowItem->id,
            'item_name' => $slowItem->name,
            'transaction_type' => 'STOCK_IN',
            'reference_no' => 'GRN-AGE-2',
            'before_quantity' => 0,
            'quantity_change' => 4,
            'after_quantity' => 4,
            'unit_cost' => 500,
            'total_value' => 2000,
            'performed_by' => 'Receiver',
            'created_at' => now()->subDays(120),
        ]);

        StockLedger::create([
            'transaction_uuid' => (string) Str::uuid(),
            'branch_id' => $this->mainBranch->branch_id,
            'sku' => $deadItem->sku,
            'inventory_item_id' => $deadItem->id,
            'item_name' => $deadItem->name,
            'transaction_type' => 'OPENING_BALANCE',
            'reference_no' => 'OB-AGE-3',
            'before_quantity' => 0,
            'quantity_change' => 2,
            'after_quantity' => 2,
            'unit_cost' => 1500,
            'total_value' => 3000,
            'performed_by' => 'Migrator',
            'created_at' => now()->subDays(410),
        ]);

        $res = $this->actingAsMainBranch()->getJson(route('inventory.api.reports.aging-dead-stock'));

        $res->assertOk()->assertJsonPath('success', true);
        $this->assertEquals(6000.0, (float) $res->json('report.total_valuation'));
        $this->assertEquals(5000.0, (float) $res->json('report.dead_stock_value')); // >90d = 2,000 + 3,000
        $this->assertEquals(3000.0, (float) $res->json('report.obsolete_365_value'));
        $this->assertEquals(1, (int) $res->json('report.buckets.0_30.count'));
        $this->assertEquals(1, (int) $res->json('report.buckets.91_180.count'));
        $this->assertEquals(1, (int) $res->json('report.buckets.365_PLUS.count'));
        $this->assertSame('AGE-DEAD-03', $res->json('report.rows.0.sku'));
    }
}

