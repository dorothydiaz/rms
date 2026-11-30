<?php

namespace Tests\Feature;

use App\Models\Accounting\ChartOfAccount;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Inventory\BranchStockBalance;
use App\Models\Inventory\InventoryCategory;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\StockLedger;
use App\Models\Inventory\StockOutOrder;
use App\Models\Inventory\StockOutOrderItem;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Purchase\PurchaseOrderItem;
use App\Models\User;
use App\Services\Inventory\AtpCalculationService;
use App\Services\Inventory\ItemLifecycleService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class ItemLifecycleAndAtpTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;
    protected Branch $branch;
    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::create([
            'company_code' => 'CAT-CO',
            'company_legal_name' => 'Catalog Test Corp.',
            'company_trade_name' => 'Catalog Test',
            'company_tax_id' => '000-444-555-000',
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
            'branch_name' => 'Main Catalog Branch',
            'branch_city' => 'Makati',
            'branch_type' => 'Commissary',
            'branch_is_active' => true,
        ]);

        $this->user = User::factory()->create([
            'role' => 'Admin',
            'default_company_id' => $this->company->company_id,
            'default_branch_id' => $this->branch->branch_id,
        ]);

        foreach ([
            ['1200', 'Inventory Asset', 'ASSET', 'DEBIT', 'INVENTORY_ASSET'],
            ['5000', 'Cost of Goods Sold', 'COGS', 'DEBIT', 'COGS'],
            ['4000', 'Sales Revenue', 'REVENUE', 'CREDIT', 'SALES_REVENUE'],
            ['5100', 'Purchase Price Variance', 'EXPENSE', 'DEBIT', 'PURCHASE_PRICE_VARIANCE'],
            ['5200', 'Scrap Expense', 'EXPENSE', 'DEBIT', 'GAIN_LOSS_DISPOSAL'],
        ] as [$code, $name, $type, $bal, $role]) {
            ChartOfAccount::create([
                'company_id' => (string) $this->company->company_id,
                'account_code' => $code,
                'account_name' => $name,
                'account_type' => $type,
                'normal_balance' => $bal,
                'cash_flow_category' => 'OPERATING',
                'system_role' => $role,
                'is_active' => true,
            ]);
        }
    }

    private function actAsAdmin()
    {
        return $this->actingAs($this->user)->withSession([
            'active_company_id' => $this->company->company_id,
            'active_branch_id' => $this->branch->branch_id,
        ]);
    }

    public function test_multitype_barcodes_uom_overrides_and_gl_fallback_persist(): void
    {
        $this->actAsAdmin()->get('/inventory/product-categories')
            ->assertOk()
            ->assertSee('Lifecycle, Barcodes &amp; GL', false)
            ->assertSee('Real-Time 6-Bucket Stock &amp; Available-to-Promise (ATP)', false);

        // Save category with FIFO valuation default
        $this->actAsAdmin()->postJson('/inventory/api/categories/save', [
            'name' => 'Imported Meats',
            'default_valuation_method' => 'FIFO',
        ])->assertOk();

        $cat = InventoryCategory::where('name', 'Imported Meats')->firstOrFail();
        $this->assertEquals('FIFO', $cat->default_valuation_method);

        $customAssetAcc = ChartOfAccount::where('system_role', 'INVENTORY_ASSET')->firstOrFail();

        // Create item via API with inventory_class, GL account, secondary RFID/EAN barcodes, and UOM override
        $res = $this->actAsAdmin()->postJson('/inventory/api/items/save', [
            'sku' => 'RAW-RIB-01',
            'name' => 'Prime Ribeye Slab',
            'category' => 'Imported Meats',
            'uom' => 'KG',
            'cost_price' => 850,
            'selling_price' => 1400,
            'inventory_class' => 'RAW_MATERIAL',
            'lifecycle_status' => 'ACTIVE',
            'gl_inventory_account_id' => $customAssetAcc->account_id,
            'barcodes' => [
                ['barcode_value' => '4800999888777', 'barcode_type' => 'EAN', 'uom_code' => 'KG'],
                ['barcode_value' => 'RFID-RIB-9001', 'barcode_type' => 'RFID', 'uom_code' => 'BOX'],
            ],
            'uom_overrides' => [
                ['from_uom_code' => 'SLAB', 'to_uom_code' => 'KG', 'conversion_rate' => 4.25],
            ],
        ]);
        $res->assertStatus(201);
        $itemId = (int) $res->json('item.id');

        $this->assertEquals('RAW_MATERIAL', $res->json('item.inventory_class'));
        $this->assertCount(2, $res->json('item.barcodes'));
        $this->assertCount(1, $res->json('item.uom_overrides'));
        $this->assertEquals(4.25, (float) $res->json('item.uom_overrides.0.conversion_rate'));

        // Barcode / RFID lookup returns exact item + mapped UOM
        $bcRes = $this->actAsAdmin()->getJson('/inventory/api/items/barcode-lookup?code=RFID-RIB-9001');
        $bcRes->assertOk();
        $this->assertEquals('ITEM_BARCODE', $bcRes->json('matched_by'));
        $this->assertEquals('BOX', $bcRes->json('uom_code'));
        $this->assertEquals('RAW-RIB-01', $bcRes->json('item.sku'));

        // GL fallback: item's gl_inventory_account_id is set directly, COGS falls back to Company system_role
        $item = InventoryItem::findOrFail($itemId);
        $glMap = app(ItemLifecycleService::class)->resolveEffectiveGlAccounts($item, (int) $this->company->company_id);
        $this->assertEquals($customAssetAcc->account_id, $glMap['inventory_asset']);
        $this->assertNotNull($glMap['cogs']);
        $this->assertEquals('FIFO', $glMap['valuation_method']);
    }

    public function test_lifecycle_delete_protection_discontinued_blocked_and_obsolete_rules(): void
    {
        $item = InventoryItem::create([
            'sku' => 'LIFE-01', 'name' => 'Signature Sauce', 'category' => 'Sauces',
            'uom' => 'L', 'cost_price' => 120, 'selling_price' => 250, 'current_stock' => 10,
            'min_stock' => 2, 'max_stock' => 50, 'storage_location' => 'Chiller', 'is_active' => true,
        ]);

        StockLedger::create([
            'transaction_uuid' => (string) Str::uuid(),
            'branch_id' => $this->branch->branch_id,
            'sku' => $item->sku,
            'inventory_item_id' => $item->id,
            'item_name' => $item->name,
            'transaction_type' => 'GRN',
            'reference_no' => 'GRN-TEST-1',
            'before_quantity' => 0,
            'quantity_change' => 10,
            'after_quantity' => 10,
            'unit_cost' => 120,
            'total_value' => 1200,
            'performed_by' => 'Admin',
        ]);

        // 1. Delete blocked because StockLedger history exists
        $this->actAsAdmin()->deleteJson("/inventory/api/items/{$item->id}")->assertStatus(422);

        // 2. OBSOLETE blocked while stock > 0
        $this->actAsAdmin()->postJson("/inventory/api/items/{$item->id}/lifecycle", [
            'lifecycle_status' => 'OBSOLETE',
        ])->assertStatus(422);

        // 3. DISCONTINUED blocks PURCHASING / MANUFACTURING while permitting SALES
        $this->actAsAdmin()->postJson("/inventory/api/items/{$item->id}/lifecycle", [
            'lifecycle_status' => 'DISCONTINUED',
        ])->assertOk();

        $svc = app(ItemLifecycleService::class);
        $item->refresh();
        $svc->assertOperationAllowed($item, 'SALES'); // Allowed
        $this->assertThrowsDomain(fn () => $svc->assertOperationAllowed($item, 'PURCHASING'), 'DISCONTINUED');
        $this->assertThrowsDomain(fn () => $svc->assertOperationAllowed($item, 'MANUFACTURING'), 'DISCONTINUED');

        // 4. BLOCKED allows granular independent blocks (block sales only)
        $this->actAsAdmin()->postJson("/inventory/api/items/{$item->id}/lifecycle", [
            'lifecycle_status' => 'BLOCKED',
            'block_purchasing' => false,
            'block_sales' => true,
            'block_movements' => false,
        ])->assertOk();
        $item->refresh();
        $svc->assertOperationAllowed($item, 'PURCHASING');
        $this->assertThrowsDomain(fn () => $svc->assertOperationAllowed($item, 'SALES'), 'BLOCKED');

        // 5. Zero stock -> OBSOLETE succeeds and hides from BOM/operational catalog dropdowns
        $item->current_stock = 0;
        $item->save();
        $this->actAsAdmin()->postJson("/inventory/api/items/{$item->id}/lifecycle", [
            'lifecycle_status' => 'OBSOLETE',
        ])->assertOk();

        $bomPage = $this->actAsAdmin()->get('/inventory/recipe-management');
        $bomPage->assertOk();
        $bomPage->assertDontSee('LIFE-01');
    }

    public function test_six_bucket_stock_and_atp_calculation_accuracy(): void
    {
        $item = InventoryItem::create([
            'sku' => 'ATP-001', 'name' => 'Whole Chicken', 'category' => 'Poultry',
            'uom' => 'KG', 'cost_price' => 160, 'selling_price' => 240, 'current_stock' => 100,
            'min_stock' => 20, 'max_stock' => 200, 'storage_location' => 'Cold Room', 'is_active' => true,
        ]);

        // Physical 100 - Quarantined 10 - Reserved 20 = Available 70; In-Transit 15
        BranchStockBalance::create([
            'company_id' => $this->company->company_id,
            'branch_id' => $this->branch->branch_id,
            'inventory_item_id' => $item->id,
            'sku' => $item->sku,
            'on_hand_qty' => 100,
            'quarantined_qty' => 10,
            'reserved_qty' => 20,
            'in_transit_in_qty' => 15,
            'in_transit_out_qty' => 0,
            'on_order_qty' => 0,
            'avg_unit_cost' => 160,
        ]);

        // Open PO adding +30 On-Order
        $po = PurchaseOrder::create([
            'po_number' => 'PO-ATP-1',
            'vendor_name' => 'Poultry Farm Corp',
            'status' => 'approved',
        ]);
        PurchaseOrderItem::create([
            'purchase_order_id' => $po->id,
            'sku' => $item->sku,
            'item_name' => $item->name,
            'quantity' => 50,
            'received_quantity' => 20,
            'unit_price' => 160,
            'status' => 'partial',
        ]);

        // Open Stock Out future demand of -25
        $so = StockOutOrder::create([
            'order_number' => 'SO-ATP-1',
            'branch_id' => $this->branch->branch_id,
            'status' => 'APPROVED',
        ]);
        StockOutOrderItem::create([
            'stock_out_order_id' => $so->id,
            'inventory_item_id' => $item->id,
            'sku' => $item->sku,
            'item_name' => $item->name,
            'requested_qty' => 25,
            'packed_qty' => 0,
        ]);

        // Available = 100 - 10 - 20 = 70
        // ATP = 70 + 15 (In-Transit) + 30 (On-Order) - 25 (Future Demand) = 90
        $res = $this->actAsAdmin()->getJson("/inventory/api/items/{$item->id}/atp");
        $res->assertOk();
        $b = $res->json('buckets');
        $this->assertEquals(100.0, (float) $b['physical_on_hand']);
        $this->assertEquals(10.0, (float) $b['quarantined_qty']);
        $this->assertEquals(20.0, (float) $b['reserved_qty']);
        $this->assertEquals(70.0, (float) $b['available_qty']);
        $this->assertEquals(15.0, (float) $b['in_transit_qty']);
        $this->assertEquals(30.0, (float) $b['on_order_qty']);
        $this->assertEquals(25.0, (float) $b['future_demand_qty']);
        $this->assertEquals(90.0, (float) $b['atp_qty']);
    }

    private function assertThrowsDomain(callable $fn, string $needle): void
    {
        try {
            $fn();
            $this->fail("Expected DomainException containing '{$needle}' was not thrown.");
        } catch (DomainException $e) {
            $this->assertStringContainsString($needle, $e->getMessage());
        }
    }
}

