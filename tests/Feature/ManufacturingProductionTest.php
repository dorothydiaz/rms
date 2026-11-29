<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Inventory\BillOfMaterials;
use App\Models\Inventory\BillOfMaterialsItem;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\ProductionOrder;
use App\Models\Inventory\ProductionOrderItem;
use App\Models\Inventory\ProductionOrderOutput;
use App\Models\Inventory\StockLedger;
use App\Models\Inventory\UnitOfMeasure;
use App\Models\Inventory\UomCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ManufacturingProductionTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;
    protected Branch $branch;
    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::create([
            'company_code' => 'MFG-CO',
            'company_legal_name' => 'Manufacturing Test Foods Inc.',
            'company_trade_name' => 'MFG Test Foods',
            'company_tax_id' => '000-555-777-000',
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
            'branch_code' => 'PLANT-1',
            'branch_name' => 'Central Processing Plant',
            'branch_city' => 'Makati',
            'branch_type' => 'Commissary',
            'branch_is_active' => true,
        ]);

        $this->user = User::factory()->create([
            'role' => 'Admin',
            'default_company_id' => $this->company->company_id,
            'default_branch_id' => $this->branch->branch_id,
        ]);

        UomCategory::firstOrCreate(['category_code' => 'WEIGHT'], [
            'category_name' => 'Weight',
            'base_uom_code' => 'KG',
            'category_is_active' => true,
        ]);
        UomCategory::firstOrCreate(['category_code' => 'COUNT'], [
            'category_name' => 'Count',
            'base_uom_code' => 'PCS',
            'category_is_active' => true,
        ]);

        UnitOfMeasure::firstOrCreate(['uom_code' => 'KG'], [
            'uom_name' => 'Kilogram',
            'uom_category' => 'WEIGHT',
            'uom_type' => 'REFERENCE',
            'base_ratio' => 1,
            'is_base_unit' => true,
            'uom_is_active' => true,
        ]);
        UnitOfMeasure::firstOrCreate(['uom_code' => 'G'], [
            'uom_name' => 'Gram',
            'uom_category' => 'WEIGHT',
            'uom_type' => 'SMALLER',
            'base_ratio' => 0.001,
            'is_base_unit' => false,
            'uom_is_active' => true,
        ]);
        UnitOfMeasure::firstOrCreate(['uom_code' => 'PCS'], [
            'uom_name' => 'Piece',
            'uom_category' => 'COUNT',
            'uom_type' => 'REFERENCE',
            'base_ratio' => 1,
            'is_base_unit' => true,
            'uom_is_active' => true,
        ]);
    }

    private function actAsPlantAdmin()
    {
        return $this->actingAs($this->user)->withSession([
            'active_company_id' => $this->company->company_id,
            'active_branch_id' => $this->branch->branch_id,
        ]);
    }

    public function test_mango_multi_output_batch_allocates_grades_coproduct_byproduct_credit_and_scrap(): void
    {
        $rawMango = InventoryItem::create([
            'sku' => 'RAW-MANGO', 'name' => 'Raw Green Mangoes', 'category' => 'Produce',
            'uom' => 'KG', 'cost_price' => 50.00, 'selling_price' => 0, 'current_stock' => 1500,
            'min_stock' => 100, 'max_stock' => 3000, 'storage_location' => 'Cold Room', 'is_active' => true,
        ]);
        $mangoGradeA = InventoryItem::create([
            'sku' => 'MANGO-GR-A', 'name' => 'Mango Grade A (Export)', 'category' => 'Finished Goods',
            'uom' => 'KG', 'cost_price' => 0, 'selling_price' => 180.00, 'current_stock' => 0,
            'min_stock' => 10, 'max_stock' => 1000, 'storage_location' => 'Finished Goods', 'is_active' => true,
        ]);
        $mangoGradeB = InventoryItem::create([
            'sku' => 'MANGO-GR-B', 'name' => 'Mango Grade B (Local)', 'category' => 'Finished Goods',
            'uom' => 'KG', 'cost_price' => 0, 'selling_price' => 110.00, 'current_stock' => 0,
            'min_stock' => 10, 'max_stock' => 1000, 'storage_location' => 'Finished Goods', 'is_active' => true,
        ]);
        $mangoPuree = InventoryItem::create([
            'sku' => 'CO-MANGO-PUREE', 'name' => 'Mango Puree Cutlets', 'category' => 'Semi-Finished',
            'uom' => 'KG', 'cost_price' => 0, 'selling_price' => 95.00, 'current_stock' => 0,
            'min_stock' => 10, 'max_stock' => 1000, 'storage_location' => 'Chiller', 'is_active' => true,
        ]);
        $mangoPeels = InventoryItem::create([
            'sku' => 'BYP-MANGO-PEEL', 'name' => 'Mango Peels & Seeds', 'category' => 'By-Products',
            'uom' => 'KG', 'cost_price' => 0, 'selling_price' => 12.00, 'current_stock' => 0,
            'min_stock' => 0, 'max_stock' => 2000, 'storage_location' => 'Feed Bay', 'is_active' => true,
        ]);

        $bom = BillOfMaterials::create([
            'bom_code' => 'BOM-MANGO-001',
            'finished_item_id' => $mangoGradeA->id,
            'sku' => $mangoGradeA->sku,
            'item_name' => $mangoGradeA->name,
            'yield_quantity' => 1000,
            'uom' => 'KG',
            'labor_cost' => 5000,
            'overhead_cost' => 0,
            'total_raw_cost' => 50000,
            'total_bom_cost' => 55000,
            'unit_cost' => 55.00,
            'is_active' => true,
        ]);

        BillOfMaterialsItem::create([
            'bill_of_materials_id' => $bom->id,
            'raw_item_id' => $rawMango->id,
            'sku' => $rawMango->sku,
            'raw_item_name' => $rawMango->name,
            'quantity' => 1000,
            'uom' => 'KG',
            'waste_percentage' => 0,
            'unit_cost' => 50.00,
            'total_cost' => 50000,
        ]);

        $res = $this->actAsPlantAdmin()->postJson('/inventory/api/production/create-batch', [
            'bill_of_materials_id' => $bom->id,
            'planned_quantity' => 1000,
            'target_status' => 'COMPLETED',
            'production_date' => '2026-11-30',
            'produced_by' => 'Plant Operator',
            'allocation_method' => 'FIXED_PCT',
            'labor_cost' => 5000,
            'overhead_cost' => 0,
            'components' => [[
                'raw_item_id' => $rawMango->id,
                'uom' => 'KG',
                'required_qty' => 1000,
                'actual_consumed_qty' => 1000,
                'source_lot_number' => 'LOT-FARM-01',
            ]],
            'outputs' => [
                [
                    'output_type' => 'PRIMARY',
                    'output_item_id' => $mangoGradeA->id,
                    'grade_label' => 'Grade A (Export)',
                    'uom' => 'KG',
                    'expected_quantity' => 500,
                    'output_quantity' => 500,
                    'cost_allocation_pct' => 65,
                    'disposition' => 'INVENTORY',
                ],
                [
                    'output_type' => 'QUALITY_GRADE',
                    'output_item_id' => $mangoGradeB->id,
                    'grade_label' => 'Grade B (Local)',
                    'uom' => 'KG',
                    'expected_quantity' => 200,
                    'output_quantity' => 200,
                    'cost_allocation_pct' => 20,
                    'disposition' => 'INVENTORY',
                ],
                [
                    'output_type' => 'CO_PRODUCT',
                    'output_item_id' => $mangoPuree->id,
                    'grade_label' => 'Puree Co-Product',
                    'uom' => 'KG',
                    'expected_quantity' => 150,
                    'output_quantity' => 150,
                    'cost_allocation_pct' => 15,
                    'disposition' => 'INVENTORY',
                ],
                [
                    'output_type' => 'BY_PRODUCT',
                    'output_item_id' => $mangoPeels->id,
                    'grade_label' => 'Compost / Feed',
                    'uom' => 'KG',
                    'expected_quantity' => 100,
                    'output_quantity' => 100,
                    'salvage_unit_value' => 10.00,
                    'disposition' => 'INVENTORY',
                ],
                [
                    'output_type' => 'SCRAP',
                    'output_item_id' => $rawMango->id,
                    'uom' => 'KG',
                    'expected_quantity' => 50,
                    'output_quantity' => 50,
                    'scrap_reason_code' => 'SHRINKAGE',
                    'disposition' => 'WASTE_DISPOSAL',
                ],
            ],
        ]);

        $res->assertOk();
        $order = ProductionOrder::with('outputs')->firstOrFail();

        // Gross = 50,000 + 5,000 = 55,000; By-product credit = 100 * 10 = 1,000 -> Net = 54,000
        $this->assertEquals(1000.00, (float) $order->byproduct_credit_total);
        $this->assertEquals(54000.00, (float) $order->net_production_cost);
        $this->assertEquals(50.0, (float) $order->scrap_quantity);
        $this->assertCount(5, $order->outputs);

        // Verify per-SKU stock balances
        $this->assertEquals(500.0, (float) $rawMango->fresh()->current_stock);
        $this->assertEquals(500.0, (float) $mangoGradeA->fresh()->current_stock);
        $this->assertEquals(200.0, (float) $mangoGradeB->fresh()->current_stock);
        $this->assertEquals(150.0, (float) $mangoPuree->fresh()->current_stock);
        $this->assertEquals(100.0, (float) $mangoPeels->fresh()->current_stock);

        // Verify allocated unit costs: Grade A = 54000*0.65/500 = 70.20, Grade B = 54000*0.20/200 = 54.00, Puree = 54000*0.15/150 = 54.00
        $outA = $order->outputs->firstWhere('sku', 'MANGO-GR-A');
        $outB = $order->outputs->firstWhere('sku', 'MANGO-GR-B');
        $outC = $order->outputs->firstWhere('sku', 'CO-MANGO-PUREE');
        $this->assertEquals(70.20, round((float) $outA->output_unit_cost, 2));
        $this->assertEquals(54.00, round((float) $outB->output_unit_cost, 2));
        $this->assertEquals(54.00, round((float) $outC->output_unit_cost, 2));
    }

    public function test_component_variant_and_uom_conversion_deducts_normalized_stock_and_variant_cost(): void
    {
        $butter = InventoryItem::create([
            'sku' => 'RAW-BUTTER', 'name' => 'Salted Butter', 'category' => 'Dairy',
            'uom' => 'KG', 'cost_price' => 100.00, 'selling_price' => 0, 'current_stock' => 20,
            'min_stock' => 2, 'max_stock' => 100, 'storage_location' => 'Chiller', 'is_active' => true,
            'metadata' => [
                'variants' => [
                    ['id' => 'v_anchor', 'group' => 'Brand', 'name' => 'Anchor Unsalted', 'sku' => 'RAW-BUTTER-ANC', 'costPrice' => 80.00, 'sellingPrice' => 0],
                    ['id' => 'v_lurpak', 'group' => 'Brand', 'name' => 'Lurpak Block', 'sku' => 'RAW-BUTTER-LUR', 'costPrice' => 140.00, 'sellingPrice' => 0],
                ],
            ],
        ]);
        $pastry = InventoryItem::create([
            'sku' => 'FIN-CROIS', 'name' => 'Croissant Batch', 'category' => 'Bakery',
            'uom' => 'PCS', 'cost_price' => 0, 'selling_price' => 65.00, 'current_stock' => 0,
            'min_stock' => 10, 'max_stock' => 500, 'storage_location' => 'Display', 'is_active' => true,
        ]);

        $bom = BillOfMaterials::create([
            'bom_code' => 'BOM-CROIS', 'finished_item_id' => $pastry->id,
            'sku' => $pastry->sku, 'item_name' => $pastry->name,
            'yield_quantity' => 10, 'uom' => 'PCS',
            'labor_cost' => 0, 'overhead_cost' => 0,
            'total_raw_cost' => 50, 'total_bom_cost' => 50, 'unit_cost' => 5, 'is_active' => true,
        ]);

        BillOfMaterialsItem::create([
            'bill_of_materials_id' => $bom->id, 'raw_item_id' => $butter->id,
            'sku' => $butter->sku, 'raw_item_name' => $butter->name,
            'quantity' => 500, 'uom' => 'G', 'waste_percentage' => 0,
            'unit_cost' => 0.10, 'total_cost' => 50,
        ]);

        $res = $this->actAsPlantAdmin()->postJson('/inventory/api/production/create-batch', [
            'bill_of_materials_id' => $bom->id,
            'planned_quantity' => 10,
            'target_status' => 'COMPLETED',
            'production_date' => '2026-11-30',
            'produced_by' => 'Baker 1',
            'components' => [[
                'raw_item_id' => $butter->id,
                'uom' => 'G',
                'required_qty' => 500,
                'actual_consumed_qty' => 500,
                'variant_sku' => 'RAW-BUTTER-ANC',
                'variant_name' => 'Anchor Unsalted',
                'variant_group' => 'Brand',
            ]],
            'outputs' => [[
                'output_type' => 'PRIMARY',
                'output_item_id' => $pastry->id,
                'uom' => 'PCS',
                'expected_quantity' => 10,
                'output_quantity' => 10,
                'cost_allocation_pct' => 100,
                'disposition' => 'INVENTORY',
            ]],
        ]);

        $res->assertOk();

        // 500 G -> 0.5 KG deducted from 20 KG => 19.5 KG left
        $this->assertEquals(19.5, (float) $butter->fresh()->current_stock);
        $comp = ProductionOrderItem::firstOrFail();
        $this->assertEquals('RAW-BUTTER-ANC', $comp->variant_sku);
        $this->assertEquals('Anchor Unsalted', $comp->variant_name);
        $this->assertEquals(0.001, (float) $comp->uom_conversion_factor);
        // 80/KG * 0.001 = 0.08/G * 500 G = 40.00 PHP
        $this->assertEquals(40.00, (float) $comp->total_cost);
    }

    public function test_shared_grade_allocation_assigns_equal_unit_cost_across_premium_and_good_waffles(): void
    {
        $batter = InventoryItem::create([
            'sku' => 'RAW-BATTER', 'name' => 'Waffle Batter', 'category' => 'Prep',
            'uom' => 'KG', 'cost_price' => 100.00, 'selling_price' => 0, 'current_stock' => 50,
            'min_stock' => 5, 'max_stock' => 200, 'storage_location' => 'Chiller', 'is_active' => true,
        ]);
        $premWaffles = InventoryItem::create([
            'sku' => 'WAFF-PREM', 'name' => 'Premium Waffles', 'category' => 'Bakery',
            'uom' => 'PCS', 'cost_price' => 0, 'selling_price' => 180.00, 'current_stock' => 0,
            'min_stock' => 5, 'max_stock' => 500, 'storage_location' => 'Main', 'is_active' => true,
        ]);
        $goodWaffles = InventoryItem::create([
            'sku' => 'WAFF-GOOD', 'name' => 'Good Waffles', 'category' => 'Bakery',
            'uom' => 'PCS', 'cost_price' => 0, 'selling_price' => 130.00, 'current_stock' => 0,
            'min_stock' => 5, 'max_stock' => 500, 'storage_location' => 'Main', 'is_active' => true,
        ]);

        $bom = BillOfMaterials::create([
            'bom_code' => 'BOM-WAFF-01', 'finished_item_id' => $premWaffles->id,
            'sku' => $premWaffles->sku, 'item_name' => $premWaffles->name,
            'yield_quantity' => 20, 'uom' => 'PCS',
            'labor_cost' => 0, 'overhead_cost' => 0,
            'total_raw_cost' => 500, 'total_bom_cost' => 500, 'unit_cost' => 25, 'is_active' => true,
        ]);
        BillOfMaterialsItem::create([
            'bill_of_materials_id' => $bom->id, 'raw_item_id' => $batter->id,
            'sku' => $batter->sku, 'raw_item_name' => $batter->name,
            'quantity' => 5, 'uom' => 'KG', 'waste_percentage' => 0,
            'unit_cost' => 100, 'total_cost' => 500,
        ]);

        $res = $this->actAsPlantAdmin()->postJson('/inventory/api/production/create-batch', [
            'bill_of_materials_id' => $bom->id,
            'planned_quantity' => 20,
            'target_status' => 'COMPLETED',
            'production_date' => '2026-11-30',
            'produced_by' => 'Waffle Station',
            'allocation_method' => 'SHARED_GRADE',
            'outputs' => [
                [
                    'output_type' => 'PRIMARY',
                    'output_item_id' => $premWaffles->id,
                    'grade_label' => 'Premium Grade',
                    'uom' => 'PCS',
                    'expected_quantity' => 12,
                    'output_quantity' => 12,
                    'disposition' => 'INVENTORY',
                ],
                [
                    'output_type' => 'QUALITY_GRADE',
                    'output_item_id' => $goodWaffles->id,
                    'grade_label' => 'Good Grade',
                    'uom' => 'PCS',
                    'expected_quantity' => 8,
                    'output_quantity' => 8,
                    'disposition' => 'INVENTORY',
                ],
            ],
        ]);

        $res->assertOk();
        $order = ProductionOrder::with('outputs')->firstOrFail();
        // Total cost = 5 KG * 100 = 500 PHP / 20 PCS = 25.00 PHP per piece for BOTH grades
        foreach ($order->outputs as $out) {
            $this->assertEquals(25.00, round((float) $out->output_unit_cost, 2));
        }
        $this->assertEquals(12.0, (float) $premWaffles->fresh()->current_stock);
        $this->assertEquals(8.0, (float) $goodWaffles->fresh()->current_stock);
    }

    public function test_lifecycle_qc_hold_release_regrade_trace_and_cancel_reversal(): void
    {
        $rawMilk = InventoryItem::create([
            'sku' => 'RAW-MILK', 'name' => 'Raw Milk', 'category' => 'Dairy',
            'uom' => 'KG', 'cost_price' => 40.00, 'selling_price' => 0, 'current_stock' => 100,
            'min_stock' => 10, 'max_stock' => 500, 'storage_location' => 'Tank', 'is_active' => true,
        ]);
        $gradeA = InventoryItem::create([
            'sku' => 'CHEESE-A', 'name' => 'Cheese Grade A', 'category' => 'Finished',
            'uom' => 'KG', 'cost_price' => 0, 'selling_price' => 300.00, 'current_stock' => 0,
            'min_stock' => 2, 'max_stock' => 200, 'storage_location' => 'Aging Room', 'is_active' => true,
        ]);
        $gradeB = InventoryItem::create([
            'sku' => 'CHEESE-B', 'name' => 'Cheese Grade B (Downgraded)', 'category' => 'Finished',
            'uom' => 'KG', 'cost_price' => 0, 'selling_price' => 180.00, 'current_stock' => 0,
            'min_stock' => 2, 'max_stock' => 200, 'storage_location' => 'Secondary', 'is_active' => true,
        ]);

        $bom = BillOfMaterials::create([
            'bom_code' => 'BOM-CHEESE', 'finished_item_id' => $gradeA->id,
            'sku' => $gradeA->sku, 'item_name' => $gradeA->name,
            'yield_quantity' => 10, 'uom' => 'KG',
            'labor_cost' => 0, 'overhead_cost' => 0,
            'total_raw_cost' => 400, 'total_bom_cost' => 400, 'unit_cost' => 40, 'is_active' => true,
        ]);
        BillOfMaterialsItem::create([
            'bill_of_materials_id' => $bom->id, 'raw_item_id' => $rawMilk->id,
            'sku' => $rawMilk->sku, 'raw_item_name' => $rawMilk->name,
            'quantity' => 10, 'uom' => 'KG', 'waste_percentage' => 0,
            'unit_cost' => 40, 'total_cost' => 400,
        ]);

        // 1. Create PLANNED batch -> zero stock movement yet
        $createRes = $this->actAsPlantAdmin()->postJson('/inventory/api/production/create-batch', [
            'bill_of_materials_id' => $bom->id,
            'planned_quantity' => 10,
            'target_status' => 'PLANNED',
            'production_date' => '2026-11-30',
            'produced_by' => 'Dairy Line 1',
            'components' => [[
                'raw_item_id' => $rawMilk->id, 'uom' => 'KG', 'required_qty' => 10, 'actual_consumed_qty' => 10, 'source_lot_number' => 'MILK-TANK-09',
            ]],
            'outputs' => [[
                'output_type' => 'PRIMARY', 'output_item_id' => $gradeA->id, 'grade_label' => 'Grade A', 'uom' => 'KG', 'expected_quantity' => 10, 'output_quantity' => 10, 'cost_allocation_pct' => 100, 'disposition' => 'INVENTORY',
            ]],
        ]);
        $createRes->assertOk();
        $orderId = (int) $createRes->json('data.order.id');
        $this->assertEquals(100.0, (float) $rawMilk->fresh()->current_stock);

        // 2. START -> IN_PROGRESS
        $this->actAsPlantAdmin()->postJson("/inventory/api/production/{$orderId}/transition", ['action' => 'START'])
            ->assertOk()
            ->assertJsonPath('data.order.status', 'IN_PROGRESS');

        // 3. COMPLETE with QC Hold -> raw deducted (90 left), finished still 0 in QC Hold
        $this->actAsPlantAdmin()->postJson("/inventory/api/production/{$orderId}/transition", ['action' => 'COMPLETE', 'qc_hold_required' => true])
            ->assertOk()
            ->assertJsonPath('data.order.status', 'QC_HOLD');
        $this->assertEquals(90.0, (float) $rawMilk->fresh()->current_stock);
        $this->assertEquals(0.0, (float) $gradeA->fresh()->current_stock);

        // 4. RELEASE_QC -> status COMPLETED, finished posted (10 KG), auto-grade saved
        $relRes = $this->actAsPlantAdmin()->postJson("/inventory/api/production/{$orderId}/transition", [
            'action' => 'RELEASE_QC',
            'qc_metrics' => ['defect_pct' => 1.5, 'brix' => 15.0, 'moisture_pct' => 78.0],
        ])->assertOk()->assertJsonPath('data.order.status', 'COMPLETED');
        $this->assertEquals(10.0, (float) $gradeA->fresh()->current_stock);
        $this->assertEquals('GRADE_A', $relRes->json('data.order.qc_metrics.suggested.code'));

        // 5. REGRADE_OUTPUT -> move 4 KG from Cheese Grade A to Cheese Grade B
        $primaryOut = ProductionOrderOutput::where('production_order_id', $orderId)->firstOrFail();
        $this->actAsPlantAdmin()->postJson("/inventory/api/production/{$orderId}/transition", [
            'action' => 'REGRADE_OUTPUT',
            'source_output_id' => $primaryOut->work_order_output_id,
            'regrade_quantity' => 4,
            'target_item_id' => $gradeB->id,
            'target_grade_label' => 'Grade B (Aged Downgrade)',
            'target_unit_cost' => 30.00,
        ])->assertOk();

        $this->assertEquals(6.0, (float) $gradeA->fresh()->current_stock);
        $this->assertEquals(4.0, (float) $gradeB->fresh()->current_stock);

        // 6. Trace lot forward & backward
        $traceRes = $this->actAsPlantAdmin()->getJson('/inventory/api/production/trace-lot?lot=MILK-TANK-09');
        $traceRes->assertOk();
        $this->assertNotEmpty($traceRes->json('data.orders'));
        $this->assertNotEmpty($traceRes->json('data.ledger'));

        // 7. CANCEL -> reverses Grade A (-6), Grade B (-4), returns Raw Milk (+10 => 100)
        $this->actAsPlantAdmin()->postJson("/inventory/api/production/{$orderId}/transition", ['action' => 'CANCEL'])
            ->assertOk()
            ->assertJsonPath('data.order.status', 'CANCELLED');

        $this->assertEquals(100.0, (float) $rawMilk->fresh()->current_stock);
        $this->assertEquals(0.0, (float) $gradeA->fresh()->current_stock);
        $this->assertEquals(0.0, (float) $gradeB->fresh()->current_stock);
    }

    public function test_production_page_hydrates_studio_tabs_and_config_payload(): void
    {
        $res = $this->actAsPlantAdmin()->get('/inventory/production');
        $res->assertOk();
        $res->assertSee('Work Orders &amp; Runs', false);
        $res->assertSee('New Production Batch (Assembly Run)', false);
        $res->assertSee('QC Hold &amp; Re-Grading', false);
        $res->assertSee('Yield &amp; Grade Analytics', false);
        $res->assertSee('window.ProductionConfig', false);
    }
}

