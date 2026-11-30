<?php

namespace Tests\Feature;

use App\Models\Accounting\AcctFiscalPeriod;
use App\Models\Accounting\AcctFiscalYear;
use App\Models\Accounting\ChartOfAccount;
use App\Models\Accounting\GlJournalHeader;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Inventory\BillOfMaterials;
use App\Models\Inventory\BranchStockBalance;
use App\Models\Inventory\InventoryCategory;
use App\Models\Inventory\InventoryImportLog;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\InventoryPolicy;
use App\Models\Inventory\OpeningStockBatch;
use App\Models\Inventory\StockCostLayer;
use App\Models\Inventory\StockLedger;
use App\Models\Inventory\UnitOfMeasure;
use App\Models\Inventory\VendorPriceList;
use App\Models\Inventory\Warehouse;
use App\Models\Inventory\WarehouseLocation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class OpeningStockAndMigrationTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;
    protected Branch $branch;
    protected User $user;
    protected Warehouse $warehouse;
    protected WarehouseLocation $bin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::create([
            'company_code' => 'MIG-CO',
            'company_legal_name' => 'Migration Test Corp.',
            'company_trade_name' => 'Migration Test',
            'company_tax_id' => '000-777-888-000',
            'company_tax_type' => 'VAT Registered',
            'company_base_currency_code' => 'PHP',
            'company_timezone' => 'Asia/Manila',
            'fiscal_year_start_month' => 1,
            'company_country_code' => 'PH',
            'company_type' => 'Company',
            'company_is_active' => true,
        ]);

        $this->branch = Branch::create([
            'company_id' => $this->company->company_id,
            'branch_code' => 'HQ',
            'branch_name' => 'Central Cutover Branch',
            'branch_city' => 'Makati',
            'branch_type' => 'Commissary',
            'branch_is_active' => true,
        ]);

        $this->user = User::factory()->create([
            'role' => 'Admin',
            'default_company_id' => $this->company->company_id,
            'default_branch_id' => $this->branch->branch_id,
        ]);

        $fy = AcctFiscalYear::create([
            'company_id' => (string) $this->company->company_id,
            'year_code' => 'FY2026',
            'year_name' => 'Fiscal Year 2026',
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'status' => 'OPEN',
        ]);

        AcctFiscalPeriod::create([
            'fiscal_year_id' => $fy->fiscal_year_id,
            'company_id' => (string) $this->company->company_id,
            'period_number' => 10,
            'period_code' => '2026-10',
            'period_name' => 'October 2026 (Locked)',
            'start_date' => '2026-10-01',
            'end_date' => '2026-10-31',
            'status' => 'LOCKED',
        ]);

        AcctFiscalPeriod::create([
            'fiscal_year_id' => $fy->fiscal_year_id,
            'company_id' => (string) $this->company->company_id,
            'period_number' => 11,
            'period_code' => '2026-11',
            'period_name' => 'November 2026 (Open)',
            'start_date' => '2026-11-01',
            'end_date' => '2026-11-30',
            'status' => 'OPEN',
        ]);

        ChartOfAccount::create([
            'company_id' => (string) $this->company->company_id,
            'account_code' => '1210',
            'account_name' => 'Inventory Asset — Raw & Commissary',
            'account_type' => 'ASSET',
            'normal_balance' => 'DEBIT',
            'cash_flow_category' => 'OPERATING',
            'system_role' => 'INVENTORY_ASSET',
            'is_active' => true,
        ]);

        InventoryPolicy::create([
            'policy_uuid' => (string) Str::uuid(),
            'company_id' => $this->company->company_id,
            'scope_type' => 'GLOBAL',
            'valuation_method' => 'FIFO',
            'negative_stock_mode' => 'BLOCK',
            'block_lot_serial_negative' => true,
            'enforce_accounting_period_lock' => true,
            'gl_posting_mode' => 'AUTO_POST',
            'is_active' => true,
        ]);

        $this->warehouse = Warehouse::create([
            'warehouse_id' => (string) Str::uuid(),
            'warehouse_code' => 'WH-MAIN',
            'warehouse_name' => 'Main Cutover Depot',
            'warehouse_type' => 'CENTRAL',
            'company_id' => $this->company->company_id,
            'branch_id' => $this->branch->branch_id,
            'warehouse_country_code' => 'PH',
            'is_temperature_controlled' => false,
            'is_transit_warehouse' => false,
            'is_default' => true,
            'warehouse_is_active' => true,
        ]);

        $this->bin = WarehouseLocation::create([
            'location_id' => (string) Str::uuid(),
            'warehouse_id' => $this->warehouse->warehouse_id,
            'location_code' => 'A1-B01',
            'location_name' => 'Aisle 1 Bin 01',
            'location_type' => 'INTERNAL',
            'location_kind' => 'BIN',
            'area_type' => 'STORAGE',
            'behavior' => 'STORAGE',
            'is_pickable' => true,
            'is_receipt_allowed' => true,
            'is_quarantine' => false,
            'is_default' => true,
            'location_is_active' => true,
        ]);
    }

    public function test_beg_balance_page_hydrates_cutover_and_migration_workspace(): void
    {
        $response = $this->actingAs($this->user)->get(route('inventory.beg-balance'));

        $response->assertOk();
        $response->assertSee('Opening Stock Cutover', false);
        $response->assertSee('Master Data Import Center', false);
        $response->assertSee('window.BegBalanceConfig', false);
        $response->assertSee('Migration Clearing', false);
        $response->assertSee('3900', false);
    }

    public function test_opening_stock_draft_post_ledger_cost_layer_gl_offset_and_reversal(): void
    {
        $item = InventoryItem::create([
            'sku' => 'BUTTER-OPEN-01',
            'name' => 'Anchor Unsalted Butter 227g',
            'category' => 'Dairy',
            'uom' => 'PACK',
            'inventory_class' => 'RAW_MATERIAL',
            'lifecycle_status' => 'ACTIVE',
            'cost_price' => 120.00,
            'selling_price' => 180.00,
            'current_stock' => 0,
            'is_active' => true,
        ]);

        // 1. Save Draft -> Zero Ledger or GL impact
        $draftRes = $this->actingAs($this->user)->postJson(route('inventory.api.opening-stock.save-draft'), [
            'warehouse_id' => $this->warehouse->warehouse_id,
            'cutover_date' => '2026-11-15',
            'notes' => 'Go-Live Dairy Cutover',
            'lines' => [
                [
                    'inventory_item_id' => $item->id,
                    'location_id' => $this->bin->location_id,
                    'batch_lot_no' => 'LOT-CUT-001',
                    'expiry_date' => '2027-05-01',
                    'uom' => 'PACK',
                    'quantity' => 10,
                    'unit_cost' => 150.00,
                ],
            ],
        ]);

        $draftRes->assertOk()->assertJsonPath('success', true);
        $batchId = (int) $draftRes->json('batch.id');
        $this->assertSame('DRAFT', $draftRes->json('batch.status'));
        $this->assertEquals(0.0, (float) $item->fresh()->current_stock);
        $this->assertDatabaseCount('inventory_ledger', 0);

        // 2. Post Draft -> Writes OB-YYYY-NNNNN, StockLedger, StockCostLayer, Lot, Branch Balance, and GL Offset Journal
        $postRes = $this->actingAs($this->user)->postJson(route('inventory.api.opening-stock.post', ['id' => $batchId]));
        $postRes->assertOk()->assertJsonPath('success', true);

        $batchNo = $postRes->json('batch.batch_number');
        $this->assertStringStartsWith('OB-2026-', $batchNo);
        $this->assertSame('POSTED', $postRes->json('batch.status'));

        $this->assertEquals(10.0, (float) $item->fresh()->current_stock);
        $this->assertEquals(150.0, (float) $item->fresh()->cost_price);

        $branchBal = BranchStockBalance::where('branch_id', $this->branch->branch_id)
            ->where('inventory_item_id', $item->id)
            ->first();
        $this->assertNotNull($branchBal);
        $this->assertEquals(10.0, (float) $branchBal->on_hand_qty);

        $this->assertDatabaseHas('inventory_ledger', [
            'inventory_item_id' => $item->id,
            'transaction_type' => 'OPENING_BALANCE',
            'reference_no' => $batchNo,
            'batch_lot_no' => 'LOT-CUT-001',
            'quantity_change' => 10.00,
            'after_quantity' => 10.00,
        ]);

        $this->assertDatabaseHas('stock_cost_layers', [
            'inventory_item_id' => $item->id,
            'source_doc_type' => 'OPENING_BALANCE',
            'source_doc_no' => $batchNo,
            'initial_qty' => 10.0000,
            'remaining_qty' => 10.0000,
            'unit_cost' => 150.0000,
        ]);

        $this->assertTrue(DB::table('lots')->where('item_id', $item->id)->where('lot_number', 'LOT-CUT-001')->exists());

        $glId = $postRes->json('batch.gl_journal_id');
        $this->assertNotEmpty($glId);
        $gl = GlJournalHeader::with('lines')->where('journal_id', $glId)->firstOrFail();
        $this->assertSame('POSTED', $gl->status);
        $this->assertEquals(1500.00, (float) $gl->total_debit);
        $this->assertEquals(1500.00, (float) $gl->total_credit);
        $this->assertTrue($gl->lines->contains(fn ($l) => $l->account_code === '3900' && (float) $l->base_credit === 1500.00));

        // 3. Reverse Posted Opening Stock -> Restores zero balance, creates REV-OB-* ledger, and reverses GL journal
        $revRes = $this->actingAs($this->user)->postJson(route('inventory.api.opening-stock.reverse', ['id' => $batchId]), [
            'reason' => 'Wrong cutover quantity entered',
            'reversal_date' => '2026-11-16',
        ]);
        $revRes->assertOk()->assertJsonPath('success', true);
        $this->assertSame('REVERSED', $revRes->json('batch.status'));
        $this->assertSame('REV-' . $batchNo, $revRes->json('reversal_doc_no'));

        $this->assertEquals(0.0, (float) $item->fresh()->current_stock);
        $this->assertEquals(0.0, (float) $branchBal->fresh()->on_hand_qty);

        $this->assertDatabaseHas('inventory_ledger', [
            'inventory_item_id' => $item->id,
            'transaction_type' => 'DOC_REVERSAL',
            'reference_no' => 'REV-' . $batchNo,
            'quantity_change' => -10.00,
            'after_quantity' => 0.00,
        ]);

        $layer = StockCostLayer::where('source_doc_no', $batchNo)->firstOrFail();
        $this->assertTrue((bool) $layer->is_closed);
        $this->assertEquals(0.0, (float) $layer->remaining_qty);
        $this->assertSame('REVERSED', $gl->fresh()->status);
    }

    public function test_opening_stock_enforces_accounting_period_lock_and_blocks_obsolete_or_non_stock(): void
    {
        $serviceItem = InventoryItem::create([
            'sku' => 'SVC-DELIVERY',
            'name' => 'Courier Delivery Fee',
            'category' => 'Services',
            'uom' => 'TRIP',
            'inventory_class' => 'SERVICE',
            'lifecycle_status' => 'ACTIVE',
            'cost_price' => 100,
            'selling_price' => 150,
            'is_active' => true,
        ]);

        $svcRes = $this->actingAs($this->user)->postJson(route('inventory.api.opening-stock.save-draft'), [
            'warehouse_id' => $this->warehouse->warehouse_id,
            'cutover_date' => '2026-11-15',
            'lines' => [
                ['inventory_item_id' => $serviceItem->id, 'quantity' => 5, 'unit_cost' => 100],
            ],
        ]);
        $svcRes->assertStatus(422);

        $obsItem = InventoryItem::create([
            'sku' => 'OBS-OLD-01',
            'name' => 'Archived Cup',
            'category' => 'Packaging',
            'uom' => 'PCS',
            'inventory_class' => 'CONSUMABLE',
            'lifecycle_status' => 'OBSOLETE',
            'cost_price' => 5,
            'selling_price' => 0,
            'is_active' => false,
        ]);

        $obsRes = $this->actingAs($this->user)->postJson(route('inventory.api.opening-stock.save-draft'), [
            'warehouse_id' => $this->warehouse->warehouse_id,
            'cutover_date' => '2026-11-15',
            'lines' => [
                ['inventory_item_id' => $obsItem->id, 'quantity' => 5, 'unit_cost' => 5],
            ],
        ]);
        $obsRes->assertStatus(422);

        $validItem = InventoryItem::create([
            'sku' => 'SUGAR-WHITE-01',
            'name' => 'Refined White Sugar 50kg',
            'category' => 'Dry Goods',
            'uom' => 'SACK',
            'inventory_class' => 'RAW_MATERIAL',
            'lifecycle_status' => 'ACTIVE',
            'cost_price' => 2800,
            'selling_price' => 3200,
            'is_active' => true,
        ]);

        // Locked October 2026 date can be saved as Draft, but MUST be blocked when Posting
        $draftLocked = $this->actingAs($this->user)->postJson(route('inventory.api.opening-stock.save-draft'), [
            'warehouse_id' => $this->warehouse->warehouse_id,
            'cutover_date' => '2026-10-20',
            'lines' => [
                ['inventory_item_id' => $validItem->id, 'quantity' => 3, 'unit_cost' => 2800],
            ],
        ])->assertOk();

        $postLocked = $this->actingAs($this->user)->postJson(
            route('inventory.api.opening-stock.post', ['id' => $draftLocked->json('batch.id')])
        );
        $postLocked->assertStatus(422);
        $this->assertStringContainsString('LOCKED', strtoupper((string) $postLocked->json('message')));
        $this->assertEquals(0.0, (float) $validItem->fresh()->current_stock);
    }

    public function test_master_data_csv_import_templates_dry_run_and_commit_all_entities(): void
    {
        // 1. Template download check
        $this->actingAs($this->user)
            ->get(route('inventory.api.migration.template', ['entity' => 'items']))
            ->assertOk()
            ->assertHeader('content-type', 'text/csv; charset=UTF-8');

        // 2. Dry-Run Validation with an invalid row -> zero DB writes
        $dryRun = $this->actingAs($this->user)->postJson(route('inventory.api.migration.preview'), [
            'entity' => 'items',
            'csv_text' => "sku,name,category,subcategory,uom,inventory_class,cost_price,selling_price,barcode,supplier,lifecycle_status\n"
                . "GOOD-CSV-01,Premium Cocoa Powder,Dry Goods,Baking,KG,RAW_MATERIAL,420.00,550.00,4809990001112,ChocoCorp,ACTIVE\n"
                . ",Missing SKU Item,Dry Goods,Baking,KG,INVALID_CLASS,-5,0,,ChocoCorp,ACTIVE\n",
        ]);
        $dryRun->assertOk()
            ->assertJsonPath('result.total_rows', 2)
            ->assertJsonPath('result.valid_count', 1);
        $this->assertGreaterThanOrEqual(1, (int) $dryRun->json('result.error_count'));
        $this->assertNull(InventoryItem::where('sku', 'GOOD-CSV-01')->first());

        // 3. Commit Categories -> UoMs -> Warehouses/Bins -> Items -> BOMs -> Vendor Price Lists -> Opening Stock
        $this->actingAs($this->user)->postJson(route('inventory.api.migration.commit'), [
            'entity' => 'categories',
            'csv_text' => "name,parent_name,default_valuation_method,description\nChocolates & Cocoa,Dry Goods,FIFO,Imported chocolate stock\n",
        ])->assertOk()->assertJsonPath('result.created_count', 1);
        $this->assertSame('FIFO', InventoryCategory::where('name', 'Chocolates & Cocoa')->value('default_valuation_method'));

        $this->actingAs($this->user)->postJson(route('inventory.api.migration.commit'), [
            'entity' => 'uoms',
            'csv_text' => "uom_code,uom_name,uom_category,uom_type,base_ratio,is_base_unit\nSACK50,50kg Sack,WEIGHT,LARGER,50,0\n",
        ])->assertOk()->assertJsonPath('result.created_count', 1);
        $this->assertNotNull(UnitOfMeasure::where('uom_code', 'SACK50')->first());

        $this->actingAs($this->user)->postJson(route('inventory.api.migration.commit'), [
            'entity' => 'warehouses_bins',
            'csv_text' => "warehouse_code,warehouse_name,warehouse_type,location_code,location_name,zone,aisle,rack,shelf,bin,is_quarantine\nWH-NORTH,North Cold Hub,BRANCH,C1-R01-S1-B02,Cold Shelf 2,COLD,C1,R01,S1,B02,0\n",
        ])->assertOk()->assertJsonPath('result.created_count', 1);
        $this->assertNotNull(Warehouse::where('warehouse_code', 'WH-NORTH')->first());
        $this->assertNotNull(WarehouseLocation::where('location_code', 'C1-R01-S1-B02')->first());

        $this->actingAs($this->user)->postJson(route('inventory.api.migration.commit'), [
            'entity' => 'items',
            'csv_text' => "sku,name,category,subcategory,uom,inventory_class,cost_price,selling_price,barcode,supplier,lifecycle_status\n"
                . "COCOA-RAW-01,Raw Dutch Cocoa,Chocolates & Cocoa,Baking,KG,RAW_MATERIAL,500.00,0,4801112223334,ChocoCorp,ACTIVE\n"
                . "MOUSSE-FIN-01,Chocolate Mousse Tub,Chocolates & Cocoa,Desserts,PCS,FINISHED_GOOD,0,850.00,4801112229999,In-House,ACTIVE\n",
        ])->assertOk()->assertJsonPath('result.created_count', 2);

        $this->actingAs($this->user)->postJson(route('inventory.api.migration.commit'), [
            'entity' => 'boms',
            'csv_text' => "bom_code,finished_sku,yield_quantity,labor_cost,overhead_cost,component_sku,component_qty,component_uom,waste_percentage\n"
                . "BOM-MOUSSE-01,MOUSSE-FIN-01,2,40.00,20.00,COCOA-RAW-01,1.2,KG,0\n",
        ])->assertOk()->assertJsonPath('result.created_count', 1);
        $this->assertNotNull(BillOfMaterials::where('bom_code', 'BOM-MOUSSE-01')->first());

        $this->actingAs($this->user)->postJson(route('inventory.api.migration.commit'), [
            'entity' => 'vendor_price_lists',
            'csv_text' => "vendor_code,vendor_name,sku,unit_price,uom,moq,lead_time_days,rank_priority,currency_code,effective_from,effective_to\n"
                . "VND-CHOCO,ChocoCorp Philippines,COCOA-RAW-01,485.50,KG,10,2,1,PHP,2026-01-01,2026-12-31\n",
        ])->assertOk()->assertJsonPath('result.created_count', 1);
        $this->assertNotNull(VendorPriceList::where('vendor_code', 'VND-CHOCO')->where('sku', 'COCOA-RAW-01')->first());

        $obCommit = $this->actingAs($this->user)->postJson(route('inventory.api.migration.commit'), [
            'entity' => 'opening_stock',
            'cutover_date' => '2026-11-20',
            'csv_text' => "sku,warehouse_code,location_code,lot_number,serial_no,expiry_date,quantity,uom,unit_cost,notes\n"
                . "COCOA-RAW-01,WH-NORTH,C1-R01-S1-B02,LOT-COCOA-99,,2027-08-01,12,KG,495.00,Initial CSV balance\n",
        ])->assertOk();

        $stagedBatchId = $obCommit->json('result.staged_batch.id');
        $this->assertNotNull($stagedBatchId);
        $this->assertSame('DRAFT', OpeningStockBatch::findOrFail($stagedBatchId)->status);
        $this->assertSame(7, InventoryImportLog::count());
    }
}
