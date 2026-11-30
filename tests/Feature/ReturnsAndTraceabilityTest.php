<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Accounting\AcctCustomerMemo;
use App\Models\Accounting\AcctVendorMemo;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Inventory\BranchStockBalance;
use App\Models\Inventory\GoodsReceipt;
use App\Models\Inventory\GoodsReceiptItem;
use App\Models\Inventory\InternalTransfer;
use App\Models\Inventory\InternalTransferItem;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\InventorySerialNumber;
use App\Models\Inventory\StockLedger;
use App\Models\Inventory\StockOutOrder;
use App\Models\Inventory\StockOutOrderItem;
use App\Models\Purchase\ProcurementVendor;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class ReturnsAndTraceabilityTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;
    protected Branch $mainBranch;
    protected Branch $storeBranch;
    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::create([
            'company_code' => 'COMP-P7-01',
            'company_legal_name' => 'RMS Phase 7 Quality Corp.',
            'company_trade_name' => 'RMS Quality',
            'company_is_active' => true,
        ]);

        $this->mainBranch = Branch::create([
            'company_id' => $this->company->company_id,
            'branch_code' => 'BR-HUB',
            'branch_name' => 'Central Quality Hub',
            'branch_type' => 'Commissary',
            'branch_is_active' => true,
        ]);

        $this->storeBranch = Branch::create([
            'company_id' => $this->company->company_id,
            'branch_code' => 'BR-STR',
            'branch_name' => 'Ortigias Retail Branch',
            'branch_type' => 'Store / Dine-In',
            'branch_is_active' => true,
        ]);

        $this->user = User::create([
            'username' => 'qa.recall.lead',
            'full_name' => 'QA & Returns Controller',
            'email' => 'qa@rms-test.com',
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

    protected function makeItem(string $sku, string $name, float $stock, float $cost = 100.0, float $sell = 180.0): InventoryItem
    {
        $item = InventoryItem::create([
            'sku' => $sku,
            'barcode' => '480' . str_pad((string) random_int(100000000, 999999999), 9, '0', STR_PAD_LEFT),
            'name' => $name,
            'category' => 'Cold Chain',
            'uom' => 'PCS',
            'cost_price' => $cost,
            'selling_price' => $sell,
            'current_stock' => $stock,
            'min_stock' => 2,
            'max_stock' => 500,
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

    public function test_waste_expiry_page_hydrates_returns_and_traceability_tabs(): void
    {
        $res = $this->actingAsMainBranch()->get(route('inventory.waste-expiry'));

        $res->assertStatus(200);
        $res->assertSee('id="btnTabReturns"', false);
        $res->assertSee('id="btnTabTraceability"', false);
        $res->assertSee('id="tab-returns"', false);
        $res->assertSee('id="tab-traceability"', false);
        $res->assertSee('id="createRmaModal"', false);
        $res->assertSee('id="inspectRmaModal"', false);
        $res->assertSee('id="createRtvModal"', false);
        $res->assertSee('id="registerSerialModal"', false);
        $res->assertSee('initialReturns:', false);
        $res->assertSee('initialSerials:', false);
    }

    public function test_customer_rma_receives_into_quarantine_then_restocks_or_scraps_with_sales_credit_note(): void
    {
        $itemRestock = $this->makeItem('RMA-MIXER-01', 'Stand Mixer Motor', 5.0, 400.0, 650.0);
        $itemScrap = $this->makeItem('RMA-BLADE-02', 'Tempered Glass Jar', 10.0, 120.0, 220.0);

        // 1. Receive RMA into Quarantine (2 Mixers + 1 Broken Jar)
        $createRes = $this->actingAsMainBranch()->postJson(route('inventory.api.returns.rma.create'), [
            'customer_name' => 'Bistro Ayala Inc.',
            'invoice_number' => 'SI-2026-4410',
            'reason_summary' => 'Returned items pending QC tear-down',
            'lines' => [
                [
                    'inventory_item_id' => $itemRestock->id,
                    'return_qty' => 2,
                    'unit_cost' => 400.0,
                    'unit_credit_price' => 650.0,
                    'batch_lot_no' => 'LOT-RMA-01',
                    'serial_number' => 'SN-MIX-9001',
                ],
                [
                    'inventory_item_id' => $itemScrap->id,
                    'return_qty' => 1,
                    'unit_cost' => 120.0,
                    'unit_credit_price' => 220.0,
                    'batch_lot_no' => 'LOT-RMA-02',
                ],
            ],
        ]);

        $createRes->assertOk()->assertJsonPath('success', true);
        $rmaId = (int) $createRes->json('return.id');
        $rmaNo = (string) $createRes->json('return.return_number');
        $this->assertStringStartsWith('RMA-', $rmaNo);
        $this->assertEquals('QUARANTINE', $createRes->json('return.status'));

        // During Quarantine: on_hand increases, quarantined increases identically, so available remains unchanged!
        $balMixerQuar = BranchStockBalance::where('branch_id', $this->mainBranch->branch_id)
            ->where('inventory_item_id', $itemRestock->id)
            ->firstOrFail();
        $this->assertEquals(7.0, (float) $balMixerQuar->on_hand_qty);
        $this->assertEquals(2.0, (float) $balMixerQuar->quarantined_qty);

        $lines = $createRes->json('return.lines');
        $lineRestockId = collect($lines)->firstWhere('sku', 'RMA-MIXER-01')['id'];
        $lineScrapId = collect($lines)->firstWhere('sku', 'RMA-BLADE-02')['id'];

        // 2. QC Inspection: RESTOCK Mixer, SCRAP Jar, generate linked Sales Credit Note
        $inspectRes = $this->actingAsMainBranch()->postJson(
            route('inventory.api.returns.rma.inspect', ['id' => $rmaId]),
            [
                'create_credit_note' => true,
                'dispositions' => [
                    ['line_id' => $lineRestockId, 'disposition' => 'RESTOCK', 'destination_bin' => 'Bin-A1'],
                    ['line_id' => $lineScrapId, 'disposition' => 'SCRAP', 'qc_notes' => 'Cracked rim'],
                ],
            ]
        );

        $inspectRes->assertOk()->assertJsonPath('return.status', 'POSTED');
        $memoNo = (string) $inspectRes->json('credit_note.memo_number');
        $this->assertEquals('CM-' . $rmaNo, $memoNo);
        $this->assertEquals(1520.0, (float) $inspectRes->json('credit_note.total_amount')); // 2*650 + 1*220

        // Restocked item: quarantine cleared to 0, stock kept at 7.0, serial back IN_STOCK
        $balMixerAfter = $balMixerQuar->fresh();
        $this->assertEquals(0.0, (float) $balMixerAfter->quarantined_qty);
        $this->assertEquals(7.0, (float) $balMixerAfter->on_hand_qty);
        $this->assertEquals('IN_STOCK', InventorySerialNumber::where('serial_number', 'SN-MIX-9001')->firstOrFail()->status);

        // Scrapped item: quarantined cleared to 0, stock written back down to original 10.0, RMA_SCRAP_OUT written
        $balJarAfter = BranchStockBalance::where('branch_id', $this->mainBranch->branch_id)
            ->where('inventory_item_id', $itemScrap->id)
            ->firstOrFail();
        $this->assertEquals(0.0, (float) $balJarAfter->quarantined_qty);
        $this->assertEquals(10.0, (float) $balJarAfter->on_hand_qty);
        $this->assertEquals(10.0, (float) $itemScrap->fresh()->current_stock);

        $this->assertTrue(
            StockLedger::where('reference_no', $rmaNo)->where('transaction_type', 'RMA_SCRAP_OUT')->exists()
        );
        $this->assertDatabaseHas('acct_customer_memos', [
            'memo_number' => $memoNo,
            'memo_type' => 'CREDIT',
            'status' => 'DRAFT',
        ]);
    }

    public function test_vendor_rtv_deducts_inventory_and_creates_linked_vendor_debit_note(): void
    {
        $coffee = $this->makeItem('RTV-BEAN-01', 'Whole Arabica Beans 1kg', 20.0, 550.0, 800.0);

        $vendor = ProcurementVendor::create([
            'vendor_code' => 'VND-ROAST-01',
            'legal_name' => 'Cordillera Roasters Supply Inc.',
            'trade_name' => 'Cordillera Roasters',
            'category' => 'Coffee & Dry Goods',
            'is_active' => true,
        ]);

        $res = $this->actingAsMainBranch()->postJson(route('inventory.api.returns.rtv.create'), [
            'vendor_id' => $vendor->id,
            'grn_number' => 'GRN-2026-3002',
            'reason_summary' => 'Torn vacuum seals upon unpacking',
            'lines' => [
                [
                    'inventory_item_id' => $coffee->id,
                    'return_qty' => 4,
                    'unit_cost' => 550.0,
                    'batch_lot_no' => 'LOT-BEAN-77',
                    'serial_number' => 'SN-BEAN-7701',
                ],
            ],
        ]);

        $res->assertOk()->assertJsonPath('success', true);
        $rtvNo = (string) $res->json('return.return_number');
        $debitNo = (string) $res->json('debit_note.memo_number');
        $this->assertStringStartsWith('RTV-', $rtvNo);
        $this->assertEquals('DM-' . $rtvNo, $debitNo);
        $this->assertEquals(2200.0, (float) $res->json('debit_note.total_amount'));

        $this->assertEquals(16.0, (float) $coffee->fresh()->current_stock);
        $bal = BranchStockBalance::where('branch_id', $this->mainBranch->branch_id)
            ->where('inventory_item_id', $coffee->id)
            ->firstOrFail();
        $this->assertEquals(16.0, (float) $bal->on_hand_qty);

        $this->assertTrue(
            StockLedger::where('reference_no', $rtvNo)->where('transaction_type', 'VENDOR_RTV_OUT')->exists()
        );
        $this->assertEquals('RETURNED_TO_VENDOR', InventorySerialNumber::where('serial_number', 'SN-BEAN-7701')->firstOrFail()->status);
        $this->assertDatabaseHas('acct_vendor_memos', [
            'memo_number' => $debitNo,
            'memo_type' => 'DEBIT',
            'vendor_id' => 'VND-ROAST-01',
        ]);
    }

    public function test_end_to_end_recall_tracks_lot_and_serial_from_grn_to_customer_delivery_and_flags_recall(): void
    {
        $cheese = $this->makeItem('TRC-BRIE-01', 'Artisan Brie Wheel', 30.0, 420.0, 720.0);

        // 1. Register Serial tied to Lot & GRN
        $regRes = $this->actingAsMainBranch()->postJson(route('inventory.api.traceability.serials.register'), [
            'inventory_item_id' => $cheese->id,
            'serial_numbers' => ['SN-BRIE-001', 'SN-BRIE-002'],
            'batch_lot_no' => 'LOT-RECALL-01',
            'expiry_date' => now()->addDays(20)->toDateString(),
            'vendor_name' => 'Alpine Dairy Imports',
            'source_grn_number' => 'GRN-2026-9901',
        ]);
        $regRes->assertOk()->assertJsonPath('success', true);

        // 2. Link GRN Receipt, Inter-Branch Transfer & Customer Delivery for LOT-RECALL-01
        $grn = GoodsReceipt::create([
            'company_id' => $this->company->company_id,
            'branch_id' => $this->mainBranch->branch_id,
            'grn_number' => 'GRN-2026-9901',
            'vendor_name' => 'Alpine Dairy Imports',
            'delivery_location' => 'Central Chiller',
            'received_at' => now(),
            'received_by' => 'Receiving Clerk',
            'status' => 'POSTED',
        ]);
        GoodsReceiptItem::create([
            'goods_receipt_id' => $grn->id,
            'sku' => $cheese->sku,
            'item_name' => $cheese->name,
            'uom' => 'PCS',
            'received_qty' => 30,
            'accepted_qty' => 30,
            'unit_cost' => 420,
            'total_cost' => 12600,
            'lot_number' => 'LOT-RECALL-01',
            'expiry_date' => now()->addDays(20)->toDateString(),
        ]);

        $trf = InternalTransfer::create([
            'company_id' => $this->company->company_id,
            'transfer_number' => 'TRF-2026-8801',
            'transfer_type' => 'Direct Push',
            'status' => 'RECEIVED',
            'priority' => 'Normal',
            'source_location' => $this->mainBranch->branch_name,
            'source_branch_id' => $this->mainBranch->branch_id,
            'destination_location' => $this->storeBranch->branch_name,
            'destination_branch_id' => $this->storeBranch->branch_id,
            'requested_by' => 'Hub Planner',
        ]);
        InternalTransferItem::create([
            'internal_transfer_id' => $trf->id,
            'inventory_item_id' => $cheese->id,
            'sku' => $cheese->sku,
            'item_name' => $cheese->name,
            'uom' => 'PCS',
            'requested_qty' => 10,
            'transferred_qty' => 10,
            'received_qty' => 10,
            'batch_lot_no' => 'LOT-RECALL-01',
        ]);

        $out = StockOutOrder::create([
            'company_id' => $this->company->company_id,
            'branch_id' => $this->mainBranch->branch_id,
            'order_number' => 'OUT-TRC-501',
            'order_type' => 'Customer Dispatch',
            'status' => 'SHIPPED',
            'priority' => 'Normal',
            'destination_type' => 'Customer',
            'destination_location' => 'Shangri-La Kitchen',
            'customer_name' => 'Shangri-La Kitchen',
            'requested_by' => 'Dispatch Desk',
            'total_items_count' => 1,
            'total_requested_qty' => 5,
            'total_packed_qty' => 5,
        ]);
        StockOutOrderItem::create([
            'stock_out_order_id' => $out->id,
            'inventory_item_id' => $cheese->id,
            'sku' => $cheese->sku,
            'item_name' => $cheese->name,
            'uom' => 'PCS',
            'requested_qty' => 5,
            'packed_qty' => 5,
            'unit_cost' => 420,
            'total_cost' => 2100,
            'batch_lot_no' => 'LOT-RECALL-01',
        ]);

        // 3. Query Trace by individual Serial Number -> resolves parent Lot across GRN -> Transfer -> Delivery
        $traceRes = $this->actingAsMainBranch()->getJson(
            route('inventory.api.traceability.recall-search', ['q' => 'SN-BRIE-001'])
        );
        $traceRes->assertOk()
            ->assertJsonPath('trace.impact_summary.receipts_count', 1)
            ->assertJsonPath('trace.impact_summary.transfers_count', 1)
            ->assertJsonPath('trace.impact_summary.deliveries_count', 1)
            ->assertJsonPath('trace.impact_summary.affected_suppliers.0', 'Alpine Dairy Imports')
            ->assertJsonPath('trace.impact_summary.affected_customers.0', 'Shangri-La Kitchen');

        // 4. Flag Recall Hold on LOT-RECALL-01 -> marks both serials RECALLED
        $recallRes = $this->actingAsMainBranch()->postJson(route('inventory.api.traceability.recall-hold'), [
            'identifier' => 'LOT-RECALL-01',
            'reason' => 'Cold chain excursion detected',
        ]);
        $recallRes->assertOk()->assertJsonPath('recall.recalled_serials_count', 2);
        $this->assertEquals(2, InventorySerialNumber::where('batch_lot_no', 'LOT-RECALL-01')->where('recall_flag', true)->count());
    }

    public function test_expiry_date_enforcement_blocks_expired_and_recalled_lots_on_stock_out_and_branch_transfer(): void
    {
        $cream = $this->makeItem('EXP-CREAM-01', 'Heavy Whipping Cream 1L', 25.0, 210.0, 350.0);

        // Seed an EXPIRED lot on ledger
        StockLedger::create([
            'transaction_uuid' => (string) Str::uuid(),
            'branch_id' => $this->mainBranch->branch_id,
            'sku' => $cream->sku,
            'inventory_item_id' => $cream->id,
            'item_name' => $cream->name,
            'transaction_type' => 'STOCK_IN',
            'reference_type' => 'goods_receipts',
            'reference_no' => 'GRN-EXP-01',
            'before_quantity' => 0,
            'quantity_change' => 25,
            'after_quantity' => 25,
            'unit_cost' => 210,
            'total_value' => 5250,
            'batch_lot_no' => 'LOT-EXPIRED-99',
            'expiry_date' => now()->subDays(2)->toDateString(),
            'storage_location' => 'Chiller-01',
            'performed_by' => 'Receiver',
            'created_at' => now()->subDays(10),
        ]);

        // 1. Stock Out dispatch referencing LOT-EXPIRED-99 MUST reject with 422
        $outOrder = StockOutOrder::create([
            'company_id' => $this->company->company_id,
            'branch_id' => $this->mainBranch->branch_id,
            'order_number' => 'OUT-EXP-99',
            'order_type' => 'Customer Dispatch',
            'status' => 'PACKED',
            'priority' => 'Normal',
            'destination_type' => 'Customer',
            'destination_location' => 'Cafe Uno',
            'requested_by' => 'Dispatcher',
            'total_items_count' => 1,
            'total_requested_qty' => 5,
            'total_packed_qty' => 5,
        ]);
        StockOutOrderItem::create([
            'stock_out_order_id' => $outOrder->id,
            'inventory_item_id' => $cream->id,
            'sku' => $cream->sku,
            'item_name' => $cream->name,
            'uom' => 'PCS',
            'requested_qty' => 5,
            'packed_qty' => 5,
            'unit_cost' => 210,
            'total_cost' => 1050,
            'batch_lot_no' => 'LOT-EXPIRED-99',
        ]);

        $outShip = $this->actingAsMainBranch()->postJson(route('inventory.api.confirm-ship-stock-out'), [
            'order_id' => $outOrder->id,
            'items' => [['sku' => $cream->sku, 'packed_qty' => 5, 'batch_lot_no' => 'LOT-EXPIRED-99']],
        ]);
        $outShip->assertStatus(422)->assertJsonPath('success', false);
        $this->assertEquals(25.0, (float) $cream->fresh()->current_stock);

        // 2. Branch Transfer dispatch referencing LOT-EXPIRED-99 MUST reject with 422
        $trf = InternalTransfer::create([
            'company_id' => $this->company->company_id,
            'transfer_number' => 'TRF-EXP-99',
            'transfer_type' => 'Direct Push',
            'status' => 'APPROVED',
            'priority' => 'Normal',
            'source_location' => $this->mainBranch->branch_name,
            'source_branch_id' => $this->mainBranch->branch_id,
            'destination_location' => $this->storeBranch->branch_name,
            'destination_branch_id' => $this->storeBranch->branch_id,
            'requested_by' => 'Hub Planner',
            'total_items_count' => 1,
            'total_requested_qty' => 5,
        ]);
        InternalTransferItem::create([
            'internal_transfer_id' => $trf->id,
            'inventory_item_id' => $cream->id,
            'sku' => $cream->sku,
            'item_name' => $cream->name,
            'uom' => 'PCS',
            'requested_qty' => 5,
            'unit_cost' => 210,
            'total_cost' => 1050,
            'batch_lot_no' => 'LOT-EXPIRED-99',
        ]);

        $trfDispatch = $this->actingAsMainBranch()->postJson(route('inventory.api.dispatch-transfer'), [
            'transfer_id' => $trf->id,
            'items' => [['sku' => $cream->sku, 'transferred_qty' => 5]],
        ]);
        $trfDispatch->assertStatus(422);
        $this->assertEquals('APPROVED', $trf->fresh()->status);

        // 3. Valid future-dated lot that gets flagged RECALLED MUST also reject on Stock Out
        $this->actingAsMainBranch()->postJson(route('inventory.api.traceability.serials.register'), [
            'inventory_item_id' => $cream->id,
            'serial_numbers' => ['SN-CRM-SAFE-1'],
            'batch_lot_no' => 'LOT-GOOD-BUT-RECALLED',
            'expiry_date' => now()->addDays(45)->toDateString(),
        ])->assertOk();

        $this->actingAsMainBranch()->postJson(route('inventory.api.traceability.recall-hold'), [
            'identifier' => 'LOT-GOOD-BUT-RECALLED',
            'reason' => 'Allergen mislabeling recall',
        ])->assertOk();

        $outRecalled = StockOutOrder::create([
            'company_id' => $this->company->company_id,
            'branch_id' => $this->mainBranch->branch_id,
            'order_number' => 'OUT-REC-88',
            'order_type' => 'Customer Dispatch',
            'status' => 'PACKED',
            'priority' => 'Normal',
            'destination_type' => 'Customer',
            'destination_location' => 'Bakery Dos',
            'requested_by' => 'Dispatcher',
            'total_items_count' => 1,
            'total_requested_qty' => 2,
            'total_packed_qty' => 2,
        ]);
        StockOutOrderItem::create([
            'stock_out_order_id' => $outRecalled->id,
            'inventory_item_id' => $cream->id,
            'sku' => $cream->sku,
            'item_name' => $cream->name,
            'uom' => 'PCS',
            'requested_qty' => 2,
            'packed_qty' => 2,
            'unit_cost' => 210,
            'total_cost' => 420,
            'batch_lot_no' => 'LOT-GOOD-BUT-RECALLED',
        ]);

        $recalledShip = $this->actingAsMainBranch()->postJson(route('inventory.api.confirm-ship-stock-out'), [
            'order_id' => $outRecalled->id,
            'items' => [['sku' => $cream->sku, 'packed_qty' => 2, 'batch_lot_no' => 'LOT-GOOD-BUT-RECALLED']],
        ]);
        $recalledShip->assertStatus(422)->assertJsonPath('success', false);
    }
}

