<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Inventory\BranchStockBalance;
use App\Models\Inventory\InternalTransfer;
use App\Models\Inventory\InternalTransferItem;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\StockLedger;
use App\Models\Inventory\StockOutOrder;
use App\Models\Inventory\StockOutOrderItem;
use App\Models\Inventory\Warehouse;
use App\Models\Inventory\WarehouseLocation;
use App\Models\User;
use App\Services\Inventory\InventoryPolicyService;
use App\Services\Inventory\StockAdjustmentService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class GovernanceAclMobileWmsAndZplTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;
    protected Branch $branchA;
    protected Branch $branchB;
    protected User $adminUser;
    protected User $creatorClerk;
    protected User $approverManager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::create([
            'company_code' => 'COMP-P10-01',
            'company_legal_name' => 'RMS Phase 10 Governance Corp.',
            'company_trade_name' => 'RMS Governance',
            'company_is_active' => true,
        ]);

        $this->branchA = Branch::create([
            'company_id' => $this->company->company_id,
            'branch_code' => 'BR-HQ',
            'branch_name' => 'Main Warehouse HQ',
            'branch_type' => 'Commissary',
            'branch_is_active' => true,
        ]);

        $this->branchB = Branch::create([
            'company_id' => $this->company->company_id,
            'branch_code' => 'BR-SOUTH',
            'branch_name' => 'South Outlet Store',
            'branch_type' => 'Store / Dine-In',
            'branch_is_active' => true,
        ]);

        $this->adminUser = User::create([
            'username' => 'sys.admin',
            'full_name' => 'System Governance Admin',
            'email' => 'admin@rms-test.com',
            'password' => bcrypt('password123'),
            'role' => 'Admin',
            'status' => 'Active',
            'default_company_id' => $this->company->company_id,
            'default_branch_id' => $this->branchA->branch_id,
        ]);

        $this->creatorClerk = User::create([
            'username' => 'clerk.one',
            'full_name' => 'Warehouse Clerk One',
            'email' => 'clerk1@rms-test.com',
            'password' => bcrypt('password123'),
            'role' => 'Staff',
            'status' => 'Active',
            'default_company_id' => $this->company->company_id,
            'default_branch_id' => $this->branchB->branch_id,
        ]);

        $this->approverManager = User::create([
            'username' => 'mgr.approver',
            'full_name' => 'Finance Approver Two',
            'email' => 'approver@rms-test.com',
            'password' => bcrypt('password123'),
            'role' => 'Manager',
            'status' => 'Active',
            'default_company_id' => $this->company->company_id,
            'default_branch_id' => $this->branchA->branch_id,
        ]);
    }

    protected function makeItem(string $sku, string $barcode, string $name, float $stock, float $cost = 200.0): InventoryItem
    {
        $item = InventoryItem::create([
            'sku' => $sku,
            'barcode' => $barcode,
            'name' => $name,
            'category' => 'Proteins & Meat',
            'uom' => 'Kg',
            'cost_price' => $cost,
            'selling_price' => round($cost * 1.5, 2),
            'current_stock' => $stock,
            'min_stock' => 2,
            'max_stock' => 200,
            'storage_location' => 'CHILL-01',
            'is_active' => true,
        ]);

        BranchStockBalance::create([
            'company_id' => $this->company->company_id,
            'branch_id' => $this->branchA->branch_id,
            'inventory_item_id' => $item->id,
            'sku' => $item->sku,
            'on_hand_qty' => $stock,
            'reserved_qty' => 0,
            'quarantined_qty' => 0,
            'avg_unit_cost' => $cost,
        ]);

        return $item;
    }

    public function test_mobile_wms_and_governance_views_render_cleanly(): void
    {
        $session = [
            'active_company_id' => $this->company->company_id,
            'active_branch_id' => $this->branchA->branch_id,
            'is_consolidated_view' => false,
        ];

        $wmsRes = $this->actingAs($this->adminUser)->withSession($session)->get(route('inventory.mobile-wms'));
        $wmsRes->assertStatus(200);
        $wmsRes->assertSee('id="mobileWmsRoot"', false);
        $wmsRes->assertSee('id="wmsBarcodeInput"', false);
        $wmsRes->assertSee('id="btnPrintZplLabel"', false);

        $govRes = $this->actingAs($this->adminUser)->withSession($session)->get(route('inventory.movement-flows'));
        $govRes->assertStatus(200);
        $govRes->assertSee('id="btnMsfTopTabGovernance"', false);
        $govRes->assertSee('id="msfTopPaneGovernance"', false);
        $govRes->assertSee('id="aclScopesBody"', false);
        $govRes->assertSee('id="zplTemplatesBody"', false);
    }

    public function test_segregation_of_duties_blocks_creator_from_approving_own_adjustment_and_transfer(): void
    {
        // Enable SoD on company Global Inventory Policy
        app(InventoryPolicyService::class)->savePolicy([
            'company_id' => $this->company->company_id,
            'scope_type' => 'GLOBAL',
            'allow_negative_stock' => false,
            'block_lot_serial_negative' => true,
            'negative_fallback_cost_mode' => 'WEIGHTED_AVG',
            'default_valuation_method' => 'WEIGHTED_AVERAGE',
            'gl_posting_mode' => 'AUTO_POST',
            'enforce_period_lock' => true,
            'enforce_segregation_of_duties' => true,
            'enforce_branch_warehouse_acl' => false,
            'adjustment_approval_threshold' => 100.00,
        ], $this->adminUser->name);

        $item = $this->makeItem('SOD-STEAK-01', '4800101010101', 'USDA Prime Ribeye', 20.0, 600.0);

        /** @var StockAdjustmentService $adjSvc */
        $adjSvc = app(StockAdjustmentService::class);
        $reason = $adjSvc->ensureDefaultReasonCodes($this->company->company_id)->firstOrFail();
        $adj = $adjSvc->saveDraft([
            'reason_id' => $reason->id,
            'notes' => 'SoD enforcement test (> 100 threshold requires approval)',
            'lines' => [
                ['inventory_item_id' => $item->id, 'qty_delta' => -2],
            ],
        ], $this->company->company_id, $this->branchA->branch_id, $this->creatorClerk->name);

        $adjSvc->submitForApproval($adj->id, $this->creatorClerk->name);

        // Same creator attempting to approve MUST fail with SoD DomainException
        $this->actingAs($this->creatorClerk);
        $sodBlocked = false;
        try {
            $adjSvc->approve($adj->id, $this->creatorClerk->name);
        } catch (DomainException $e) {
            $sodBlocked = str_contains($e->getMessage(), 'Segregation of Duties');
        }
        $this->assertTrue($sodBlocked, 'Creator must be blocked from approving own high-value Stock Adjustment.');

        // Different manager user approves cleanly
        $this->actingAs($this->approverManager);
        $approved = $adjSvc->approve($adj->id, $this->approverManager->name);
        $this->assertEquals('APPROVED', $approved->status);

        // Transfer SoD: creatorClerk requests transfer, creatorClerk attempting to approve via API fails with 422
        $trf = InternalTransfer::create([
            'company_id' => $this->company->company_id,
            'transfer_number' => 'TRF-SOD-001',
            'transfer_type' => 'Requisition',
            'status' => 'REQUESTED',
            'priority' => 'Normal',
            'source_location' => $this->branchA->branch_name,
            'source_branch_id' => $this->branchA->branch_id,
            'destination_location' => $this->branchB->branch_name,
            'destination_branch_id' => $this->branchB->branch_id,
            'requested_by' => $this->creatorClerk->name,
            'total_items_count' => 1,
            'total_requested_qty' => 2,
        ]);
        InternalTransferItem::create([
            'internal_transfer_id' => $trf->id,
            'inventory_item_id' => $item->id,
            'sku' => $item->sku,
            'item_name' => $item->name,
            'uom' => 'Kg',
            'requested_qty' => 2,
            'unit_cost' => 600,
            'total_cost' => 1200,
        ]);

        $selfApprove = $this->actingAs($this->creatorClerk)->withSession([
            'active_company_id' => $this->company->company_id,
            'active_branch_id' => $this->branchA->branch_id,
            'is_consolidated_view' => false,
        ])->postJson(route('inventory.api.approve-transfer'), [
            'transfer_id' => $trf->id,
        ]);
        $selfApprove->assertStatus(422);

        // Different manager user approves transfer cleanly
        $mgrApprove = $this->actingAs($this->approverManager)->withSession([
            'active_company_id' => $this->company->company_id,
            'active_branch_id' => $this->branchA->branch_id,
            'is_consolidated_view' => false,
        ])->postJson(route('inventory.api.approve-transfer'), [
            'transfer_id' => $trf->id,
        ]);
        $mgrApprove->assertOk();
    }

    public function test_branch_warehouse_acl_blocks_unassigned_user_and_allows_granted_scope(): void
    {
        app(InventoryPolicyService::class)->savePolicy([
            'company_id' => $this->company->company_id,
            'scope_type' => 'GLOBAL',
            'allow_negative_stock' => false,
            'block_lot_serial_negative' => true,
            'negative_fallback_cost_mode' => 'WEIGHTED_AVG',
            'default_valuation_method' => 'WEIGHTED_AVERAGE',
            'gl_posting_mode' => 'AUTO_POST',
            'enforce_period_lock' => true,
            'enforce_segregation_of_duties' => false,
            'enforce_branch_warehouse_acl' => true,
            'adjustment_approval_threshold' => 5000.00,
        ], $this->adminUser->name);

        $item = $this->makeItem('ACL-MILK-01', '4800202020202', 'Fresh Whole Milk', 30.0, 95.0);

        $order = StockOutOrder::create([
            'company_id' => $this->company->company_id,
            'branch_id' => $this->branchA->branch_id,
            'order_number' => 'OUT-ACL-01',
            'order_type' => 'Customer Dispatch',
            'status' => 'PACKED',
            'priority' => 'Normal',
            'destination_type' => 'Customer',
            'destination_location' => 'Main Counter',
            'requested_by' => 'Dispatch',
            'total_items_count' => 1,
            'total_requested_qty' => 4,
            'total_packed_qty' => 4,
        ]);
        StockOutOrderItem::create([
            'stock_out_order_id' => $order->id,
            'inventory_item_id' => $item->id,
            'sku' => $item->sku,
            'item_name' => $item->name,
            'uom' => 'Kg',
            'requested_qty' => 4,
            'packed_qty' => 4,
            'unit_cost' => 95,
            'total_cost' => 380,
        ]);

        // Clerk is defaulted to branchB ONLY -> trying to ship stock out of branchA MUST reject with 422 ACL error
        $blockedRes = $this->actingAs($this->creatorClerk)->withSession([
            'active_company_id' => $this->company->company_id,
            'active_branch_id' => $this->branchA->branch_id,
            'is_consolidated_view' => false,
        ])->postJson(route('inventory.api.confirm-ship-stock-out'), [
            'order_id' => $order->id,
            'items' => [['sku' => $item->sku, 'packed_qty' => 4]],
        ]);
        $blockedRes->assertStatus(422)->assertJsonPath('success', false);
        $this->assertStringContainsString('ACL Violation', (string) $blockedRes->json('message'));

        // Admin grants clerk transactional ACL scope on Branch A
        $this->actingAs($this->adminUser)->withSession([
            'active_company_id' => $this->company->company_id,
            'active_branch_id' => $this->branchA->branch_id,
        ])->postJson(route('inventory.api.governance.scopes.save'), [
            'user_id' => $this->creatorClerk->id,
            'branch_id' => $this->branchA->branch_id,
            'can_view' => true,
            'can_transact' => true,
            'can_approve' => false,
            'can_post_adjustment' => false,
        ])->assertOk();

        // Clerk now ships cleanly from Branch A
        $okRes = $this->actingAs($this->creatorClerk)->withSession([
            'active_company_id' => $this->company->company_id,
            'active_branch_id' => $this->branchA->branch_id,
            'is_consolidated_view' => false,
        ])->postJson(route('inventory.api.confirm-ship-stock-out'), [
            'order_id' => $order->id,
            'items' => [['sku' => $item->sku, 'packed_qty' => 4]],
        ]);
        $okRes->assertOk()->assertJsonPath('success', true);
    }

    public function test_zpl_label_templates_render_valid_zpl_ii_for_item_lot_and_bin_labels(): void
    {
        $session = [
            'active_company_id' => $this->company->company_id,
            'active_branch_id' => $this->branchA->branch_id,
        ];

        $listRes = $this->actingAs($this->adminUser)->withSession($session)->getJson(route('inventory.api.zpl.templates.index'));
        $listRes->assertOk();
        $this->assertGreaterThanOrEqual(3, count($listRes->json('templates')));

        $renderLot = $this->actingAs($this->adminUser)->withSession($session)->postJson(route('inventory.api.zpl.render'), [
            'label_type' => 'LOT',
            'sku' => 'ZPL-BEEF-01',
            'item_name' => 'Wagyu Strip',
            'barcode' => '4800999888777',
            'lot_number' => 'LOT-ZPL-2026',
            'expiry_date' => '2026-12-31',
            'qty' => 25,
            'uom' => 'Kg',
            'copies' => 3,
        ]);
        $renderLot->assertOk()->assertJsonPath('label.copies', 3);
        $zpl = (string) $renderLot->json('label.zpl');
        $this->assertStringStartsWith('^XA', $zpl);
        $this->assertStringContainsString('LOT-ZPL-2026', $zpl);
        $this->assertStringContainsString('^PQ3', $zpl);
        $this->assertStringContainsString('^XZ', $zpl);

        // Save custom Shipping ZPL template and verify .zpl file download
        $saveRes = $this->actingAs($this->adminUser)->withSession($session)->postJson(route('inventory.api.zpl.templates.save'), [
            'template_code' => 'ZPL-BIN-CUSTOM',
            'template_name' => 'Custom Bin Zebra Sticker',
            'label_type' => 'BIN',
            'zpl_body' => "^XA\n^FO20,20^FD{{BIN_CODE}}^FS\n^BCN,60,Y^FD{{BARCODE}}^FS\n^XZ",
        ]);
        $saveRes->assertOk();
        $tplId = (int) $saveRes->json('template.id');

        $dlRes = $this->actingAs($this->adminUser)->withSession($session)->post(route('inventory.api.zpl.render', ['download' => 1]), [
            'label_type' => 'BIN',
            'template_id' => $tplId,
            'bin_code' => 'RACK-C3-B1',
            'barcode' => 'BIN-C3B1',
            'copies' => 2,
        ]);
        $dlRes->assertOk();
        $this->assertStringContainsString('RACK-C3-B1', $dlRes->getContent());
        $this->assertStringContainsString('^PQ2', $dlRes->getContent());
    }

    public function test_mobile_handheld_wms_scans_barcodes_and_executes_receive_putaway_and_pick(): void
    {
        $whId = (string) Str::uuid();
        Warehouse::create([
            'warehouse_id' => $whId,
            'company_id' => $this->company->company_id,
            'branch_id' => $this->branchA->branch_id,
            'warehouse_code' => 'WH-WMS-01',
            'warehouse_name' => 'Central Handheld WH',
            'warehouse_type' => 'Commissary',
            'warehouse_is_active' => true,
        ]);

        WarehouseLocation::create([
            'location_id' => (string) Str::uuid(),
            'warehouse_id' => $whId,
            'location_code' => 'FREEZER-A1',
            'location_name' => 'Walk-in Freezer Rack A1',
            'location_type' => 'PHYSICAL',
            'barcode' => 'LOC-FREEZER-A1',
            'is_pickable' => true,
            'is_receipt_allowed' => true,
        ]);

        $salmon = $this->makeItem('WMS-SALMON-01', '4800777666555', 'Norwegian Salmon', 10.0, 500.0);
        $session = [
            'active_company_id' => $this->company->company_id,
            'active_branch_id' => $this->branchA->branch_id,
            'is_consolidated_view' => false,
        ];

        // 1. Scan Item barcode & Bin barcode
        $itemScan = $this->actingAs($this->adminUser)->withSession($session)->getJson(
            route('inventory.api.mobile-wms.scan', ['code' => '4800777666555'])
        );
        $itemScan->assertOk()->assertJsonPath('scan.match_type', 'ITEM')->assertJsonPath('scan.item.sku', 'WMS-SALMON-01');

        $binScan = $this->actingAs($this->adminUser)->withSession($session)->getJson(
            route('inventory.api.mobile-wms.scan', ['code' => 'LOC-FREEZER-A1'])
        );
        $binScan->assertOk()->assertJsonPath('scan.match_type', 'BIN')->assertJsonPath('scan.location.location_code', 'FREEZER-A1');

        // 2. Quick Receive +5 with future Lot -> increments stock to 15 and generates ZPL Lot Label
        $rcvRes = $this->actingAs($this->adminUser)->withSession($session)->postJson(route('inventory.api.mobile-wms.execute'), [
            'action' => 'QUICK_RECEIVE',
            'inventory_item_id' => $salmon->id,
            'bin_code' => 'FREEZER-A1',
            'batch_lot_no' => 'LOT-WMS-FRESH',
            'expiry_date' => now()->addDays(15)->toDateString(),
            'qty' => 5,
        ]);
        $rcvRes->assertOk()->assertJsonPath('action', 'QUICK_RECEIVE');
        $this->assertEquals(15.0, (float) $salmon->fresh()->current_stock);
        $this->assertStringContainsString('LOT-WMS-FRESH', (string) $rcvRes->json('zpl_label.zpl'));

        // 3. Putaway bin relocation -> updates item storage_location
        $putRes = $this->actingAs($this->adminUser)->withSession($session)->postJson(route('inventory.api.mobile-wms.execute'), [
            'action' => 'PUTAWAY',
            'inventory_item_id' => $salmon->id,
            'bin_code' => 'FREEZER-B9',
        ]);
        $putRes->assertOk()->assertJsonPath('item.storage_location', 'FREEZER-B9');

        // 4. Quick Pick -3 -> deducts stock to 12 and records WMS_HANDHELD_PICK
        $pickRes = $this->actingAs($this->adminUser)->withSession($session)->postJson(route('inventory.api.mobile-wms.execute'), [
            'action' => 'QUICK_PICK',
            'inventory_item_id' => $salmon->id,
            'batch_lot_no' => 'LOT-WMS-FRESH',
            'qty' => 3,
        ]);
        $pickRes->assertOk()->assertJsonPath('action', 'QUICK_PICK');
        $this->assertEquals(12.0, (float) $salmon->fresh()->current_stock);
        $this->assertTrue(StockLedger::where('sku', 'WMS-SALMON-01')->where('transaction_type', 'WMS_HANDHELD_PICK')->exists());
    }
}

