<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Inventory\BranchStockBalance;
use App\Models\Inventory\GoodsReceipt;
use App\Models\Inventory\InventoryCategory;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\StockLedger;
use App\Models\Purchase\ProcurementVendor;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Purchase\PurchaseOrderItem;
use App\Models\ReorderingRule;
use App\Models\User;
use App\Services\Inventory\InventoryValuationReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class InventoryQaFixesTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;
    protected Company $company;
    protected Branch $mainBranch;
    protected Branch $otherBranch;
    protected ProcurementVendor $vendorA;
    protected ProcurementVendor $vendorB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::create([
            'company_code' => 'COMP-QA',
            'company_legal_name' => 'RMS QA Test Corp.',
            'company_trade_name' => 'RMS QA',
            'base_currency' => 'PHP',
            'company_is_active' => true,
        ]);

        $this->mainBranch = Branch::create([
            'company_id' => $this->company->company_id,
            'branch_code' => 'BR-MAIN',
            'branch_name' => 'Main Commissary',
            'branch_role' => 'CENTRAL_COMMISSARY',
            'can_supply_branches' => true,
            'branch_is_active' => true,
        ]);

        $this->otherBranch = Branch::create([
            'company_id' => $this->company->company_id,
            'branch_code' => 'BR-BGC',
            'branch_name' => 'BGC Branch',
            'branch_role' => 'RETAIL_KIOSK',
            'branch_is_active' => true,
        ]);

        $this->user = User::create([
            'username' => 'qa.inventory',
            'full_name' => 'Inventory QA Supervisor',
            'email' => 'qa.inventory@rms-test.local',
            'password' => bcrypt('password123'),
            'role' => 'Manager',
            'status' => 'Active',
        ]);

        InventoryCategory::create([
            'name' => 'Raw Ingredients',
            'slug' => 'raw-ingredients',
            'code' => 'RAW',
            'level' => 1,
            'is_active' => true,
        ]);

        $this->vendorA = ProcurementVendor::create([
            'vendor_code' => 'VND-QA-A',
            'legal_name' => 'Alpha Food Supply Corp.',
            'trade_name' => 'Alpha Supply',
            'category' => 'Raw Ingredients',
            'is_active' => true,
        ]);

        $this->vendorB = ProcurementVendor::create([
            'vendor_code' => 'VND-QA-B',
            'legal_name' => 'Beta Cold Chain Co.',
            'trade_name' => 'Beta Cold',
            'category' => 'Raw Ingredients',
            'is_active' => true,
        ]);
    }

    protected function actingInMainBranch()
    {
        return $this->actingAs($this->user)->withSession([
            'active_company_id' => $this->company->company_id,
            'active_branch_id' => $this->mainBranch->branch_id,
        ]);
    }

    protected function makeItem(string $sku, string $name, float $cost = 100.0, float $stock = 0.0): InventoryItem
    {
        return InventoryItem::create([
            'sku' => $sku,
            'name' => $name,
            'category' => 'Raw Ingredients',
            'uom' => 'KG',
            'cost_price' => $cost,
            'selling_price' => round($cost * 1.4, 2),
            'current_stock' => $stock,
            'min_stock' => 10.0,
            'max_stock' => 50.0,
            'storage_location' => 'Main Commissary',
            'is_active' => true,
        ]);
    }

    public function test_bidirectional_sync_between_reordering_rules_and_item_master(): void
    {
        $item = $this->makeItem('SYNC-BEANS-01', 'Single Origin Arabica Beans', 450.0, 12.0);

        // 1. Save rule in Reordering Rules Control Tower -> must sync Item Master fields & metadata
        $saveRuleRes = $this->actingInMainBranch()->postJson(route('inventory.api.reorder-rules.save'), [
            'branch_id' => $this->mainBranch->branch_id,
            'branch_name' => $this->mainBranch->branch_name,
            'product_id' => $item->id,
            'product_sku' => $item->sku,
            'product_name' => $item->name,
            'category' => $item->category,
            'uom' => $item->uom,
            'strategy' => 'commissary_push',
            'min_stock' => 25,
            'max_stock' => 90,
            'moq' => 15,
            'safety_buffer' => 8,
            'lead_time_days' => 5,
            'action_route' => 'purchase_order',
            'preferred_vendor_id' => $this->vendorA->id,
            'preferred_vendor_name' => $this->vendorA->legal_name,
            'auto_generate_draft' => true,
            'is_active' => true,
        ]);
        $saveRuleRes->assertOk()->assertJsonPath('success', true);
        $ruleId = (int) $saveRuleRes->json('rule.id');

        $item->refresh();
        $this->assertEquals(25.0, (float) $item->min_stock);
        $this->assertEquals(90.0, (float) $item->max_stock);
        $this->assertEquals(8.0, (float) ($item->metadata['safety_stock'] ?? 0));
        $this->assertEquals(5, (int) ($item->metadata['lead_time_days'] ?? 0));
        $this->assertEquals(15.0, (float) ($item->metadata['reorder_moq'] ?? 0));
        $this->assertSame('commissary_push', $item->metadata['reorder_strategy'] ?? null);

        // 2. Edit Item Master Reordering Tab -> must sync back to ReorderingRule
        $saveItemRes = $this->actingInMainBranch()->postJson(route('inventory.api.items.save'), [
            'id' => $item->id,
            'sku' => $item->sku,
            'name' => $item->name,
            'category' => $item->category,
            'uom' => $item->uom,
            'cost_price' => 450,
            'selling_price' => 650,
            'min_stock' => 40,
            'target_stock' => 120,
            'safety_stock' => 12,
            'lead_time_days' => 7,
            'reorder_moq' => 20,
            'reorder_strategy' => 'jit_order',
            'reorder_action_route' => 'PO',
            'reorder_auto_draft' => false,
            'reorder_sync_rule' => true,
        ]);
        $saveItemRes->assertOk()->assertJsonPath('success', true);

        $rule = ReorderingRule::findOrFail($ruleId);
        $this->assertEquals(40.0, (float) $rule->min_stock);
        $this->assertEquals(120.0, (float) $rule->max_stock);
        $this->assertEquals(12.0, (float) $rule->safety_buffer);
        $this->assertEquals(7, (int) $rule->lead_time_days);
        $this->assertEquals(20.0, (float) $rule->moq);
        $this->assertSame('jit_back_to_back', $rule->strategy);

        // 3. Hydrated Item Master API exposes live synced rule info
        $itemsRes = $this->actingInMainBranch()->getJson(route('inventory.api.items.index'));
        $itemsRes->assertOk();
        $hydrated = collect($itemsRes->json('items'))->firstWhere('id', $item->id);
        $this->assertNotNull($hydrated);
        $this->assertEquals(40.0, (float) $hydrated['min_stock']);
        $this->assertEquals(120.0, (float) $hydrated['target_stock']);
        $this->assertSame($rule->rule_code, $hydrated['reordering_rule']['rule_code']);
    }

    public function test_selective_batch_draft_can_combine_selected_items_into_single_canonical_draft_po(): void
    {
        $item1 = $this->makeItem('COMB-01', 'Sugar Syrup', 60.0, 2.0);
        $item2 = $this->makeItem('COMB-02', 'Creamer Base', 90.0, 3.0);
        $item3 = $this->makeItem('COMB-03', 'Matcha Powder', 200.0, 1.0);

        foreach ([[$item1, 5.0], [$item2, 6.0], [$item3, 4.0]] as [$it, $qty]) {
            BranchStockBalance::create([
                'company_id' => $this->company->company_id,
                'branch_id' => $this->mainBranch->branch_id,
                'inventory_item_id' => $it->id,
                'sku' => $it->sku,
                'on_hand_qty' => $qty,
                'reserved_qty' => 0,
            ]);
        }

        $r1 = ReorderingRule::create([
            'rule_code' => 'RUL-QA-001',
            'branch_id' => $this->mainBranch->branch_id,
            'branch_name' => $this->mainBranch->branch_name,
            'product_id' => $item1->id,
            'product_sku' => $item1->sku,
            'product_name' => $item1->name,
            'category' => 'Raw Ingredients',
            'uom' => 'KG',
            'strategy' => 'min_max',
            'min_stock' => 20,
            'max_stock' => 50,
            'moq' => 10,
            'lead_time_days' => 3,
            'action_route' => 'purchase_order',
            'preferred_vendor_id' => $this->vendorA->id,
            'preferred_vendor_name' => $this->vendorA->legal_name,
            'is_active' => true,
        ]);

        $r2 = ReorderingRule::create([
            'rule_code' => 'RUL-QA-002',
            'branch_id' => $this->mainBranch->branch_id,
            'branch_name' => $this->mainBranch->branch_name,
            'product_id' => $item2->id,
            'product_sku' => $item2->sku,
            'product_name' => $item2->name,
            'category' => 'Raw Ingredients',
            'uom' => 'KG',
            'strategy' => 'min_max',
            'min_stock' => 20,
            'max_stock' => 40,
            'moq' => 5,
            'lead_time_days' => 4,
            'action_route' => 'purchase_order',
            'preferred_vendor_id' => $this->vendorB->id,
            'preferred_vendor_name' => $this->vendorB->legal_name,
            'is_active' => true,
        ]);

        $r3 = ReorderingRule::create([
            'rule_code' => 'RUL-QA-003',
            'branch_id' => $this->mainBranch->branch_id,
            'branch_name' => $this->mainBranch->branch_name,
            'product_id' => $item3->id,
            'product_sku' => $item3->sku,
            'product_name' => $item3->name,
            'category' => 'Raw Ingredients',
            'uom' => 'KG',
            'strategy' => 'min_max',
            'min_stock' => 15,
            'max_stock' => 30,
            'moq' => 5,
            'lead_time_days' => 2,
            'action_route' => 'purchase_order',
            'preferred_vendor_id' => $this->vendorA->id,
            'preferred_vendor_name' => $this->vendorA->legal_name,
            'is_active' => true,
        ]);

        // Select ONLY r1 & r2 (exclude r3), override UOM on r1, and combine into 1 single PO for vendorA
        $res = $this->actingInMainBranch()->postJson(route('inventory.api.reorder-rules.generate-drafts'), [
            'rule_ids' => [$r1->id, $r2->id],
            'combine_into_single_po' => true,
            'target_vendor_id' => $this->vendorA->id,
            'custom_uoms' => [$r1->id => 'SACK'],
        ]);

        $res->assertOk()->assertJsonPath('success', true);
        $createdPos = $res->json('created_purchase_orders');
        $this->assertCount(1, $createdPos);

        $poNo = $createdPos[0]['po_number'];
        $this->assertMatchesRegularExpression('/^PO-\d{4}-\d{4,}$/', $poNo);

        $po = PurchaseOrder::with('items')->where('po_number', $poNo)->firstOrFail();
        $this->assertSame('Draft PO', $po->status);
        $this->assertSame($this->vendorA->id, (int) $po->vendor_id);
        $this->assertCount(2, $po->items);

        $line1 = $po->items->firstWhere('sku', 'COMB-01');
        $this->assertNotNull($line1);
        $this->assertSame('SACK', $line1->uom);

        $skus = $po->items->pluck('sku')->sort()->values()->all();
        $this->assertSame(['COMB-01', 'COMB-02'], $skus);
        $this->assertDatabaseMissing('purchase_order_lines', ['sku' => 'COMB-03']);
    }

    public function test_draft_po_is_excluded_from_stock_in_until_approved_and_completed_po_stays_in_tracker(): void
    {
        $item = $this->makeItem('GATE-OAT-01', 'Barista Oat Milk', 120.0, 0.0);

        $draftPo = PurchaseOrder::create([
            'po_number' => 'PO-2026-0901',
            'po_type' => 'automated_replenishment',
            'vendor_id' => $this->vendorA->id,
            'vendor_name' => $this->vendorA->legal_name,
            'order_date' => now()->toDateString(),
            'delivery_location' => $this->mainBranch->branch_name,
            'status' => 'Draft PO',
            'subtotal' => 1200.0,
            'gross_total' => 1200.0,
        ]);
        $poLine = PurchaseOrderItem::create([
            'purchase_order_id' => $draftPo->id,
            'sku' => $item->sku,
            'item_name' => $item->name,
            'uom' => $item->uom,
            'quantity' => 10,
            'unit_price' => 120.0,
            'total_amount' => 1200.0,
            'received_quantity' => 0,
            'status' => 'PENDING',
        ]);

        // 1. Draft PO must NOT appear in Stock In data API
        $stockInBefore = $this->actingInMainBranch()->getJson(route('inventory.api.stock-in-data'));
        $stockInBefore->assertOk();
        $this->assertNull(collect($stockInBefore->json('data.purchaseOrders'))->firstWhere('po_number', $draftPo->po_number));

        // 2. Attempting to receive Stock In against Draft PO must be rejected with 422
        $blockedRecv = $this->actingInMainBranch()->postJson(route('inventory.api.receive-stock'), [
            'po_number' => $draftPo->po_number,
            'vendor_id' => $this->vendorA->vendor_code,
            'vendor_name' => $this->vendorA->legal_name,
            'delivery_location' => $this->mainBranch->branch_name,
            'intake_uuid' => (string) Str::uuid(),
            'items' => [[
                'purchase_order_item_id' => $poLine->id,
                'sku' => $item->sku,
                'name' => $item->name,
                'unit' => $item->uom,
                'received_qty' => 10,
                'unit_cost' => 120.0,
            ]],
        ]);
        $blockedRecv->assertStatus(422);

        // 3. Approve / Issue PO via Purchase workflow -> now appears in Stock In and can be received
        $draftPo->update(['status' => 'Approved / Issued']);
        $stockInIssued = $this->actingInMainBranch()->getJson(route('inventory.api.stock-in-data'));
        $stockInIssued->assertOk();
        $this->assertNotNull(collect($stockInIssued->json('data.purchaseOrders'))->firstWhere('po_number', $draftPo->po_number));

        $recvOk = $this->actingInMainBranch()->postJson(route('inventory.api.receive-stock'), [
            'po_number' => $draftPo->po_number,
            'vendor_id' => $this->vendorA->vendor_code,
            'vendor_name' => $this->vendorA->legal_name,
            'delivery_location' => $this->mainBranch->branch_name,
            'intake_uuid' => (string) Str::uuid(),
            'items' => [[
                'purchase_order_item_id' => $poLine->id,
                'sku' => $item->sku,
                'name' => $item->name,
                'unit' => $item->uom,
                'received_qty' => 10,
                'unit_cost' => 120.0,
            ]],
        ]);
        $recvOk->assertOk()->assertJsonPath('success', true);
        $grnNumber = $recvOk->json('grn_number');

        // 4. After full receipt, PO remains visible in Stock In tracker history as Fully Received + in Match Board
        $stockInAfter = $this->actingInMainBranch()->getJson(route('inventory.api.stock-in-data'));
        $stockInAfter->assertOk();
        $trackedPo = collect($stockInAfter->json('data.purchaseOrders'))->firstWhere('po_number', $draftPo->po_number);
        $this->assertNotNull($trackedPo);
        $this->assertSame('Fully Received', $trackedPo['status']);

        $matchBoardRes = $this->actingInMainBranch()->getJson(route('inventory.api.stock-in.match-board'));
        $matchBoardRes->assertOk();
        $this->assertNotNull(collect($matchBoardRes->json('board'))->firstWhere('grn_number', $grnNumber));
    }

    public function test_stock_card_ledger_catches_successful_grn_and_legacy_null_branch_entries_while_isolating_other_branches(): void
    {
        $item = $this->makeItem('SC-FLOUR-01', 'Bread Flour 25kg', 950.0, 0.0);

        // Post direct GRN via apiReceiveStock in Main Branch context
        $recvRes = $this->actingInMainBranch()->postJson(route('inventory.api.receive-stock'), [
            'vendor_id' => $this->vendorA->vendor_code,
            'vendor_name' => $this->vendorA->legal_name,
            'delivery_location' => $this->mainBranch->branch_name,
            'reason_code' => 'Direct Inbound Intake',
            'intake_uuid' => (string) Str::uuid(),
            'items' => [[
                'sku' => $item->sku,
                'name' => $item->name,
                'unit' => $item->uom,
                'received_qty' => 8,
                'unit_cost' => 950.0,
            ]],
        ]);
        $recvRes->assertOk()->assertJsonPath('success', true);
        $grnNumber = $recvRes->json('grn_number');

        $ledgerRow = StockLedger::where('reference_no', $grnNumber)->firstOrFail();
        $this->assertSame($this->mainBranch->branch_id, (int) $ledgerRow->branch_id);

        // Add legacy NULL branch row (must still be visible) and an Other Branch row (must remain isolated)
        StockLedger::create([
            'transaction_uuid' => (string) Str::uuid(),
            'branch_id' => null,
            'sku' => $item->sku,
            'inventory_item_id' => $item->id,
            'item_name' => $item->name,
            'transaction_type' => 'PURCHASE_RECEIPT',
            'reference_type' => 'goods_receipts',
            'reference_no' => 'GRN-LEGACY-NULL',
            'before_quantity' => 0,
            'quantity_change' => 2,
            'after_quantity' => 2,
            'unit_cost' => 950.0,
            'total_value' => 1900.0,
            'performed_by' => 'Legacy',
            'created_at' => now()->subMinute(),
        ]);

        StockLedger::create([
            'transaction_uuid' => (string) Str::uuid(),
            'branch_id' => $this->otherBranch->branch_id,
            'sku' => $item->sku,
            'inventory_item_id' => $item->id,
            'item_name' => $item->name,
            'transaction_type' => 'PURCHASE_RECEIPT',
            'reference_type' => 'goods_receipts',
            'reference_no' => 'GRN-OTHER-BRANCH',
            'before_quantity' => 0,
            'quantity_change' => 50,
            'after_quantity' => 50,
            'unit_cost' => 950.0,
            'total_value' => 47500.0,
            'performed_by' => 'Other Branch',
            'created_at' => now(),
        ]);

        $scRes = $this->actingInMainBranch()->getJson(route('inventory.api.reports.stock-card', [
            'item_id' => $item->id,
            'from_date' => now()->subDay()->toDateString(),
            'to_date' => now()->toDateString(),
        ]));
        $scRes->assertOk()->assertJsonPath('success', true);

        $refs = collect($scRes->json('report.entries'))->pluck('reference_no')->all();
        $this->assertContains($grnNumber, $refs);
        $this->assertContains('GRN-LEGACY-NULL', $refs);
        $this->assertNotContains('GRN-OTHER-BRANCH', $refs);
        $this->assertEquals(10.0, (float) $scRes->json('report.closing_qty'));

        // Also verify Point-in-Time picks up the posted GRN and legacy null row for Main Branch
        $pit = app(InventoryValuationReportService::class)->getPointInTimeValuationReport(
            now()->toDateString(),
            $this->company->company_id,
            $this->mainBranch->branch_id
        );
        $pitRow = collect($pit['items'] ?? $pit['rows'] ?? [])->firstWhere('sku', $item->sku);
        $this->assertNotNull($pitRow);
        $this->assertEquals(10.0, (float) $pitRow['qty_on_hand']);

        // Direct Inbound also surfaces in Match Board with DIRECT_NO_PO
        $board = $this->actingInMainBranch()->getJson(route('inventory.api.stock-in.match-board'));
        $board->assertOk();
        $directRow = collect($board->json('board'))->firstWhere('grn_number', $grnNumber);
        $this->assertNotNull($directRow);
        $this->assertSame('DIRECT_NO_PO', $directRow['three_way_match_status']);
    }

    public function test_posted_grns_and_three_way_match_ux_redesign_renders_cleanly(): void
    {
        $res = $this->actingInMainBranch()->get(route('inventory.stock-in'));
        $res->assertOk();
        $res->assertSee('id="panelGrnRegister"', false);
        $res->assertSee('id="grnRegSearchInput"', false);
        $res->assertSee('id="badgeGrnRegisterCount"', false);
        $res->assertSee('id="grnReverseModal"', false);
        $res->assertSee('id="grnPostedLockedBanner"', false);
        $res->assertSee('id="queueColFilterPopover"', false);
        $res->assertSee('data-queue-status-pill="ALL"', false);
        $res->assertSee('data-queue-status-pill="FULFILLED"', false);
        $res->assertDontSee('id="queueWarehouseFilter"', false);
        $res->assertDontSee('id="queueStatusFilter"', false);

        $rrRes = $this->actingInMainBranch()->get(route('inventory.reorder-rules'));
        $rrRes->assertOk();
        $rrRes->assertSee('<th class="num" style="width: 112px;">Order Qty</th>', false);
        $rrRes->assertSee('<th style="width: 148px;">UOM</th>', false);
    }
}
