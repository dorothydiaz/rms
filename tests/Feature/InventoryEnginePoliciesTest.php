<?php

namespace Tests\Feature;

use App\Models\Accounting\AcctFiscalPeriod;
use App\Models\Accounting\AcctFiscalYear;
use App\Models\Accounting\ChartOfAccount;
use App\Models\Accounting\GlJournalHeader;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\InventoryPolicy;
use App\Models\Inventory\StockCostLayer;
use App\Models\Inventory\StockLedger;
use App\Models\User;
use App\Services\Inventory\InventoryCostingService;
use App\Services\Inventory\InventoryDocumentEngine;
use App\Services\Inventory\InventoryPolicyService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class InventoryEnginePoliciesTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;
    protected Branch $branch;
    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::create([
            'company_code' => 'ENG-CO',
            'company_legal_name' => 'Core Engine Inventory Corp.',
            'company_trade_name' => 'Core Engine Corp',
            'company_tax_id' => '000-888-999-000',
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
            'branch_name' => 'Main Warehouse Branch',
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
            'account_code' => '1200',
            'account_name' => 'Inventory Asset',
            'account_type' => 'ASSET',
            'normal_balance' => 'DEBIT',
            'cash_flow_category' => 'OPERATING',
            'system_role' => 'INVENTORY_ASSET',
            'is_active' => true,
        ]);

        ChartOfAccount::create([
            'company_id' => (string) $this->company->company_id,
            'account_code' => '5000',
            'account_name' => 'Cost of Goods Sold',
            'account_type' => 'COGS',
            'normal_balance' => 'DEBIT',
            'cash_flow_category' => 'OPERATING',
            'system_role' => 'COGS',
            'is_active' => true,
        ]);

        ChartOfAccount::create([
            'company_id' => (string) $this->company->company_id,
            'account_code' => '2110',
            'account_name' => 'GRNI Accrued Purchases',
            'account_type' => 'LIABILITY',
            'normal_balance' => 'CREDIT',
            'cash_flow_category' => 'OPERATING',
            'system_role' => 'GRNI_ACCRUED_PURCHASES',
            'is_active' => true,
        ]);
    }

    private function actAsAdmin()
    {
        return $this->actingAs($this->user)->withSession([
            'active_company_id' => $this->company->company_id,
            'active_branch_id' => $this->branch->branch_id,
        ]);
    }

    public function test_policy_precedence_and_ui_routes_work(): void
    {
        $this->actAsAdmin()->get('/inventory/configuration/movement-flows')
            ->assertOk()
            ->assertSee('Inventory Policies, Costing &amp; Period Lock', false)
            ->assertSee('Global Inventory Engine Policy', false);

        // Save Global (block), Category (allow), Warehouse (block), Bin (allow)
        $this->actAsAdmin()->postJson('/inventory/api/policies/save', [
            'scope_type' => 'GLOBAL',
            'allow_negative_stock' => false,
            'block_lot_serial_negative' => true,
            'negative_fallback_cost_mode' => 'WEIGHTED_AVG',
            'default_valuation_method' => 'FIFO',
            'gl_posting_mode' => 'AUTO_POST',
            'enforce_period_lock' => true,
            'adjustment_approval_threshold' => 2500,
        ])->assertOk();

        $catRes = $this->actAsAdmin()->postJson('/inventory/api/policies/save', [
            'scope_type' => 'CATEGORY',
            'scope_id' => 'Produce',
            'scope_label' => 'Produce',
            'allow_negative_stock' => true,
            'block_lot_serial_negative' => true,
            'negative_fallback_cost_mode' => 'LAST_PURCHASE',
            'default_valuation_method' => 'FIFO',
            'gl_posting_mode' => 'AUTO_POST',
            'enforce_period_lock' => true,
            'adjustment_approval_threshold' => 2500,
        ])->assertOk();

        $this->actAsAdmin()->postJson('/inventory/api/policies/save', [
            'scope_type' => 'WAREHOUSE',
            'scope_id' => 'WH-MAIN',
            'scope_label' => 'Main Warehouse',
            'allow_negative_stock' => false,
            'block_lot_serial_negative' => true,
            'negative_fallback_cost_mode' => 'WEIGHTED_AVG',
            'default_valuation_method' => 'FIFO',
            'gl_posting_mode' => 'AUTO_POST',
            'enforce_period_lock' => true,
            'adjustment_approval_threshold' => 2500,
        ])->assertOk();

        $this->actAsAdmin()->postJson('/inventory/api/policies/save', [
            'scope_type' => 'BIN',
            'scope_id' => 'BIN-EXP-01',
            'scope_label' => 'Express Bin 01',
            'allow_negative_stock' => true,
            'block_lot_serial_negative' => true,
            'negative_fallback_cost_mode' => 'LAST_PURCHASE',
            'default_valuation_method' => 'FIFO',
            'gl_posting_mode' => 'AUTO_POST',
            'enforce_period_lock' => true,
            'adjustment_approval_threshold' => 2500,
        ])->assertOk();

        $svc = app(InventoryPolicyService::class);
        $cid = (int) $this->company->company_id;

        $this->assertFalse($svc->resolvePolicy($cid)['allow_negative_stock']);
        $this->assertTrue($svc->resolvePolicy($cid, null, null, 'Produce')['allow_negative_stock']);
        $this->assertFalse($svc->resolvePolicy($cid, 'WH-MAIN', null, 'Produce')['allow_negative_stock']);
        $this->assertTrue($svc->resolvePolicy($cid, 'WH-MAIN', 'BIN-EXP-01', 'Produce')['allow_negative_stock']);

        // Cannot delete global; can delete override
        $globalId = InventoryPolicy::where('scope_type', 'GLOBAL')->firstOrFail()->id;
        $this->actAsAdmin()->deleteJson("/inventory/api/policies/{$globalId}")->assertStatus(422);

        $catPolicyId = (int) $catRes->json('policy.id');
        $this->actAsAdmin()->deleteJson("/inventory/api/policies/{$catPolicyId}")->assertOk();
    }

    public function test_accounting_period_lock_blocks_locked_dates_on_stock_in(): void
    {
        $item = InventoryItem::create([
            'sku' => 'LOCK-001', 'name' => 'Flour Sack', 'category' => 'Dry Goods',
            'uom' => 'KG', 'cost_price' => 50, 'selling_price' => 0, 'current_stock' => 0,
            'min_stock' => 5, 'max_stock' => 100, 'storage_location' => 'Main', 'is_active' => true,
        ]);

        // Attempt to receive into LOCKED October 2026 period -> blocked 422
        $res = $this->actAsAdmin()->postJson('/inventory/api/receive-stock', [
            'vendor_name' => 'Dry Goods Supplier Inc.',
            'delivery_location' => 'Main Warehouse',
            'received_at' => '2026-10-15',
            'items' => [[
                'sku' => $item->sku,
                'name' => $item->name,
                'unit' => 'KG',
                'received_qty' => 10,
                'rejected_qty' => 0,
                'unit_cost' => 50,
            ]],
        ]);
        $res->assertStatus(422);
        $this->assertStringContainsString('Accounting Period Lock', (string) $res->json('message'));

        // Open November 2026 period -> allowed
        $okRes = $this->actAsAdmin()->postJson('/inventory/api/receive-stock', [
            'vendor_name' => 'Dry Goods Supplier Inc.',
            'delivery_location' => 'Main Warehouse',
            'received_at' => '2026-11-15',
            'items' => [[
                'sku' => $item->sku,
                'name' => $item->name,
                'unit' => 'KG',
                'received_qty' => 10,
                'rejected_qty' => 0,
                'unit_cost' => 50,
            ]],
        ]);
        $okRes->assertOk();
        $this->assertEquals(10.0, (float) $item->fresh()->current_stock);
    }

    public function test_negative_stock_blocks_lot_items_but_allows_bulk_with_delayed_grn_auto_revaluation(): void
    {
        InventoryPolicy::create([
            'company_id' => $this->company->company_id,
            'scope_type' => 'GLOBAL',
            'scope_label' => 'Global Default',
            'allow_negative_stock' => true,
            'block_lot_serial_negative' => true,
            'negative_fallback_cost_mode' => 'WEIGHTED_AVG',
            'default_valuation_method' => 'FIFO',
            'gl_posting_mode' => 'AUTO_POST',
            'enforce_period_lock' => true,
            'adjustment_approval_threshold' => 5000,
        ]);

        $lotItem = InventoryItem::create([
            'sku' => 'LOT-BEEF', 'name' => 'Wagyu Ribeye', 'category' => 'Meat',
            'uom' => 'KG', 'cost_price' => 500, 'selling_price' => 900, 'current_stock' => 0,
            'min_stock' => 2, 'max_stock' => 50, 'storage_location' => 'Freezer', 'is_active' => true,
            'metadata' => ['tracking_by' => 'lots'],
        ]);

        $bulkItem = InventoryItem::create([
            'sku' => 'BULK-BOX', 'name' => 'Takeout Boxes', 'category' => 'Packaging',
            'uom' => 'PCS', 'cost_price' => 10.00, 'selling_price' => 0, 'current_stock' => 0,
            'min_stock' => 50, 'max_stock' => 1000, 'storage_location' => 'Dry Rack', 'is_active' => true,
            'metadata' => ['tracking_by' => 'none'],
        ]);

        $policySvc = app(InventoryPolicyService::class);
        $costingSvc = app(InventoryCostingService::class);

        // 1. Lot-tracked item strictly blocked even when global allows negative stock
        $this->expectExceptionOnceOrAssert(function () use ($policySvc, $lotItem) {
            $policySvc->assertStockDeductionAllowed($lotItem, 0.0, 2.0, [
                'company_id' => $this->company->company_id,
            ]);
        }, 'Lot/Serial');

        // 2. Non-lot bulk item allowed to drop to -5 at fallback cost ₱10.00/PCS
        $check = $policySvc->assertStockDeductionAllowed($bulkItem, 0.0, 5.0, [
            'company_id' => $this->company->company_id,
        ]);
        $this->assertTrue($check['is_negative']);
        $this->assertEquals(10.0, $check['fallback_unit_cost']);

        $consumeRes = $costingSvc->consumeLayers([
            'company_id' => $this->company->company_id,
            'branch_id' => $this->branch->branch_id,
            'item' => $bulkItem,
            'qty' => 5,
            'consuming_doc_type' => 'STOCK_OUT',
            'consuming_doc_id' => '101',
            'consuming_doc_no' => 'OUT-2026-0101',
            'fallback_unit_cost' => $check['fallback_unit_cost'],
            'allow_negative' => true,
        ]);
        $this->assertNotNull($consumeRes['deficit_layer']);
        $this->assertEquals(-5.0, (float) $consumeRes['deficit_layer']->remaining_qty);

        // 3. Delayed GRN arrives at ₱14.00/PCS for 20 PCS -> settles 5 deficit units with variance +₱20.00 ((14-10)*5)
        $revalRes = $costingSvc->recordInboundLayer([
            'company_id' => $this->company->company_id,
            'branch_id' => $this->branch->branch_id,
            'item' => $bulkItem,
            'qty' => 20,
            'unit_cost' => 14.00,
            'source_doc_type' => 'GOODS_RECEIPT',
            'source_doc_id' => '55',
            'source_doc_no' => 'GRN-2026-0055',
            'received_at' => '2026-11-20',
            'performed_by' => 'Receiver 1',
            'valuation_method' => 'FIFO',
        ]);

        $this->assertEquals(5.0, $revalRes['settled_deficit_qty']);
        $this->assertEquals(20.00, $revalRes['revaluation_variance']);
        $this->assertEquals(15.0, (float) $revalRes['layer']->remaining_qty);
        $this->assertNotNull($revalRes['revaluation_journal']);
        $this->assertEquals('POSTED', $revalRes['revaluation_journal']->status);

        $revalLedger = StockLedger::where('transaction_type', 'NEGATIVE_STOCK_REVALUATION')->first();
        $this->assertNotNull($revalLedger);
        $this->assertEquals(20.00, (float) $revalLedger->total_value);
    }

    public function test_fifo_cost_layers_and_atomic_document_reversal_with_rev_prefix_and_gl_reversal(): void
    {
        $item = InventoryItem::create([
            'sku' => 'FIFO-OIL', 'name' => 'Cooking Oil', 'category' => 'Pantry',
            'uom' => 'L', 'cost_price' => 100, 'selling_price' => 0, 'current_stock' => 20,
            'min_stock' => 2, 'max_stock' => 100, 'storage_location' => 'Main', 'is_active' => true,
            'metadata' => ['tracking_by' => 'none'],
        ]);

        $costingSvc = app(InventoryCostingService::class);
        $docEngine = app(InventoryDocumentEngine::class);

        // Enforce state transition rules
        $docEngine->assertTransitionAllowed('DRAFT', 'POSTED');
        $docEngine->assertTransitionAllowed('POSTED', 'REVERSED');
        $this->expectExceptionOnceOrAssert(fn () => $docEngine->assertTransitionAllowed('POSTED', 'DRAFT'), 'immutable');

        // Layer 1: 10 L @ ₱100
        $costingSvc->recordInboundLayer([
            'company_id' => $this->company->company_id,
            'branch_id' => $this->branch->branch_id,
            'item' => $item,
            'qty' => 10,
            'unit_cost' => 100,
            'source_doc_type' => 'GOODS_RECEIPT',
            'source_doc_id' => '1',
            'source_doc_no' => 'GRN-2026-0001',
            'received_at' => '2026-11-01 09:00:00',
            'valuation_method' => 'FIFO',
        ]);
        // Layer 2: 10 L @ ₱120
        $costingSvc->recordInboundLayer([
            'company_id' => $this->company->company_id,
            'branch_id' => $this->branch->branch_id,
            'item' => $item,
            'qty' => 10,
            'unit_cost' => 120,
            'source_doc_type' => 'GOODS_RECEIPT',
            'source_doc_id' => '2',
            'source_doc_no' => 'GRN-2026-0002',
            'received_at' => '2026-11-02 09:00:00',
            'valuation_method' => 'FIFO',
        ]);

        // Consume 15 L via FIFO => (10 * 100) + (5 * 120) = ₱1,600.00
        $out = $costingSvc->consumeLayers([
            'company_id' => $this->company->company_id,
            'branch_id' => $this->branch->branch_id,
            'item' => $item,
            'qty' => 15,
            'consuming_doc_type' => 'STOCK_OUT',
            'consuming_doc_id' => '999',
            'consuming_doc_no' => 'OUT-2026-0999',
            'valuation_method' => 'FIFO',
        ]);
        $this->assertEquals(1600.00, $out['total_cost']);

        // Record immutable ledger entry & perpetual GL journal for OUT-2026-0999
        $item->current_stock = 5;
        $item->save();
        StockLedger::create([
            'transaction_uuid' => (string) Str::uuid(),
            'branch_id' => $this->branch->branch_id,
            'sku' => $item->sku,
            'inventory_item_id' => $item->id,
            'item_name' => $item->name,
            'transaction_type' => 'STOCK_OUT',
            'reference_type' => 'STOCK_OUT',
            'reference_id' => 999,
            'reference_no' => 'OUT-2026-0999',
            'before_quantity' => 20,
            'quantity_change' => -15,
            'after_quantity' => 5,
            'unit_cost' => 106.67,
            'total_value' => 1600.00,
            'performed_by' => 'Dispatcher',
        ]);

        $gl = $docEngine->postPerpetualGlJournal([
            'company_id' => $this->company->company_id,
            'branch_id' => $this->branch->branch_id,
            'journal_date' => '2026-11-15',
            'source_document_type' => 'STOCK_OUT',
            'source_document_id' => '999',
            'source_document_number' => 'OUT-2026-0999',
            'description' => 'Perpetual COGS for OUT-2026-0999',
            'lines' => [
                ['system_role' => 'COGS', 'debit' => 1600, 'credit' => 0],
                ['system_role' => 'INVENTORY_ASSET', 'debit' => 0, 'credit' => 1600],
            ],
        ]);
        $this->assertNotNull($gl);
        $this->assertEquals('POSTED', $gl->status);

        // Reverse OUT-2026-0999 via HTTP API endpoint -> produces REV-OUT-2026-0999
        $revRes = $this->actAsAdmin()->postJson('/inventory/api/policies/reverse-document', [
            'original_doc_type' => 'STOCK_OUT',
            'original_doc_id' => '999',
            'original_doc_no' => 'OUT-2026-0999',
            'reversal_reason' => 'Wrong quantity picked',
            'reversal_date' => '2026-11-16',
            'journal_id' => $gl->journal_id,
        ]);
        $revRes->assertOk();
        $this->assertEquals('REV-OUT-2026-0999', $revRes->json('data.reversal.reversal_doc_no'));

        // Stock restored to 20 L, both FIFO layers restored to 10 L each, GL journal reversed
        $this->assertEquals(20.0, (float) $item->fresh()->current_stock);
        $layers = StockCostLayer::where('inventory_item_id', $item->id)->orderBy('id')->get();
        $this->assertEquals(10.0, (float) $layers[0]->remaining_qty);
        $this->assertFalse($layers[0]->is_closed);
        $this->assertEquals(10.0, (float) $layers[1]->remaining_qty);
        $this->assertEquals('REVERSED', GlJournalHeader::where('journal_id', $gl->journal_id)->value('status'));

        // Duplicate reversal blocked
        $this->actAsAdmin()->postJson('/inventory/api/policies/reverse-document', [
            'original_doc_type' => 'STOCK_OUT',
            'original_doc_id' => '999',
            'original_doc_no' => 'OUT-2026-0999',
            'reversal_reason' => 'Duplicate test',
            'reversal_date' => '2026-11-16',
        ])->assertStatus(422);
    }

    private function expectExceptionOnceOrAssert(callable $fn, string $needle): void
    {
        try {
            $fn();
            $this->fail("Expected DomainException containing '{$needle}' was not thrown.");
        } catch (DomainException $e) {
            $this->assertStringContainsString($needle, $e->getMessage());
        }
    }
}

