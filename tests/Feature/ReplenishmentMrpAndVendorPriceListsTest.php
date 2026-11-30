<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Inventory\BillOfMaterials;
use App\Models\Inventory\BillOfMaterialsItem;
use App\Models\Inventory\BranchStockBalance;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\StockLedger;
use App\Models\Inventory\VendorPriceList;
use App\Models\Purchase\ProcurementVendor;
use App\Models\Purchase\PurchaseOrder;
use App\Models\ReorderingRule;
use App\Models\User;
use App\Services\Inventory\DemandForecastingAndMrpService;
use App\Services\ReplenishmentEngine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class ReplenishmentMrpAndVendorPriceListsTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;
    protected Branch $mainBranch;
    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::create([
            'company_code' => 'COMP-P9-01',
            'company_legal_name' => 'RMS Phase 9 Supply Chain Inc.',
            'company_trade_name' => 'RMS Supply Chain',
            'company_is_active' => true,
        ]);

        $this->mainBranch = Branch::create([
            'company_id' => $this->company->company_id,
            'branch_code' => 'BR-MRP',
            'branch_name' => 'Central Planning Hub',
            'branch_type' => 'Commissary',
            'branch_is_active' => true,
        ]);

        $this->user = User::create([
            'username' => 'mrp.planner',
            'full_name' => 'Supply Chain MRP Lead',
            'email' => 'mrp@rms-test.com',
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

    protected function makeItem(string $sku, string $name, float $onHand, float $quarantined = 0.0, float $cost = 100.0): InventoryItem
    {
        $item = InventoryItem::create([
            'sku' => $sku,
            'barcode' => '480' . str_pad((string) random_int(100000000, 999999999), 9, '0', STR_PAD_LEFT),
            'name' => $name,
            'category' => 'Ingredients',
            'uom' => 'PCS',
            'cost_price' => $cost,
            'selling_price' => round($cost * 1.5, 2),
            'current_stock' => $onHand,
            'min_stock' => 10,
            'max_stock' => 100,
            'storage_location' => 'Dry-Rack-01',
            'is_active' => true,
        ]);

        BranchStockBalance::create([
            'company_id' => $this->company->company_id,
            'branch_id' => $this->mainBranch->branch_id,
            'inventory_item_id' => $item->id,
            'sku' => $item->sku,
            'on_hand_qty' => $onHand,
            'reserved_qty' => 0,
            'quarantined_qty' => $quarantined,
            'avg_unit_cost' => $cost,
        ]);

        return $item;
    }

    public function test_reorder_rules_page_hydrates_vendor_price_lists_and_mrp_tabs(): void
    {
        $res = $this->actingAsMainBranch()->get(route('inventory.reorder-rules'));

        $res->assertStatus(200);
        $res->assertSee('id="btnTabVpl"', false);
        $res->assertSee('id="btnTabMrp"', false);
        $res->assertSee('id="pane-vpl"', false);
        $res->assertSee('id="pane-mrp"', false);
        $res->assertSee('id="vplModal"', false);
        $res->assertSee('initialPriceLists:', false);
        $res->assertSee('initialForecastRuns:', false);
    }

    public function test_multi_vendor_price_list_ranking_moq_and_tiered_volume_pricing(): void
    {
        $flour = $this->makeItem('VPL-FLOUR-01', 'All-Purpose Flour 25kg', 10.0, 0.0, 950.0);

        $vendorPrimary = ProcurementVendor::create([
            'vendor_code' => 'VND-PRI-01',
            'legal_name' => 'Manila Millers Prime Corp.',
            'trade_name' => 'Manila Millers',
            'category' => 'Dry Goods',
            'is_active' => true,
        ]);

        $vendorSecondary = ProcurementVendor::create([
            'vendor_code' => 'VND-SEC-02',
            'legal_name' => 'Backup Grains Trading',
            'trade_name' => 'Backup Grains',
            'category' => 'Dry Goods',
            'is_active' => true,
        ]);

        // Secondary vendor saved first, then Primary vendor with Rank 1 + volume discount tier >= 50
        $this->actingAsMainBranch()->postJson(route('inventory.api.vpl.save'), [
            'inventory_item_id' => $flour->id,
            'vendor_id' => $vendorSecondary->id,
            'rank_priority' => 2,
            'unit_price' => 980.00,
            'moq' => 10,
            'lead_time_days' => 5,
            'lead_time_std_days' => 1.5,
        ])->assertOk();

        $this->actingAsMainBranch()->postJson(route('inventory.api.vpl.save'), [
            'inventory_item_id' => $flour->id,
            'vendor_id' => $vendorPrimary->id,
            'rank_priority' => 1,
            'unit_price' => 920.00,
            'moq' => 20,
            'lead_time_days' => 2,
            'lead_time_std_days' => 0.5,
            'price_tiers' => [
                ['min_qty' => 50, 'unit_price' => 840.00],
                ['min_qty' => 100, 'unit_price' => 795.00],
            ],
        ])->assertOk();

        /** @var DemandForecastingAndMrpService $svc */
        $svc = app(DemandForecastingAndMrpService::class);

        // Small qty uses Rank 1 base price 920
        $quoteSmall = $svc->resolveBestVendorQuote($flour->sku, 25);
        $this->assertNotNull($quoteSmall);
        $this->assertSame('VND-PRI-01', $quoteSmall['vendor_code']);
        $this->assertEquals(920.0, (float) $quoteSmall['effective_unit_price']);
        $this->assertCount(2, $quoteSmall['ranked_vendors']);

        // Volume qty >= 50 drops automatically to 840.00 tier
        $quoteBulk = $svc->resolveBestVendorQuote($flour->sku, 60);
        $this->assertEquals(840.0, (float) $quoteBulk['effective_unit_price']);
        $this->assertEquals(50.0, (float) $quoteBulk['applied_tier_min_qty']);
    }

    public function test_atp_reordering_excludes_quarantined_stock_and_uses_ranked_vendor_pricing(): void
    {
        // 30 physical units on hand, BUT 25 are quarantined -> Nettable Available = 5 (<= min 15)
        $cheese = $this->makeItem('ATP-CHZ-01', 'Mozzarella Block 2kg', 30.0, 25.0, 500.0);

        $vendor = ProcurementVendor::create([
            'vendor_code' => 'VND-CHZ-01',
            'legal_name' => 'Dairy Masters PH',
            'trade_name' => 'Dairy Masters',
            'category' => 'Dairy',
            'is_active' => true,
        ]);

        VendorPriceList::create([
            'vendor_id' => $vendor->id,
            'vendor_code' => $vendor->vendor_code,
            'vendor_name' => $vendor->trade_name,
            'inventory_item_id' => $cheese->id,
            'sku' => $cheese->sku,
            'uom' => 'PCS',
            'unit_price' => 450.00,
            'price_tiers' => [['min_qty' => 20, 'unit_price' => 410.00]],
            'moq' => 10,
            'lead_time_days' => 2,
            'rank_priority' => 1,
            'is_active' => true,
        ]);

        $rule = ReorderingRule::create([
            'rule_code' => 'RR-ATP-01',
            'branch_id' => $this->mainBranch->branch_id,
            'branch_name' => $this->mainBranch->branch_name,
            'product_id' => $cheese->id,
            'product_sku' => $cheese->sku,
            'product_name' => $cheese->name,
            'category' => $cheese->category,
            'uom' => 'PCS',
            'strategy' => 'min_max',
            'min_stock' => 15,
            'max_stock' => 45,
            'moq' => 10,
            'action_route' => 'purchase_order',
            'preferred_vendor_id' => $vendor->id,
            'preferred_vendor_name' => $vendor->trade_name,
            'is_active' => true,
        ]);

        $sim = (new ReplenishmentEngine())->simulateRules([$rule->id], $this->mainBranch->branch_id);
        $this->assertEquals(1, $sim['summary']['triggered_count']);
        $row = collect($sim['items'])->firstWhere('product_sku', 'ATP-CHZ-01');
        $this->assertNotNull($row);

        // ATP excludes 25 quarantined units -> atp = 5; deficit = 45 - 5 = 40; tiered price >=20 = 410.00
        $this->assertEquals(25.0, (float) $row['quarantined']);
        $this->assertEquals(5.0, (float) $row['net_available']);
        $this->assertTrue((bool) $row['is_triggered']);
        $this->assertEquals(40.0, (float) $row['suggested_order_qty']);
        $this->assertEquals(410.0, (float) $row['tiered_unit_price']);
        $this->assertEquals(16400.0, (float) $row['estimated_cost']);
    }

    public function test_demand_forecast_computes_statistical_safety_stock_and_explodes_bom_raw_materials(): void
    {
        $burger = $this->makeItem('FG-BURGER-01', 'Signature Truffle Burger Pack', 5.0, 0.0, 150.0);
        $patty = $this->makeItem('RM-PATTY-01', 'Wagyu Burger Patty', 10.0, 0.0, 80.0);

        $bom = BillOfMaterials::create([
            'bom_code' => 'BOM-MRP-BURGER',
            'finished_item_id' => $burger->id,
            'sku' => $burger->sku,
            'item_name' => $burger->name,
            'category' => 'Finished Goods',
            'uom' => 'PCS',
            'yield_quantity' => 1,
            'is_active' => true,
            'created_by' => 'Engineer',
        ]);

        BillOfMaterialsItem::create([
            'bill_of_materials_id' => $bom->id,
            'raw_item_id' => $patty->id,
            'sku' => $patty->sku,
            'raw_item_name' => $patty->name,
            'uom' => 'PCS',
            'quantity' => 2,
            'unit_cost' => 80.0,
            'total_cost' => 160.0,
            'waste_percentage' => 0,
        ]);

        // Record 60 units consumed over last 30 days (~2/day)
        foreach ([2, 5, 8, 12, 18, 25] as $daysAgo) {
            StockLedger::create([
                'transaction_uuid' => (string) Str::uuid(),
                'branch_id' => $this->mainBranch->branch_id,
                'sku' => $burger->sku,
                'inventory_item_id' => $burger->id,
                'item_name' => $burger->name,
                'transaction_type' => 'STOCK_OUT',
                'reference_no' => "OUT-MRP-{$daysAgo}",
                'before_quantity' => 15,
                'quantity_change' => -10,
                'after_quantity' => 5,
                'unit_cost' => 150,
                'total_value' => 1500,
                'performed_by' => 'Picker',
                'created_at' => now()->subDays($daysAgo),
            ]);
        }

        $res = $this->actingAsMainBranch()->postJson(route('inventory.api.mrp.forecast-run'), [
            'lookback_days' => 30,
            'horizon_days' => 30,
            'seasonality_factor' => 1.0,
            'service_level_z' => 1.65,
        ]);

        $res->assertOk()->assertJsonPath('success', true);
        $runNo = (string) $res->json('forecast.run.run_number');
        $this->assertStringStartsWith('MRP-', $runNo);

        $fg = collect($res->json('forecast.finished_goods_forecast'))->firstWhere('sku', 'FG-BURGER-01');
        $this->assertNotNull($fg);
        $this->assertGreaterThan(0.0, (float) $fg['safety_stock']);
        $this->assertGreaterThan((float) $fg['safety_stock'], (float) $fg['reorder_point']);
        $this->assertGreaterThan(0.0, (float) $fg['net_requirement']);

        // Raw Wagyu Patty exploded = 2x burger net requirement minus 10 ATP
        $rm = collect($res->json('forecast.mrp_raw_material_requirements'))->firstWhere('sku', 'RM-PATTY-01');
        $this->assertNotNull($rm);
        $this->assertEquals(round((float) $fg['net_requirement'] * 2, 4), (float) $rm['gross_requirement']);
        $this->assertEquals(round(((float) $fg['net_requirement'] * 2) - 10.0, 4), (float) $rm['net_requirement']);
    }

    public function test_mrp_requirements_convert_to_draft_purchase_order_using_tiered_vendor_pricing(): void
    {
        $sugar = $this->makeItem('MRP-SUGAR-01', 'Refined Cane Sugar 50kg', 2.0, 0.0, 1800.0);

        $vendor = ProcurementVendor::create([
            'vendor_code' => 'VND-SUG-01',
            'legal_name' => 'Negros Sugar Mill Corp.',
            'trade_name' => 'Negros Mill',
            'category' => 'Dry Goods',
            'is_active' => true,
        ]);

        VendorPriceList::create([
            'vendor_id' => $vendor->id,
            'vendor_code' => $vendor->vendor_code,
            'vendor_name' => $vendor->trade_name,
            'inventory_item_id' => $sugar->id,
            'sku' => $sugar->sku,
            'uom' => 'PCS',
            'unit_price' => 1750.00,
            'price_tiers' => [['min_qty' => 25, 'unit_price' => 1600.00]],
            'moq' => 10,
            'lead_time_days' => 4,
            'rank_priority' => 1,
            'is_active' => true,
        ]);

        $res = $this->actingAsMainBranch()->postJson(route('inventory.api.mrp.convert-po'), [
            'lines' => [
                ['inventory_item_id' => $sugar->id, 'sku' => $sugar->sku, 'order_qty' => 30],
            ],
        ]);

        $res->assertOk()->assertJsonPath('success', true);
        $poNo = (string) $res->json('purchase_orders.0.po_number');
        $this->assertStringStartsWith('PO-MRP-', $poNo);
        // Qty 30 triggers 25+ volume tier price 1600.00 -> gross = 48,000
        $this->assertEquals(1600.0, (float) $res->json('purchase_orders.0.items.0.unit_price'));
        $this->assertEquals(48000.0, (float) $res->json('purchase_orders.0.gross_total'));
        $this->assertDatabaseHas('purchase_order_header', [
            'po_number' => $poNo,
            'status' => 'Draft',
            'vendor_id' => 'VND-SUG-01',
        ]);
    }
}

