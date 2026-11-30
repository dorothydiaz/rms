<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Inventory\BillOfMaterials;
use App\Models\Inventory\BillOfMaterialsItem;
use App\Models\Inventory\BranchStockBalance;
use App\Models\Inventory\InternalTransfer;
use App\Models\Inventory\InternalTransferItem;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\StockLedger;
use App\Models\Inventory\StockOutOrder;
use App\Models\Inventory\StockOutOrderItem;
use App\Models\Inventory\StockReservation;
use App\Models\Inventory\VendorPriceList;
use App\Models\Purchase\ProcurementVendor;
use App\Models\Purchase\PurchaseOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class OutboundWaveReservationKitAndStrPoTest extends TestCase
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
            'company_code' => 'COMP-P6-01',
            'company_legal_name' => 'RMS Phase 6 Enterprises Inc.',
            'company_trade_name' => 'RMS Phase 6',
            'company_is_active' => true,
        ]);

        $this->mainBranch = Branch::create([
            'company_id' => $this->company->company_id,
            'branch_code' => 'BR-MAIN',
            'branch_name' => 'Central Distribution Hub',
            'branch_type' => 'Commissary',
            'branch_is_active' => true,
        ]);

        $this->storeBranch = Branch::create([
            'company_id' => $this->company->company_id,
            'branch_code' => 'BR-MKT',
            'branch_name' => 'Makati Flagship Store',
            'branch_type' => 'Store / Dine-In',
            'branch_is_active' => true,
        ]);

        $this->user = User::create([
            'username' => 'wave.controller',
            'full_name' => 'Outbound Wave Controller',
            'email' => 'wave@rms-test.com',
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

    protected function makeItem(string $sku, string $name, float $stock, string $bin = 'Bin-B2', float $cost = 120.0): InventoryItem
    {
        $item = InventoryItem::create([
            'sku' => $sku,
            'barcode' => '480' . str_pad((string) random_int(100000000, 999999999), 9, '0', STR_PAD_LEFT),
            'name' => $name,
            'category' => 'Dry Goods',
            'uom' => 'PCS',
            'cost_price' => $cost,
            'selling_price' => round($cost * 1.5, 2),
            'current_stock' => $stock,
            'min_stock' => 5,
            'max_stock' => 500,
            'storage_location' => $bin,
            'is_active' => true,
        ]);

        BranchStockBalance::create([
            'company_id' => $this->company->company_id,
            'branch_id' => $this->mainBranch->branch_id,
            'inventory_item_id' => $item->id,
            'sku' => $item->sku,
            'on_hand_qty' => $stock,
            'reserved_qty' => 0,
            'avg_unit_cost' => $cost,
        ]);

        return $item;
    }

    protected function makeStockOutOrder(string $orderNo, array $lines, string $status = 'DRAFT'): StockOutOrder
    {
        $totalReq = array_sum(array_map(fn ($l) => (float) $l['qty'], $lines));
        $totalVal = array_sum(array_map(fn ($l) => (float) $l['qty'] * (float) $l['item']->cost_price, $lines));

        $order = StockOutOrder::create([
            'company_id' => $this->company->company_id,
            'branch_id' => $this->mainBranch->branch_id,
            'order_number' => $orderNo,
            'order_type' => 'Customer Dispatch',
            'status' => $status,
            'priority' => 'Normal',
            'destination_type' => 'Customer',
            'destination_location' => 'Store Front',
            'requested_by' => 'Dispatch Desk',
            'total_items_count' => count($lines),
            'total_requested_qty' => $totalReq,
            'total_packed_qty' => 0,
            'total_cost_value' => round($totalVal, 2),
        ]);

        foreach ($lines as $l) {
            /** @var InventoryItem $item */
            $item = $l['item'];
            StockOutOrderItem::create([
                'stock_out_order_id' => $order->id,
                'inventory_item_id' => $item->id,
                'sku' => $item->sku,
                'item_name' => $item->name,
                'category' => $item->category,
                'uom' => $item->uom,
                'available_stock' => (float) $item->current_stock,
                'requested_qty' => (float) $l['qty'],
                'packed_qty' => (float) ($l['packed_qty'] ?? 0),
                'unit_cost' => (float) $item->cost_price,
                'total_cost' => round((float) $l['qty'] * (float) $item->cost_price, 2),
                'storage_location' => $item->storage_location,
            ]);
        }

        return $order->fresh('items');
    }

    public function test_stock_out_page_hydrates_waves_reservations_and_phase6_tabs(): void
    {
        $res = $this->actingAsMainBranch()->get(route('inventory.stock-out'));

        $res->assertStatus(200);
        $res->assertSee('id="tabBtnWaves"', false);
        $res->assertSee('id="tabBtnReservations"', false);
        $res->assertSee('id="tab-out-waves"', false);
        $res->assertSee('id="tab-out-reservations"', false);
        $res->assertSee('id="createWaveModal"', false);
        $res->assertSee('id="createReservationModal"', false);
        $res->assertSee('initialWaves:', false);
        $res->assertSee('initialReservations:', false);
        $res->assertSee('initialKitBoms:', false);
    }

    public function test_hard_and_soft_reservations_protect_stock_and_consume_on_ship(): void
    {
        $item = $this->makeItem('RSV-OIL-01', 'Premium Olive Oil 1L', 10.0, 'Aisle-01-A', 200.0);

        $orderA = $this->makeStockOutOrder('OUT-RSV-A', [['item' => $item, 'qty' => 8, 'packed_qty' => 8]], 'PACKED');
        $orderB = $this->makeStockOutOrder('OUT-RSV-B', [['item' => $item, 'qty' => 5, 'packed_qty' => 5]], 'PACKED');

        // 1. Create a SOFT reservation for 8 units on Order A (should NOT lock BranchStockBalance.reserved_qty)
        $softRes = $this->actingAsMainBranch()->postJson(route('inventory.api.stock-out.reservations.create'), [
            'inventory_item_id' => $item->id,
            'reservation_type' => 'SOFT',
            'reference_type' => 'STOCK_OUT',
            'reference_id' => (string) $orderA->id,
            'reference_no' => $orderA->order_number,
            'reserved_qty' => 8,
        ]);

        $softRes->assertOk()->assertJsonPath('success', true);
        $rsvId = (int) $softRes->json('reservation.id');

        $balAfterSoft = BranchStockBalance::where('branch_id', $this->mainBranch->branch_id)
            ->where('inventory_item_id', $item->id)
            ->firstOrFail();
        $this->assertEquals(0.0, (float) $balAfterSoft->reserved_qty);

        // 2. Promote SOFT -> HARD (must now lock 8 units on BranchStockBalance.reserved_qty)
        $promoteRes = $this->actingAsMainBranch()->postJson(
            route('inventory.api.stock-out.reservations.promote', ['id' => $rsvId])
        );
        $promoteRes->assertOk()->assertJsonPath('reservation.reservation_type', 'HARD');

        $balAfterHard = BranchStockBalance::where('branch_id', $this->mainBranch->branch_id)
            ->where('inventory_item_id', $item->id)
            ->firstOrFail();
        $this->assertEquals(8.0, (float) $balAfterHard->reserved_qty);

        // 3. Unreserved Order B requesting 5 units when only 2 unreserved remain -> MUST reject with 422
        $blockedShip = $this->actingAsMainBranch()->postJson(route('inventory.api.confirm-ship-stock-out'), [
            'order_id' => $orderB->id,
            'items' => [['sku' => $item->sku, 'packed_qty' => 5]],
        ]);
        $blockedShip->assertStatus(422)->assertJsonPath('success', false);
        $this->assertEquals('PACKED', $orderB->fresh()->status);

        // 4. Reserved Order A ships 8 units -> succeeds, marks reservation FULFILLED, releases reserved_qty to 0
        $allowedShip = $this->actingAsMainBranch()->postJson(route('inventory.api.confirm-ship-stock-out'), [
            'order_id' => $orderA->id,
            'items' => [['sku' => $item->sku, 'packed_qty' => 8]],
        ]);
        $allowedShip->assertOk()->assertJsonPath('success', true);

        $rsvFresh = StockReservation::findOrFail($rsvId);
        $this->assertEquals('FULFILLED', $rsvFresh->status);
        $this->assertEquals(8.0, (float) $rsvFresh->fulfilled_qty);

        $balAfterShip = BranchStockBalance::where('branch_id', $this->mainBranch->branch_id)
            ->where('inventory_item_id', $item->id)
            ->firstOrFail();
        $this->assertEquals(0.0, (float) $balAfterShip->reserved_qty);
        $this->assertEquals(2.0, (float) $balAfterShip->on_hand_qty);
    }

    public function test_outbound_wave_picking_groups_orders_sorts_walk_path_and_packs_orders(): void
    {
        $itemZ = $this->makeItem('WAV-SUGAR-Z', 'Brown Sugar Sack', 50.0, 'Zone-C-09', 90.0);
        $itemA = $this->makeItem('WAV-FLOUR-A', 'Bread Flour 25kg', 60.0, 'Zone-A-01', 110.0);

        $order1 = $this->makeStockOutOrder('OUT-WAV-01', [
            ['item' => $itemZ, 'qty' => 4],
            ['item' => $itemA, 'qty' => 3],
        ]);
        $order2 = $this->makeStockOutOrder('OUT-WAV-02', [
            ['item' => $itemA, 'qty' => 5],
        ]);

        // 1. Create wave consolidating both orders
        $createRes = $this->actingAsMainBranch()->postJson(route('inventory.api.stock-out.waves.create'), [
            'wave_name' => 'Morning Bakery Dispatch',
            'pick_strategy' => 'ZONE_BIN',
            'assigned_picker' => 'Picker Reyes',
            'stock_out_order_ids' => [$order1->id, $order2->id],
        ]);

        $createRes->assertOk()->assertJsonPath('success', true);
        $waveId = (int) $createRes->json('wave.id');
        $tasks = $createRes->json('wave.tasks');
        $this->assertCount(2, $tasks);

        // Tasks must be sorted ascending by storage_location: Zone-A-01 before Zone-C-09
        $this->assertEquals('WAV-FLOUR-A', $tasks[0]['sku']);
        $this->assertEquals(8.0, (float) $tasks[0]['requested_qty']);
        $this->assertEquals('WAV-SUGAR-Z', $tasks[1]['sku']);
        $this->assertEquals(4.0, (float) $tasks[1]['requested_qty']);

        // 2. Release wave -> auto-creates HARD reservations and moves orders to PICKING
        $releaseRes = $this->actingAsMainBranch()->postJson(
            route('inventory.api.stock-out.waves.release', ['id' => $waveId]),
            ['reserve_hard' => true]
        );
        $releaseRes->assertOk()->assertJsonPath('wave.status', 'RELEASED');
        $this->assertEquals('PICKING', $order1->fresh()->status);
        $this->assertEquals('PICKING', $order2->fresh()->status);

        // 3. Confirm consolidated wave picks -> distributes packed_qty back to underlying orders -> PACKED
        $confirmRes = $this->actingAsMainBranch()->postJson(
            route('inventory.api.stock-out.waves.confirm-picks', ['id' => $waveId]),
            [
                'picks' => [
                    ['task_id' => $tasks[0]['id'], 'picked_qty' => 8],
                    ['task_id' => $tasks[1]['id'], 'picked_qty' => 4],
                ],
            ]
        );

        $confirmRes->assertOk()->assertJsonPath('wave.status', 'COMPLETED');
        $this->assertEquals('PACKED', $order1->fresh()->status);
        $this->assertEquals('PACKED', $order2->fresh()->status);
        $this->assertEquals(7.0, (float) $order1->fresh()->total_packed_qty);
        $this->assertEquals(5.0, (float) $order2->fresh()->total_packed_qty);
    }

    public function test_kit_bundle_explode_on_sale_deducts_components_instead_of_virtual_kit(): void
    {
        $kitParent = $this->makeItem('KIT-HAMPER-01', 'Holiday Gift Hamper (Virtual Bundle)', 0.0, 'Kit-Virtual', 0.0);
        $compCoffee = $this->makeItem('CMP-COFFEE-01', 'Roast Coffee Bag', 25.0, 'Aisle-B1', 180.0);
        $compMug = $this->makeItem('CMP-MUG-01', 'Ceramic Branded Mug', 30.0, 'Aisle-B2', 75.0);

        $bom = BillOfMaterials::create([
            'bom_code' => 'BOM-KIT-001',
            'finished_item_id' => $kitParent->id,
            'sku' => $kitParent->sku,
            'item_name' => $kitParent->name,
            'category' => 'Bundles',
            'uom' => 'PCS',
            'yield_quantity' => 1,
            'is_active' => true,
            'explode_on_sale' => true,
            'created_by' => 'Engineer',
        ]);

        BillOfMaterialsItem::create([
            'bill_of_materials_id' => $bom->id,
            'raw_item_id' => $compCoffee->id,
            'sku' => $compCoffee->sku,
            'raw_item_name' => $compCoffee->name,
            'uom' => 'PCS',
            'quantity' => 2,
            'unit_cost' => 180.0,
            'total_cost' => 360.0,
            'waste_percentage' => 0,
        ]);

        BillOfMaterialsItem::create([
            'bill_of_materials_id' => $bom->id,
            'raw_item_id' => $compMug->id,
            'sku' => $compMug->sku,
            'raw_item_name' => $compMug->name,
            'uom' => 'PCS',
            'quantity' => 1,
            'unit_cost' => 75.0,
            'total_cost' => 75.0,
            'waste_percentage' => 0,
        ]);

        // Preview endpoint reflects kit explosion
        $previewRes = $this->actingAsMainBranch()->getJson(
            route('inventory.api.stock-out.kit-preview', ['item_id' => $kitParent->id, 'qty' => 3])
        );
        $previewRes->assertOk()->assertJsonPath('preview.is_kit', true);

        // Dispatch 3 Virtual Hampers -> deducts 6 Coffee Bags and 3 Mugs via KIT_EXPLOSION_OUT
        $order = $this->makeStockOutOrder('OUT-KIT-01', [
            ['item' => $kitParent, 'qty' => 3, 'packed_qty' => 3],
        ], 'PACKED');

        $shipRes = $this->actingAsMainBranch()->postJson(route('inventory.api.confirm-ship-stock-out'), [
            'order_id' => $order->id,
            'items' => [['sku' => $kitParent->sku, 'packed_qty' => 3]],
        ]);

        $shipRes->assertOk()->assertJsonPath('success', true);
        $this->assertEquals(0.0, (float) $kitParent->fresh()->current_stock);
        $this->assertEquals(19.0, (float) $compCoffee->fresh()->current_stock);
        $this->assertEquals(27.0, (float) $compMug->fresh()->current_stock);

        $this->assertTrue(
            StockLedger::where('sku', $compCoffee->sku)
                ->where('transaction_type', 'KIT_EXPLOSION_OUT')
                ->where('reference_no', 'OUT-KIT-01')
                ->exists()
        );
        $this->assertTrue(
            StockLedger::where('sku', $compMug->sku)
                ->where('transaction_type', 'KIT_EXPLOSION_OUT')
                ->where('reference_no', 'OUT-KIT-01')
                ->exists()
        );
    }

    public function test_str_deficit_auto_converts_shortage_into_draft_purchase_order(): void
    {
        $salmon = $this->makeItem('STR-SALMON-01', 'Atlantic Salmon Fillet', 4.0, 'Freezer-01', 620.0);

        $vendor = ProcurementVendor::create([
            'vendor_code' => 'VND-SEA-01',
            'legal_name' => 'Pacific Cold Chain Suppliers Corp.',
            'trade_name' => 'Pacific Cold Chain',
            'category' => 'Seafood & Cold Chain',
            'is_active' => true,
        ]);

        VendorPriceList::create([
            'vendor_id' => $vendor->id,
            'vendor_code' => $vendor->vendor_code,
            'vendor_name' => $vendor->trade_name,
            'inventory_item_id' => $salmon->id,
            'sku' => $salmon->sku,
            'uom' => 'PCS',
            'unit_price' => 585.00,
            'currency_code' => 'PHP',
            'moq' => 5,
            'lead_time_days' => 2,
            'rank_priority' => 1,
            'is_active' => true,
        ]);

        $transfer = InternalTransfer::create([
            'transfer_uuid' => (string) Str::uuid(),
            'transfer_number' => 'STR-2026-9001',
            'transfer_type' => 'Requisition',
            'status' => 'SUBMITTED',
            'priority' => 'High',
            'company_id' => $this->company->company_id,
            'source_branch_id' => $this->mainBranch->branch_id,
            'dest_branch_id' => $this->storeBranch->branch_id,
            'source_location' => $this->mainBranch->branch_name,
            'destination_location' => $this->storeBranch->branch_name,
            'requested_by' => 'Makati Store Chef',
            'total_items_count' => 1,
            'total_requested_qty' => 15,
            'total_cost_value' => 9300.00,
        ]);

        InternalTransferItem::create([
            'internal_transfer_id' => $transfer->id,
            'inventory_item_id' => $salmon->id,
            'sku' => $salmon->sku,
            'item_name' => $salmon->name,
            'category' => $salmon->category,
            'uom' => $salmon->uom,
            'source_available_stock' => 4,
            'requested_qty' => 15,
            'unit_cost' => 620.00,
            'total_cost' => 9300.00,
        ]);

        // 1. Check deficit calculation: requested 15 - available 4 = 11 shortage
        $deficitCheck = $this->actingAsMainBranch()->getJson(
            route('inventory.api.internal-transfer.deficits', ['id' => $transfer->id])
        );
        $deficitCheck->assertOk()->assertJsonPath('deficits.0.deficit_qty', 11);

        // 2. Convert deficit into linked Draft PO
        $convertRes = $this->actingAsMainBranch()->postJson(
            route('inventory.api.internal-transfer.convert-deficit-po', ['id' => $transfer->id])
        );
        $convertRes->assertOk()->assertJsonPath('success', true);

        $poNumber = (string) $convertRes->json('purchase_order.po_number');
        $this->assertStringStartsWith('PO-STR-', $poNumber);
        $this->assertEquals('Draft', $convertRes->json('purchase_order.status'));
        $this->assertEquals(11.0, (float) $convertRes->json('purchase_order.items.0.quantity'));
        $this->assertEquals(585.0, (float) $convertRes->json('purchase_order.items.0.unit_price'));

        $this->assertEquals($poNumber, $transfer->fresh()->deficit_po_number);
        $this->assertDatabaseHas('purchase_order_header', [
            'po_number' => $poNumber,
            'status' => 'Draft',
            'vendor_id' => 'VND-SEA-01',
        ]);

        // 3. Duplicate conversion must fail with 422
        $dupRes = $this->actingAsMainBranch()->postJson(
            route('inventory.api.internal-transfer.convert-deficit-po', ['id' => $transfer->id])
        );
        $dupRes->assertStatus(422)->assertJsonPath('success', false);
        $this->assertEquals(1, PurchaseOrder::where('po_number', 'like', 'PO-STR-%')->count());
    }
}

