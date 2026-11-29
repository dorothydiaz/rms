<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Inventory\InventoryCategory;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\UnitOfMeasure;
use App\Models\Inventory\UomCategory;
use App\Models\Inventory\Warehouse;
use App\Models\Inventory\WarehouseLocation;
use App\Models\Inventory\WarehouseMovementRoute;
use App\Models\Purchase\ProcurementVendor;
use App\Models\Purchase\PurchaseOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Tests\TestCase;

class WarehouseBranchLinkTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;
    protected Company $company;
    protected Branch $branchA;
    protected Branch $branchB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::create([
            'company_code' => 'TEST-CO',
            'company_legal_name' => 'Test Company Inc.',
            'company_trade_name' => 'Test Company',
            'company_tax_id' => '000-111-222-000',
            'company_tax_type' => 'VAT Registered',
            'company_base_currency_code' => 'PHP',
            'company_timezone' => 'Asia/Manila',
            'fiscal_year_start_month' => 1,
            'company_country_code' => 'PH',
            'company_type' => 'Company',
            'company_is_active' => true,
        ]);

        $this->branchA = Branch::create([
            'company_id' => $this->company->company_id,
            'branch_code' => 'BR-A',
            'branch_name' => 'Alpha Branch',
            'branch_city' => 'Makati',
            'branch_type' => 'Store / Dine-In',
            'branch_is_active' => true,
        ]);

        $this->branchB = Branch::create([
            'company_id' => $this->company->company_id,
            'branch_code' => 'BR-B',
            'branch_name' => 'Beta Branch',
            'branch_city' => 'Manila',
            'branch_type' => 'Store / Dine-In',
            'branch_is_active' => true,
        ]);

        $this->user = User::factory()->create([
            'role' => 'Admin',
            'default_company_id' => $this->company->company_id,
            'default_branch_id' => $this->branchA->branch_id,
        ]);
    }

    public function test_creating_branch_auto_provisions_default_warehouse_virtual_stock_and_routes(): void
    {
        $response = $this->actingAs($this->user)->post(route('config.business-settings.branches.store'), [
            'company_id' => $this->company->company_id,
            'branch_code' => 'BR-C',
            'branch_name' => 'Gamma Branch',
            'branch_type' => 'Store / Dine-In',
            'branch_city' => 'Taguig',
        ]);

        $response->assertRedirect();

        $gamma = Branch::where('branch_code', 'BR-C')->firstOrFail();
        $warehouse = Warehouse::where('branch_id', (string) $gamma->branch_id)->first();

        $this->assertNotNull($warehouse);
        $this->assertTrue($warehouse->is_default);
        $this->assertSame('WH-BRC', $warehouse->warehouse_code);

        $this->assertDatabaseHas('warehouse_locations', [
            'warehouse_id' => $warehouse->warehouse_id,
            'location_code' => 'STOCK',
            'location_kind' => 'Physical',
            'is_default' => 1,
        ]);

        $this->assertDatabaseHas('warehouse_locations', [
            'warehouse_id' => $warehouse->warehouse_id,
            'location_code' => 'VRT-STOCK',
            'location_kind' => 'Virtual',
            'is_default' => 1,
        ]);

        $this->assertSame(
            4,
            WarehouseMovementRoute::where('warehouse_id', $warehouse->warehouse_id)->count()
        );
    }

    public function test_creating_warehouse_via_api_auto_provisions_physical_virtual_stock_and_routes(): void
    {
        $response = $this->actingAs($this->user)
            ->withSession([
                'active_company_id' => $this->company->company_id,
                'active_branch_id' => $this->branchA->branch_id,
                'checked_company_ids' => [$this->company->company_id],
                'checked_branch_ids' => [$this->branchA->branch_id],
            ])
            ->postJson(route('inventory.api.warehouses.save'), [
                'code' => 'WH-ALPHA-2',
                'name' => 'Alpha Cold Annex',
                'branch_id' => $this->branchA->branch_id,
                'address' => 'Makati City',
                'is_active' => true,
            ]);

        $response->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('warehouse_id', 'WH-ALPHA-2');

        $this->assertDatabaseHas('warehouses', [
            'warehouse_id' => 'WH-ALPHA-2',
            'branch_id' => (string) $this->branchA->branch_id,
        ]);

        $this->assertDatabaseHas('warehouse_locations', [
            'warehouse_id' => 'WH-ALPHA-2',
            'location_code' => 'STOCK',
            'location_kind' => 'Physical',
        ]);

        $this->assertDatabaseHas('warehouse_locations', [
            'warehouse_id' => 'WH-ALPHA-2',
            'location_code' => 'VRT-STOCK',
            'location_kind' => 'Virtual',
        ]);

        $this->assertSame(
            4,
            WarehouseMovementRoute::where('warehouse_id', 'WH-ALPHA-2')->count()
        );
    }

    public function test_context_switcher_scopes_warehouses_and_movement_routes_by_branch(): void
    {
        // Scope to Branch A only
        $resA = $this->actingAs($this->user)
            ->withSession([
                'active_company_id' => $this->company->company_id,
                'active_branch_id' => $this->branchA->branch_id,
                'checked_company_ids' => [$this->company->company_id],
                'checked_branch_ids' => [$this->branchA->branch_id],
            ])
            ->getJson(route('inventory.api.warehouses'));

        $resA->assertStatus(200)->assertJsonCount(1, 'warehouses');
        $this->assertSame((int) $this->branchA->branch_id, $resA->json('warehouses.0.branch_id'));

        $routesA = $this->actingAs($this->user)
            ->withSession([
                'active_company_id' => $this->company->company_id,
                'active_branch_id' => $this->branchA->branch_id,
                'checked_company_ids' => [$this->company->company_id],
                'checked_branch_ids' => [$this->branchA->branch_id],
            ])
            ->getJson(route('inventory.api.movement-flows'));

        $routesA->assertStatus(200)->assertJsonCount(4, 'movementTypes');

        // Switch scope via Context Switcher to Branch B only
        $this->actingAs($this->user)
            ->postJson(route('context.scope'), [
                'company_ids' => [$this->company->company_id],
                'branch_ids' => [$this->branchB->branch_id],
                'active_branch_id' => $this->branchB->branch_id,
            ])
            ->assertStatus(200);

        $resB = $this->actingAs($this->user)->getJson(route('inventory.api.warehouses'));
        $resB->assertStatus(200)->assertJsonCount(1, 'warehouses');
        $this->assertSame((int) $this->branchB->branch_id, $resB->json('warehouses.0.branch_id'));

        // Select both branches in Context Switcher
        $this->actingAs($this->user)
            ->postJson(route('context.scope'), [
                'company_ids' => [$this->company->company_id],
                'branch_ids' => [$this->branchA->branch_id, $this->branchB->branch_id],
                'active_branch_id' => $this->branchA->branch_id,
            ])
            ->assertStatus(200);

        $resBoth = $this->actingAs($this->user)->getJson(route('inventory.api.warehouses'));
        $resBoth->assertStatus(200)->assertJsonCount(2, 'warehouses');
    }

    public function test_clean_inventory_purchase_command_clears_items_vendors_and_txns_but_keeps_uoms_and_branch_warehouses(): void
    {
        $uomCat = UomCategory::firstOrCreate(
            ['category_code' => 'COUNT'],
            [
                'category_id' => (string) Str::uuid(),
                'category_name' => 'Count',
                'base_uom_code' => 'PCS',
                'category_is_active' => true,
            ]
        );
        UnitOfMeasure::firstOrCreate(
            ['uom_code' => 'PCS'],
            [
                'uom_id' => (string) Str::uuid(),
                'uom_name' => 'Piece',
                'uom_category' => $uomCat->category_code,
                'base_ratio' => 1,
                'is_base_unit' => true,
                'uom_is_active' => true,
            ]
        );

        $expectedUomCatCount = UomCategory::count();
        $expectedUomCount = UnitOfMeasure::count();

        InventoryCategory::create(['name' => 'Demo Cat', 'slug' => 'demo-cat', 'code' => 'DEMO', 'is_active' => true]);
        InventoryItem::create(['sku' => 'DEMO-1', 'name' => 'Demo Item', 'category' => 'Demo Cat', 'uom' => 'PCS', 'is_active' => true]);
        ProcurementVendor::create(['vendor_code' => 'V-DEMO', 'legal_name' => 'Demo Vendor', 'is_active' => true]);
        PurchaseOrder::create(['po_number' => 'PO-DEMO-1', 'po_type' => 'vendor', 'vendor_name' => 'Demo Vendor', 'status' => 'Draft PO']);

        Artisan::call('rms:clean-inventory-purchase', ['--force' => true]);

        $this->assertSame(0, InventoryCategory::count());
        $this->assertSame(0, InventoryItem::count());
        $this->assertSame(0, ProcurementVendor::count());
        $this->assertSame(0, PurchaseOrder::count());

        // UOM catalog and branch warehouses/locations/routes remain intact
        $this->assertSame($expectedUomCatCount, UomCategory::count());
        $this->assertSame($expectedUomCount, UnitOfMeasure::count());
        $this->assertSame(2, Warehouse::count());
        $this->assertSame(4, WarehouseLocation::count());
        $this->assertSame(8, WarehouseMovementRoute::count());
    }
}

