<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Inventory\InventoryCategory;
use App\Models\Inventory\InventoryItem;
use App\Models\Purchase\ProcurementVendor;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MasterDataPersistenceTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $company = Company::create([
            'company_code' => 'PERSIST-CO',
            'company_legal_name' => 'Persistence Test Inc.',
            'company_trade_name' => 'Persistence Test',
            'company_tax_id' => '000-333-444-000',
            'company_tax_type' => 'VAT Registered',
            'company_base_currency_code' => 'PHP',
            'company_timezone' => 'Asia/Manila',
            'fiscal_year_start_month' => 1,
            'company_country_code' => 'PH',
            'company_type' => 'Company',
            'company_is_active' => true,
        ]);

        $branch = Branch::create([
            'company_id' => $company->company_id,
            'branch_code' => 'HQ',
            'branch_name' => 'Main HQ',
            'branch_city' => 'Makati',
            'branch_type' => 'Store / Dine-In',
            'branch_is_active' => true,
        ]);

        $this->user = User::factory()->create([
            'role' => 'Admin',
            'default_company_id' => $company->company_id,
            'default_branch_id' => $branch->branch_id,
        ]);
    }

    public function test_saved_item_persists_across_page_reload_and_appears_in_bom(): void
    {
        $resp = $this->actingAs($this->user)->postJson(route('inventory.api.items.save'), [
            'sku' => 'WAF-PREM-001',
            'name' => 'Premium Waffles',
            'category' => 'Pastries & Desserts',
            'subcategory' => 'Waffles',
            'category_path' => ['Pastries & Desserts', 'Waffles'],
            'uom' => 'PCS',
            'cost_price' => 42.50,
            'selling_price' => 185.00,
            'min_stock' => 10,
            'target_stock' => 80,
            'tracking_by' => 'lots',
            'track_stock' => true,
            'has_bom' => true,
            'is_active' => true,
        ]);

        $resp->assertStatus(201);
        $resp->assertJsonPath('item.sku', 'WAF-PREM-001');
        $resp->assertJsonPath('item.tracking_by', 'lots');

        $this->assertDatabaseHas('item_master', [
            'sku' => 'WAF-PREM-001',
            'name' => 'Premium Waffles',
            'category' => 'Pastries & Desserts',
        ]);
        $this->assertDatabaseHas('item_categories', [
            'name' => 'Pastries & Desserts',
        ]);

        // Reload Item Master page and confirm hydrated output contains saved item
        $reloadResp = $this->actingAs($this->user)->get(route('inventory.product-categories'));
        $reloadResp->assertStatus(200);
        $reloadResp->assertSee('WAF-PREM-001', false);
        $reloadResp->assertSee('Premium Waffles', false);

        // Confirm BOM Configuration page also sees the saved item in Item Picker
        $bomResp = $this->actingAs($this->user)->get(route('inventory.recipe-management'));
        $bomResp->assertStatus(200);
        $bomResp->assertSee('WAF-PREM-001', false);
        $bomResp->assertSee('Premium Waffles', false);
    }

    public function test_category_create_rename_and_delete_persist_to_sqlite(): void
    {
        $createResp = $this->actingAs($this->user)->postJson(route('inventory.api.categories.save'), [
            'name' => 'Bakery Goods',
            'level' => 1,
            'icon' => 'ph-cookie',
            'color' => 'amber',
            'description' => 'Freshly baked items',
        ]);
        $createResp->assertStatus(200);
        $this->assertDatabaseHas('item_categories', ['name' => 'Bakery Goods']);

        InventoryItem::create([
            'sku' => 'BAK-01',
            'name' => 'Croissant',
            'category' => 'Bakery Goods',
            'uom' => 'PCS',
            'is_active' => true,
        ]);

        $renameResp = $this->actingAs($this->user)->postJson(route('inventory.api.categories.save'), [
            'original_name' => 'Bakery Goods',
            'name' => 'Artisan Bakery',
            'level' => 1,
            'icon' => 'ph-cookie',
            'color' => 'amber',
        ]);
        $renameResp->assertStatus(200);
        $this->assertDatabaseHas('item_categories', ['name' => 'Artisan Bakery']);
        $this->assertDatabaseHas('item_master', ['sku' => 'BAK-01', 'category' => 'Artisan Bakery']);

        $delResp = $this->actingAs($this->user)->deleteJson(route('inventory.api.categories.delete'), [
            'name' => 'Artisan Bakery',
        ]);
        $delResp->assertStatus(200);
        $this->assertNull(InventoryCategory::where('name', 'Artisan Bakery')->first());
        $this->assertDatabaseHas('item_master', ['sku' => 'BAK-01', 'category' => 'Uncategorized']);
    }

    public function test_bulk_item_import_persists_to_sqlite(): void
    {
        $resp = $this->actingAs($this->user)->postJson(route('inventory.api.items.import'), [
            'items' => [
                [
                    'sku' => 'IMP-FLOUR-01',
                    'name' => 'Imported Bread Flour',
                    'category' => 'Raw Ingredients',
                    'uom' => 'KG',
                    'cost_price' => 65.00,
                    'selling_price' => 0,
                ],
                [
                    'sku' => 'IMP-SUGAR-01',
                    'name' => 'Imported White Sugar',
                    'category' => 'Raw Ingredients',
                    'uom' => 'KG',
                    'cost_price' => 72.00,
                    'selling_price' => 0,
                ],
            ],
        ]);

        $resp->assertStatus(200);
        $resp->assertJsonPath('added', 2);
        $this->assertDatabaseHas('item_master', ['sku' => 'IMP-FLOUR-01']);
        $this->assertDatabaseHas('item_master', ['sku' => 'IMP-SUGAR-01']);
    }

    public function test_vendor_save_and_profile_metadata_persist_across_reload(): void
    {
        $resp = $this->actingAs($this->user)->postJson(route('purchase.api.vendors.save'), [
            'vendor_code' => 'VND-MILL-01',
            'legal_name' => 'Manila Flour Milling Corp.',
            'trade_name' => 'Manila Flour',
            'category' => 'Dry Goods',
            'contact_person' => 'Maria Santos',
            'email' => 'orders@manilaflour.test',
            'phone' => '+63 917 555 0101',
            'address' => 'Pasig City, Metro Manila',
            'tax_id' => '123-456-789-000',
            'payment_terms' => 'Net 30 Days',
            'profile_meta' => [
                'status' => 'Active Preferred',
                'terms' => ['payment' => 'Net 30 Days', 'leadTimeDays' => 2, 'mov' => 5000],
                'contacts' => [
                    ['name' => 'Maria Santos', 'email' => 'orders@manilaflour.test', 'role' => 'sales', 'isDefault' => true],
                ],
                'catalog' => [
                    ['sku' => 'FLR-25KG', 'name' => 'Baker Flour 25kg Sack', 'cost' => 1450],
                ],
            ],
        ]);

        $resp->assertStatus(201);
        $resp->assertJsonPath('vendor.vendor_code', 'VND-MILL-01');
        $this->assertDatabaseHas('vendor_master', [
            'vendor_code' => 'VND-MILL-01',
            'legal_name' => 'Manila Flour Milling Corp.',
        ]);

        $vendor = ProcurementVendor::where('vendor_code', 'VND-MILL-01')->firstOrFail();
        $this->assertSame('Active Preferred', $vendor->profile_meta['status'] ?? null);
        $this->assertCount(1, $vendor->profile_meta['catalog'] ?? []);

        // Reload Vendor Masterlist page and confirm hydrated payload persists
        $reloadResp = $this->actingAs($this->user)->get(route('purchase.vendor-masterlist'));
        $reloadResp->assertStatus(200);
        $reloadResp->assertSee('VND-MILL-01', false);
        $reloadResp->assertSee('Manila Flour Milling Corp.', false);
    }
}

