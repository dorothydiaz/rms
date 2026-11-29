<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Inventory\BillOfMaterials;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\UnitOfMeasure;
use App\Models\Inventory\UomCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BomManagementTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;
    protected InventoryItem $premiumWaffles;
    protected InventoryItem $goodWaffles;
    protected InventoryItem $waffleTrim;
    protected InventoryItem $flour;
    protected InventoryItem $butter;

    protected function setUp(): void
    {
        parent::setUp();

        $company = Company::create([
            'company_code' => 'BOM-CO',
            'company_legal_name' => 'BOM Test Kitchen Inc.',
            'company_trade_name' => 'BOM Test Kitchen',
            'company_tax_id' => '000-222-333-000',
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
            'branch_code' => 'MAIN',
            'branch_name' => 'Main Kitchen',
            'branch_city' => 'Makati',
            'branch_type' => 'Store / Dine-In',
            'branch_is_active' => true,
        ]);

        $this->user = User::factory()->create([
            'role' => 'Admin',
            'default_company_id' => $company->company_id,
            'default_branch_id' => $branch->branch_id,
        ]);

        UomCategory::firstOrCreate(['category_code' => 'WEIGHT'], ['category_name' => 'Weight', 'base_uom_code' => 'KG', 'category_is_active' => true]);
        UomCategory::firstOrCreate(['category_code' => 'COUNT'], ['category_name' => 'Count', 'base_uom_code' => 'PCS', 'category_is_active' => true]);

        UnitOfMeasure::firstOrCreate(['uom_code' => 'KG'], ['uom_name' => 'Kilogram', 'uom_category' => 'WEIGHT', 'uom_type' => 'REFERENCE', 'base_ratio' => 1, 'is_base_unit' => true, 'uom_is_active' => true]);
        UnitOfMeasure::firstOrCreate(['uom_code' => 'G'], ['uom_name' => 'Gram', 'uom_category' => 'WEIGHT', 'uom_type' => 'SMALLER', 'base_ratio' => 0.001, 'is_base_unit' => false, 'uom_is_active' => true]);
        UnitOfMeasure::firstOrCreate(['uom_code' => 'PCS'], ['uom_name' => 'Piece', 'uom_category' => 'COUNT', 'uom_type' => 'REFERENCE', 'base_ratio' => 1, 'is_base_unit' => true, 'uom_is_active' => true]);

        $this->premiumWaffles = InventoryItem::create([
            'sku' => 'FIN-WAFF-PREM',
            'name' => 'Premium Waffles',
            'category' => 'Pastries & Desserts',
            'uom' => 'PCS',
            'cost_price' => 0,
            'selling_price' => 180.00,
            'current_stock' => 0,
            'min_stock' => 5,
            'max_stock' => 100,
            'storage_location' => 'Main Storage',
            'is_active' => true,
        ]);

        $this->goodWaffles = InventoryItem::create([
            'sku' => 'FIN-WAFF-GOOD',
            'name' => 'Good Waffles',
            'category' => 'Pastries & Desserts',
            'uom' => 'PCS',
            'cost_price' => 0,
            'selling_price' => 135.00,
            'current_stock' => 0,
            'min_stock' => 5,
            'max_stock' => 100,
            'storage_location' => 'Main Storage',
            'is_active' => true,
        ]);

        $this->waffleTrim = InventoryItem::create([
            'sku' => 'BYP-WAFF-TRIM',
            'name' => 'Waffle Crumb Trim',
            'category' => 'By-Products',
            'uom' => 'KG',
            'cost_price' => 0,
            'selling_price' => 25.00,
            'current_stock' => 0,
            'min_stock' => 0,
            'max_stock' => 50,
            'storage_location' => 'Main Storage',
            'is_active' => true,
        ]);

        $this->flour = InventoryItem::create([
            'sku' => 'RAW-FLOUR',
            'name' => 'All-Purpose Flour',
            'category' => 'Raw Ingredients',
            'uom' => 'KG',
            'cost_price' => 80.00,
            'selling_price' => 0,
            'current_stock' => 50,
            'min_stock' => 5,
            'max_stock' => 200,
            'storage_location' => 'Dry Storage',
            'is_active' => true,
        ]);

        $this->butter = InventoryItem::create([
            'sku' => 'RAW-BUTTER',
            'name' => 'Unsalted Butter',
            'category' => 'Raw Ingredients',
            'uom' => 'KG',
            'cost_price' => 400.00,
            'selling_price' => 0,
            'current_stock' => 20,
            'min_stock' => 2,
            'max_stock' => 100,
            'storage_location' => 'Cold Storage',
            'is_active' => true,
        ]);
    }

    public function test_recipe_management_page_hydrates_initial_products_and_workspace_tabs(): void
    {
        $response = $this->actingAs($this->user)->get(route('inventory.recipe-management'));

        $response->assertStatus(200);
        // Verifies $initialProducts bug fix and Workspace Tabs markup
        $response->assertSee('FIN-WAFF-PREM', false);
        $response->assertSee('Premium Waffles', false);
        $response->assertSee('id="bomWorkspaceTabs"', false);
        $response->assertSee('id="bomWorkspaceDirectory"', false);
        $response->assertSee('id="bomWorkspaceConfigure"', false);
        $response->assertSee('id="bomItemPickerDropdown"', false);
        $response->assertSee('data-uom-select', false);
        $response->assertSee('rfq-kpi-grid', false);
    }

    public function test_can_save_bom_with_ingredients_quality_grades_and_byproducts(): void
    {
        // 500 G flour @ 80/KG = 40.00; 250 G butter @ 400/KG = 100.00 => raw = 140.00
        // + 20 labor + 0 overhead = 160 batch for yield 4 PCS => 40.00 / PCS
        $payload = [
            'finished_item_id' => $this->premiumWaffles->id,
            'uom' => 'PCS',
            'yield_quantity' => 4,
            'labor_cost' => 20,
            'overhead_cost' => 0,
            'selling_price' => 180,
            'explode_on_sale' => true,
            'ingredients' => [
                [
                    'raw_item_id' => $this->flour->id,
                    'quantity' => 500,
                    'uom' => 'G',
                    'waste_percentage' => 0,
                    'unit_cost' => 80,
                ],
                [
                    'raw_item_id' => $this->butter->id,
                    'quantity' => 250,
                    'uom' => 'G',
                    'waste_percentage' => 0,
                    'unit_cost' => 400,
                ],
            ],
            'outputs' => [
                [
                    'output_type' => 'QUALITY_GRADE',
                    'output_item_id' => $this->goodWaffles->id,
                    'expected_quantity' => 4,
                    'uom' => 'PCS',
                    'cost_allocation_pct' => 0,
                    'shares_same_recipe' => true,
                ],
                [
                    'output_type' => 'BY_PRODUCT',
                    'output_item_id' => $this->waffleTrim->id,
                    'expected_quantity' => 0.2,
                    'uom' => 'KG',
                    'cost_allocation_pct' => 0,
                ],
            ],
        ];

        $response = $this->actingAs($this->user)->postJson(route('inventory.api.boms.save'), $payload);

        $response->assertStatus(201);
        $response->assertJsonPath('success', true);
        $response->assertJsonPath('bom.total_raw_cost', 140);
        $response->assertJsonPath('bom.total_cost', 160);
        $response->assertJsonPath('bom.unit_cost', 40);
        $response->assertJsonPath('bom.has_uom_warning', false);
        $response->assertJsonCount(2, 'bom.ingredients');
        $response->assertJsonCount(2, 'bom.outputs');

        // Converted unit_cost persisted: Flour 80/KG -> 0.08/G, Butter 400/KG -> 0.4/G
        $this->assertEquals(0.08, (float) $response->json('bom.ingredients.0.unit_cost'));
        $this->assertEquals(0.4, (float) $response->json('bom.ingredients.1.unit_cost'));

        $this->assertDatabaseHas('bom_header', [
            'finished_item_id' => $this->premiumWaffles->id,
            'sku' => 'FIN-WAFF-PREM',
            'unit_cost' => 40.00,
        ]);
        $this->assertDatabaseHas('bom_outputs', [
            'output_type' => 'QUALITY_GRADE',
            'output_item_id' => $this->goodWaffles->id,
            'shares_same_recipe' => 1,
        ]);
        $this->assertDatabaseHas('bom_outputs', [
            'output_type' => 'BY_PRODUCT',
            'output_item_id' => $this->waffleTrim->id,
        ]);
    }

    public function test_can_save_bom_with_unlinked_uom_without_blocking(): void
    {
        // Flour base UOM is KG (WEIGHT), but user selects PCS (COUNT) -> no conversion link, MUST NOT block save
        $payload = [
            'finished_item_id' => $this->goodWaffles->id,
            'uom' => 'PCS',
            'yield_quantity' => 2,
            'labor_cost' => 0,
            'overhead_cost' => 0,
            'ingredients' => [
                [
                    'raw_item_id' => $this->flour->id,
                    'quantity' => 1,
                    'uom' => 'PCS',
                    'waste_percentage' => 0,
                    'unit_cost' => 80,
                ],
            ],
            'outputs' => [],
        ];

        $response = $this->actingAs($this->user)->postJson(route('inventory.api.boms.save'), $payload);

        $response->assertStatus(201);
        $response->assertJsonPath('success', true);
        $response->assertJsonPath('bom.has_uom_warning', true);
        $this->assertDatabaseHas('bom_header', [
            'finished_item_id' => $this->goodWaffles->id,
            'has_uom_warning' => 1,
        ]);
    }

    public function test_can_update_and_delete_bom_atomically(): void
    {
        $createResp = $this->actingAs($this->user)->postJson(route('inventory.api.boms.save'), [
            'finished_item_id' => $this->premiumWaffles->id,
            'uom' => 'PCS',
            'yield_quantity' => 2,
            'ingredients' => [
                [
                    'raw_item_id' => $this->flour->id,
                    'quantity' => 1,
                    'uom' => 'KG',
                    'unit_cost' => 80,
                ],
            ],
            'outputs' => [
                [
                    'output_type' => 'BY_PRODUCT',
                    'output_item_id' => $this->waffleTrim->id,
                    'expected_quantity' => 0.1,
                    'uom' => 'KG',
                ],
            ],
        ]);
        $createResp->assertStatus(201);
        $bomId = (int) $createResp->json('bom.id');

        $updateResp = $this->actingAs($this->user)->postJson(route('inventory.api.boms.save'), [
            'id' => $bomId,
            'finished_item_id' => $this->premiumWaffles->id,
            'uom' => 'PCS',
            'yield_quantity' => 4,
            'ingredients' => [
                [
                    'raw_item_id' => $this->butter->id,
                    'quantity' => 1,
                    'uom' => 'KG',
                    'unit_cost' => 400,
                ],
            ],
            'outputs' => [],
        ]);
        $updateResp->assertStatus(200);
        $updateResp->assertJsonPath('bom.unit_cost', 100);
        $updateResp->assertJsonCount(1, 'bom.ingredients');
        $updateResp->assertJsonCount(0, 'bom.outputs');

        $delResp = $this->actingAs($this->user)->deleteJson(route('inventory.api.boms.delete', ['id' => $bomId]));
        $delResp->assertStatus(200);
        $delResp->assertJsonPath('deleted_id', $bomId);

        $this->assertNull(BillOfMaterials::find($bomId));
        $this->assertDatabaseCount('bom_lines', 0);
        $this->assertDatabaseCount('bom_outputs', 0);
    }

    public function test_bom_unit_cost_converts_by_uom_and_is_authoritative_from_item_master(): void
    {
        // Flour is 80/KG in Item Master; tampered client unit_cost (999) MUST be ignored
        $resp = $this->actingAs($this->user)->postJson(route('inventory.api.boms.save'), [
            'finished_item_id' => $this->premiumWaffles->id,
            'uom' => 'PCS',
            'yield_quantity' => 2,
            'ingredients' => [
                [
                    'raw_item_id' => $this->flour->id,
                    'quantity' => 500,
                    'uom' => 'G',
                    'unit_cost' => 999,
                ],
            ],
        ]);

        $resp->assertStatus(201);
        $this->assertEquals(0.08, (float) $resp->json('bom.ingredients.0.unit_cost'));
        $this->assertEquals(40.0, (float) $resp->json('bom.ingredients.0.total_cost'));
        $this->assertEquals(20.0, (float) $resp->json('bom.unit_cost'));
    }

    public function test_item_master_price_change_auto_updates_all_linked_boms(): void
    {
        // Create BOM using 500 G Flour (@ 80/KG = 40.00 raw; yield 2 => unit_cost 20.00)
        $bomResp = $this->actingAs($this->user)->postJson(route('inventory.api.boms.save'), [
            'finished_item_id' => $this->premiumWaffles->id,
            'uom' => 'PCS',
            'yield_quantity' => 2,
            'selling_price' => 100.00,
            'ingredients' => [
                [
                    'raw_item_id' => $this->flour->id,
                    'quantity' => 500,
                    'uom' => 'G',
                ],
            ],
        ]);
        $bomResp->assertStatus(201);
        $bomId = (int) $bomResp->json('bom.id');

        // Update Flour cost_price in Item Master from 80.00 -> 120.00
        $itemSaveResp = $this->actingAs($this->user)->postJson(route('inventory.api.items.save'), [
            'id' => $this->flour->id,
            'sku' => $this->flour->sku,
            'name' => $this->flour->name,
            'category' => $this->flour->category,
            'uom' => 'KG',
            'cost_price' => 120.00,
            'selling_price' => 0,
        ]);
        $itemSaveResp->assertStatus(200);

        // Linked BOM line & header costs MUST update automatically:
        // 500 G * (120 * 0.001 = 0.12/G) = 60.00 raw; yield 2 => unit_cost = 30.00
        // Margin vs 180.00 Item Master selling_price (Wait: raw item changed, not finished item, so selling_price stays 100 -> 70% margin)
        $updatedBom = BillOfMaterials::with('items')->findOrFail($bomId);
        $this->assertEquals(0.12, (float) $updatedBom->items->first()->unit_cost);
        $this->assertEquals(60.0, (float) $updatedBom->items->first()->total_cost);
        $this->assertEquals(60.0, (float) $updatedBom->total_raw_cost);
        $this->assertEquals(30.0, (float) $updatedBom->unit_cost);
        $this->assertEquals(70.0, (float) $updatedBom->margin_percentage);

        // Also update Finished Item selling_price in Item Master (180 -> 200) -> BOM margin updates too (85%)
        $finSaveResp = $this->actingAs($this->user)->postJson(route('inventory.api.items.save'), [
            'id' => $this->premiumWaffles->id,
            'sku' => $this->premiumWaffles->sku,
            'name' => $this->premiumWaffles->name,
            'category' => $this->premiumWaffles->category,
            'uom' => 'PCS',
            'cost_price' => 0,
            'selling_price' => 200.00,
        ]);
        $finSaveResp->assertStatus(200);

        $updatedBom->refresh();
        $this->assertEquals(200.0, (float) $updatedBom->selling_price);
        $this->assertEquals(85.0, (float) $updatedBom->margin_percentage);
    }
}
