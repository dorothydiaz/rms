<?php

namespace Tests\Feature;

use App\Models\Accounting\AcctFiscalPeriod;
use App\Models\Accounting\AcctFiscalYear;
use App\Models\Accounting\ChartOfAccount;
use App\Models\Accounting\GlJournalHeader;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Inventory\BranchStockBalance;
use App\Models\Inventory\CycleCountSession;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\InventoryPolicy;
use App\Models\Inventory\StockAdjustment;
use App\Models\Inventory\StockCostLayer;
use App\Models\Inventory\StockOutOrder;
use App\Models\Inventory\StockOutOrderItem;
use App\Models\Inventory\Warehouse;
use App\Models\Inventory\WarehouseLocation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class StockAdjustmentAndCycleCountTest extends TestCase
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
            'company_code' => 'ADJ-CO',
            'company_legal_name' => 'Audit & Adjustment Corp.',
            'company_trade_name' => 'Audit Corp',
            'company_tax_id' => '000-555-666-000',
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
            'branch_code' => 'MAIN',
            'branch_name' => 'Main Commissary Branch',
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

        ChartOfAccount::create([
            'company_id' => (string) $this->company->company_id,
            'account_code' => '5090',
            'account_name' => 'Inventory Spoilage & Disposal Loss',
            'account_type' => 'EXPENSE',
            'normal_balance' => 'DEBIT',
            'cash_flow_category' => 'OPERATING',
            'system_role' => 'GAIN_LOSS_DISPOSAL',
            'is_active' => true,
        ]);

        ChartOfAccount::create([
            'company_id' => (string) $this->company->company_id,
            'account_code' => '5020',
            'account_name' => 'Inventory Count & Price Variance',
            'account_type' => 'COGS',
            'normal_balance' => 'DEBIT',
            'cash_flow_category' => 'OPERATING',
            'system_role' => 'PURCHASE_PRICE_VARIANCE',
            'is_active' => true,
        ]);

        InventoryPolicy::create([
            'company_id' => $this->company->company_id,
            'scope_type' => 'GLOBAL',
            'default_valuation_method' => 'FIFO',
            'allow_negative_stock' => false,
            'block_lot_serial_negative' => true,
            'enforce_period_lock' => true,
            'gl_posting_mode' => 'AUTO_POST',
            'adjustment_approval_threshold' => 5000.00,
            'is_active' => true,
        ]);

        $this->warehouse = Warehouse::create([
            'warehouse_id' => (string) Str::uuid(),
            'warehouse_code' => 'WH-AUDIT',
            'warehouse_name' => 'Central Audit Warehouse',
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
            'location_code' => 'B1-R01-S1',
            'location_name' => 'Audit Bin 1',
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

    public function test_stock_adjustment_page_hydrates_reasons_threshold_and_cycle_counts(): void
    {
        $response = $this->actingAs($this->user)->get(route('inventory.stock-adjustment'));

        $response->assertOk();
        $response->assertSee('Stock Control, Adjustments', false);
        $response->assertSee('window.StockAdjustmentConfig', false);
        $response->assertSee('DAMAGED', false);
        $response->assertSee('COUNT_VARIANCE', false);
        $response->assertSee('Blind Cycle Counting', false);
    }

    public function test_stock_adjustment_reason_code_gl_posting_and_atomic_reversal(): void
    {
        $item = InventoryItem::create([
            'sku' => 'CREAM-1L-ADJ',
            'name' => 'Whipping Cream 1L',
            'category' => 'Dairy',
            'uom' => 'PACK',
            'inventory_class' => 'RAW_MATERIAL',
            'lifecycle_status' => 'ACTIVE',
            'cost_price' => 100.00,
            'selling_price' => 160.00,
            'current_stock' => 15.00,
            'is_active' => true,
        ]);

        BranchStockBalance::create([
            'company_id' => $this->company->company_id,
            'branch_id' => $this->branch->branch_id,
            'inventory_item_id' => $item->id,
            'sku' => $item->sku,
            'on_hand_qty' => 15.0000,
            'reserved_qty' => 0,
            'in_transit_in_qty' => 0,
            'in_transit_out_qty' => 0,
            'avg_unit_cost' => 100.0000,
        ]);

        $layer = StockCostLayer::create([
            'company_id' => $this->company->company_id,
            'branch_id' => $this->branch->branch_id,
            'warehouse_id' => $this->warehouse->warehouse_id,
            'location_id' => $this->bin->location_id,
            'inventory_item_id' => $item->id,
            'sku' => $item->sku,
            'valuation_method' => 'FIFO',
            'source_doc_type' => 'OPENING_BALANCE',
            'source_doc_id' => '900',
            'source_doc_no' => 'OB-2026-90001',
            'received_at' => '2026-11-01',
            'initial_qty' => 15.0000,
            'remaining_qty' => 15.0000,
            'unit_cost' => 100.0000,
            'total_initial_value' => 1500.00,
            'is_negative_deficit' => false,
            'is_closed' => false,
        ]);

        // 1. Save Draft -> DAMAGED (-4 = ₱400, below ₱5,000 threshold)
        $draftRes = $this->actingAs($this->user)->postJson(route('inventory.api.stock-adjustments.save-draft'), [
            'warehouse_id' => $this->warehouse->warehouse_id,
            'adjustment_date' => '2026-11-18',
            'reason_code' => 'DAMAGED',
            'notes' => 'Leaking cartons discarded on floor',
            'lines' => [
                [
                    'inventory_item_id' => $item->id,
                    'location_id' => $this->bin->location_id,
                    'qty_delta' => -4,
                    'unit_cost' => 100.00,
                ],
            ],
        ]);

        $draftRes->assertOk()->assertJsonPath('success', true);
        $adjId = (int) $draftRes->json('adjustment.id');
        $this->assertFalse((bool) $draftRes->json('adjustment.requires_approval'));
        $this->assertEquals(15.0, (float) $item->fresh()->current_stock);

        // 2. Post Adjustment -> Assigns ADJ-2026-00001, consumes 4 from FIFO layer, writes ADJUSTMENT_OUT & GL Journal
        $postRes = $this->actingAs($this->user)->postJson(route('inventory.api.stock-adjustments.post', ['id' => $adjId]));
        $postRes->assertOk()->assertJsonPath('success', true);

        $adjNo = $postRes->json('adjustment.adjustment_number');
        $this->assertStringStartsWith('ADJ-2026-', $adjNo);
        $this->assertEquals(11.0, (float) $item->fresh()->current_stock);
        $this->assertEquals(11.0, (float) $layer->fresh()->remaining_qty);

        $this->assertDatabaseHas('inventory_ledger', [
            'inventory_item_id' => $item->id,
            'transaction_type' => 'ADJUSTMENT_OUT',
            'reference_no' => $adjNo,
            'quantity_change' => -4.00,
            'after_quantity' => 11.00,
        ]);

        $glId = $postRes->json('adjustment.gl_journal_id');
        $this->assertNotEmpty($glId);
        $gl = GlJournalHeader::with('lines')->where('journal_id', $glId)->firstOrFail();
        $this->assertSame('POSTED', $gl->status);
        $this->assertEquals(400.00, (float) $gl->total_debit);
        $this->assertTrue($gl->lines->contains(fn ($l) => $l->account_code === '5090' && (float) $l->base_debit === 400.00));

        // 3. Reverse Posted Adjustment -> Restores FIFO layer & balance cleanly under REV-ADJ-*
        $revRes = $this->actingAs($this->user)->postJson(route('inventory.api.stock-adjustments.reverse', ['id' => $adjId]), [
            'reason' => 'Duplicate damage log reversed',
            'reversal_date' => '2026-11-19',
        ]);
        $revRes->assertOk()->assertJsonPath('success', true);
        $this->assertSame('REV-' . $adjNo, $revRes->json('reversal_doc_no'));
        $this->assertEquals(15.0, (float) $item->fresh()->current_stock);
        $this->assertEquals(15.0, (float) $layer->fresh()->remaining_qty);
        $this->assertSame('REVERSED', $gl->fresh()->status);
    }

    public function test_stock_adjustment_value_approval_gate_and_period_lock(): void
    {
        $item = InventoryItem::create([
            'sku' => 'WAGYU-EXP-01',
            'name' => 'A5 Wagyu Beef Ribeye kg',
            'category' => 'Meats',
            'uom' => 'KG',
            'inventory_class' => 'RAW_MATERIAL',
            'lifecycle_status' => 'ACTIVE',
            'cost_price' => 3000.00,
            'selling_price' => 5500.00,
            'current_stock' => 10.00,
            'is_active' => true,
        ]);

        BranchStockBalance::create([
            'company_id' => $this->company->company_id,
            'branch_id' => $this->branch->branch_id,
            'inventory_item_id' => $item->id,
            'sku' => $item->sku,
            'on_hand_qty' => 10.0000,
            'reserved_qty' => 0,
            'in_transit_in_qty' => 0,
            'in_transit_out_qty' => 0,
            'avg_unit_cost' => 3000.0000,
        ]);

        // Value = 2 * 3,000 = ₱6,000 (> ₱5,000 policy threshold)
        $draft = $this->actingAs($this->user)->postJson(route('inventory.api.stock-adjustments.save-draft'), [
            'warehouse_id' => $this->warehouse->warehouse_id,
            'adjustment_date' => '2026-11-20',
            'reason_code' => 'EXPIRED',
            'notes' => 'Freezer door left open overnight',
            'lines' => [
                ['inventory_item_id' => $item->id, 'location_id' => $this->bin->location_id, 'qty_delta' => -2, 'unit_cost' => 3000],
            ],
        ])->assertOk();

        $adjId = (int) $draft->json('adjustment.id');
        $this->assertTrue((bool) $draft->json('adjustment.requires_approval'));

        // Direct post without approval MUST be blocked (422)
        $blockedPost = $this->actingAs($this->user)->postJson(route('inventory.api.stock-adjustments.post', ['id' => $adjId]));
        $blockedPost->assertStatus(422);
        $this->assertStringContainsString('APPROVAL REQUIRED', strtoupper((string) $blockedPost->json('message')));

        // Submit -> Approve -> Post succeeds cleanly
        $this->actingAs($this->user)->postJson(route('inventory.api.stock-adjustments.submit', ['id' => $adjId]))
            ->assertOk()->assertJsonPath('adjustment.status', 'PENDING_APPROVAL');
        $this->actingAs($this->user)->postJson(route('inventory.api.stock-adjustments.approve', ['id' => $adjId]))
            ->assertOk()->assertJsonPath('adjustment.status', 'APPROVED');
        $this->actingAs($this->user)->postJson(route('inventory.api.stock-adjustments.post', ['id' => $adjId]))
            ->assertOk()->assertJsonPath('adjustment.status', 'POSTED');
        $this->assertEquals(8.0, (float) $item->fresh()->current_stock);

        // Accounting Period Lock check on Locked October 2026 date (even below threshold)
        $lockedDraft = $this->actingAs($this->user)->postJson(route('inventory.api.stock-adjustments.save-draft'), [
            'warehouse_id' => $this->warehouse->warehouse_id,
            'adjustment_date' => '2026-10-15',
            'reason_code' => 'SCRAP',
            'lines' => [
                ['inventory_item_id' => $item->id, 'qty_delta' => -1, 'unit_cost' => 100],
            ],
        ])->assertOk();

        $this->actingAs($this->user)
            ->postJson(route('inventory.api.stock-adjustments.post', ['id' => $lockedDraft->json('adjustment.id')]))
            ->assertStatus(422);
    }

    public function test_blind_cycle_count_abc_freeze_inventory_and_auto_variance_posting(): void
    {
        $itemA = InventoryItem::create([
            'sku' => 'SAFFRON-A',
            'name' => 'Spanish Saffron Threads 100g',
            'category' => 'Spices',
            'uom' => 'TIN',
            'inventory_class' => 'RAW_MATERIAL',
            'lifecycle_status' => 'ACTIVE',
            'cost_price' => 4000.00,
            'selling_price' => 5200.00,
            'current_stock' => 10.00,
            'is_active' => true,
        ]);

        $itemC = InventoryItem::create([
            'sku' => 'SALT-C',
            'name' => 'Iodized Salt 1kg',
            'category' => 'Spices',
            'uom' => 'PACK',
            'inventory_class' => 'RAW_MATERIAL',
            'lifecycle_status' => 'ACTIVE',
            'cost_price' => 25.00,
            'selling_price' => 45.00,
            'current_stock' => 20.00,
            'is_active' => true,
        ]);

        BranchStockBalance::create([
            'company_id' => $this->company->company_id,
            'branch_id' => $this->branch->branch_id,
            'inventory_item_id' => $itemA->id,
            'sku' => $itemA->sku,
            'on_hand_qty' => 10.0000,
            'reserved_qty' => 0,
            'in_transit_in_qty' => 0,
            'in_transit_out_qty' => 0,
            'avg_unit_cost' => 4000.0000,
        ]);

        // 1. Recompute ABC Classification (Saffron = ₱40,000 => A; Salt = ₱500 => B/C)
        $this->actingAs($this->user)->postJson(route('inventory.api.cycle-counts.abc-recompute'))
            ->assertOk()
            ->assertJsonPath('success', true);
        $this->assertSame('A', $itemA->fresh()->abc_class);
        $this->assertContains($itemC->fresh()->abc_class, ['B', 'C']);

        // 2. Schedule Blind & Frozen Cycle Count for Class A items
        $ccRes = $this->actingAs($this->user)->postJson(route('inventory.api.cycle-counts.create'), [
            'warehouse_id' => $this->warehouse->warehouse_id,
            'location_id' => $this->bin->location_id,
            'count_date' => '2026-11-22',
            'count_type' => 'CYCLE_ABC',
            'abc_filter' => 'A',
            'is_blind_count' => true,
            'freeze_inventory' => true,
            'notes' => 'Monthly Class A Blind Audit',
        ])->assertOk();

        $ccId = (int) $ccRes->json('session.id');
        $this->assertTrue((bool) $ccRes->json('session.blind_masked'));
        $this->assertNull($ccRes->json('session.lines.0.system_qty'));

        // 3. Start & Freeze Inventory -> Locks Bin & Blocks Stock Out / Stock Adjustment
        $startRes = $this->actingAs($this->user)->postJson(route('inventory.api.cycle-counts.start', ['id' => $ccId]))
            ->assertOk()
            ->assertJsonPath('session.status', 'IN_PROGRESS');
        $this->assertTrue((bool) $this->bin->fresh()->is_count_frozen);
        $this->assertNull($startRes->json('session.lines.0.system_qty'));

        $frozenAdjDraft = $this->actingAs($this->user)->postJson(route('inventory.api.stock-adjustments.save-draft'), [
            'warehouse_id' => $this->warehouse->warehouse_id,
            'adjustment_date' => '2026-11-22',
            'reason_code' => 'SCRAP',
            'lines' => [
                ['inventory_item_id' => $itemA->id, 'location_id' => $this->bin->location_id, 'qty_delta' => -1, 'unit_cost' => 4000],
            ],
        ])->assertOk();
        $this->actingAs($this->user)
            ->postJson(route('inventory.api.stock-adjustments.post', ['id' => $frozenAdjDraft->json('adjustment.id')]))
            ->assertStatus(422);

        $soHeader = StockOutOrder::create([
            'order_number' => 'SO-FREEZE-TEST',
            'order_type' => 'SALES_ORDER',
            'status' => 'PACKED',
            'branch_id' => $this->branch->branch_id,
        ]);
        StockOutOrderItem::create([
            'stock_out_order_id' => $soHeader->id,
            'inventory_item_id' => $itemA->id,
            'sku' => $itemA->sku,
            'item_name' => $itemA->name,
            'requested_qty' => 1,
            'packed_qty' => 1,
        ]);
        $this->actingAs($this->user)
            ->postJson(route('inventory.api.confirm-ship-stock-out'), ['order_id' => $soHeader->id])
            ->assertStatus(422);

        // 4. Record Blind Physical Count (8 instead of 10 -> -2 variance) & Submit -> Reveals System Qty & Variance
        $lineId = (int) $startRes->json('session.lines.0.id');
        $this->actingAs($this->user)->postJson(route('inventory.api.cycle-counts.record', ['id' => $ccId]), [
            'counts' => [
                ['line_id' => $lineId, 'counted_qty' => 8, 'notes' => 'Counted 8 tins on shelf'],
            ],
        ])->assertOk();

        $subRes = $this->actingAs($this->user)->postJson(route('inventory.api.cycle-counts.submit', ['id' => $ccId]))
            ->assertOk()
            ->assertJsonPath('session.status', 'SUBMITTED')
            ->assertJsonPath('session.blind_masked', false);
        $this->assertEquals(10.0, (float) $subRes->json('session.lines.0.system_qty'));
        $this->assertEquals(-2.0, (float) $subRes->json('session.lines.0.variance_qty'));
        $this->assertEquals(-8000.00, (float) $subRes->json('session.lines.0.variance_value'));

        // 5. Approve & Auto-Post Variance -> Unfreezes Bin, Auto-Posts COUNT_VARIANCE ADJ-* & GL Journal
        $appRes = $this->actingAs($this->user)->postJson(route('inventory.api.cycle-counts.approve-post', ['id' => $ccId]))
            ->assertOk()
            ->assertJsonPath('session.status', 'APPROVED_POSTED');

        $this->assertFalse((bool) $this->bin->fresh()->is_count_frozen);
        $autoAdjNo = $appRes->json('session.generated_adjustment_no');
        $this->assertStringStartsWith('ADJ-2026-', (string) $autoAdjNo);
        $this->assertEquals(8.0, (float) $itemA->fresh()->current_stock);
        $this->assertSame('POSTED', StockAdjustment::findOrFail($appRes->json('session.generated_adjustment_id'))->status);
        $this->assertDatabaseHas('inventory_ledger', [
            'inventory_item_id' => $itemA->id,
            'transaction_type' => 'ADJUSTMENT_OUT',
            'reference_no' => $autoAdjNo,
            'quantity_change' => -2.00,
            'after_quantity' => 8.00,
        ]);
    }
}

