<?php

namespace Tests\Feature;

use App\Models\Accounting\AcctFiscalPeriod;
use App\Models\Accounting\AcctFiscalYear;
use App\Models\Accounting\ChartOfAccount;
use App\Models\Accounting\GlJournalHeader;
use App\Models\Accounting\VendorBillHeader;
use App\Models\Accounting\VendorBillLine;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Inventory\BranchStockBalance;
use App\Models\Inventory\GoodsReceipt;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\InventoryPolicy;
use App\Models\Inventory\LandedCostVoucher;
use App\Models\Inventory\StockCostLayer;
use App\Models\Inventory\Warehouse;
use App\Models\Inventory\WarehouseLocation;
use App\Models\Purchase\ProcurementVendor;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Purchase\PurchaseOrderItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class GrnHardeningLandedCostPutawayTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;
    protected Branch $branch;
    protected User $user;
    protected Warehouse $warehouse;
    protected WarehouseLocation $defaultBin;
    protected WarehouseLocation $coldBin;
    protected ProcurementVendor $vendor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::create([
            'company_code' => 'GRN-CO',
            'company_legal_name' => 'Inbound Logistics Corp.',
            'company_trade_name' => 'Inbound Corp',
            'company_tax_id' => '000-222-333-000',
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
            'branch_name' => 'Central Receiving Depot',
            'branch_city' => 'Makati',
            'branch_type' => 'Commissary',
            'branch_is_active' => true,
        ]);

        $this->user = User::factory()->create([
            'role' => 'Admin',
            'default_company_id' => $this->company->company_id,
            'default_branch_id' => $this->branch->branch_id,
        ]);

        $fy = AcctFiscalYear::create([
            'company_id' => (string) $this->company->company_id,
            'year_code' => 'FY2026',
            'year_name' => 'Fiscal Year 2026',
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'status' => 'OPEN',
        ]);

        AcctFiscalPeriod::create([
            'fiscal_year_id' => $fy->fiscal_year_id,
            'company_id' => (string) $this->company->company_id,
            'period_number' => 11,
            'period_code' => '2026-11',
            'period_name' => 'November 2026 (Open)',
            'start_date' => '2026-11-01',
            'end_date' => '2026-11-30',
            'status' => 'OPEN',
        ]);

        foreach ([
            ['1210', 'Inventory Asset', 'ASSET', 'DEBIT', 'OPERATING', 'INVENTORY_ASSET'],
            ['2020', 'GRNI Accrued Purchases', 'LIABILITY', 'CREDIT', 'OPERATING', 'GRNI_ACCRUED_PURCHASES'],
            ['1220', 'Landed Cost Clearing', 'ASSET', 'DEBIT', 'OPERATING', 'LANDED_COST_CLEARING'],
            ['5010', 'Cost of Goods Sold', 'COGS', 'DEBIT', 'OPERATING', 'COGS'],
        ] as [$code, $name, $type, $bal, $cf, $role]) {
            ChartOfAccount::create([
                'company_id' => (string) $this->company->company_id,
                'account_code' => $code,
                'account_name' => $name,
                'account_type' => $type,
                'normal_balance' => $bal,
                'cash_flow_category' => $cf,
                'system_role' => $role,
                'is_active' => true,
            ]);
        }

        InventoryPolicy::create([
            'company_id' => $this->company->company_id,
            'scope_type' => 'GLOBAL',
            'default_valuation_method' => 'FIFO',
            'allow_negative_stock' => false,
            'block_lot_serial_negative' => true,
            'enforce_period_lock' => true,
            'gl_posting_mode' => 'AUTO_POST',
            'is_active' => true,
        ]);

        $this->warehouse = Warehouse::create([
            'warehouse_id' => (string) Str::uuid(),
            'warehouse_code' => 'WH-REC',
            'warehouse_name' => 'Receiving & Cold Hub',
            'warehouse_type' => 'CENTRAL',
            'company_id' => $this->company->company_id,
            'branch_id' => $this->branch->branch_id,
            'warehouse_country_code' => 'PH',
            'is_temperature_controlled' => true,
            'is_transit_warehouse' => false,
            'is_default' => true,
            'warehouse_is_active' => true,
        ]);

        $this->defaultBin = WarehouseLocation::create([
            'location_id' => (string) Str::uuid(),
            'warehouse_id' => $this->warehouse->warehouse_id,
            'location_code' => 'AMB-BIN-01',
            'location_name' => 'Ambient Dry Bin 01',
            'location_type' => 'INTERNAL',
            'location_kind' => 'BIN',
            'area_type' => 'STORAGE',
            'behavior' => 'STORAGE',
            'is_pickable' => true,
            'is_receipt_allowed' => true,
            'is_quarantine' => false,
            'is_default' => true,
            'location_is_active' => true,
        ]);

        $this->coldBin = WarehouseLocation::create([
            'location_id' => (string) Str::uuid(),
            'warehouse_id' => $this->warehouse->warehouse_id,
            'location_code' => 'COLD-ZONE-C1',
            'location_name' => 'Frozen & Dairy Chiller C1',
            'location_type' => 'INTERNAL',
            'location_kind' => 'BIN',
            'area_type' => 'COLD_STORAGE',
            'behavior' => 'STORAGE',
            'is_pickable' => true,
            'is_receipt_allowed' => true,
            'is_quarantine' => false,
            'is_default' => false,
            'location_is_active' => true,
        ]);

        $this->vendor = ProcurementVendor::create([
            'vendor_code' => 'VND-COLD-01',
            'legal_name' => 'Alpine Cold Logistics Inc.',
            'trade_name' => 'Alpine Cold',
            'category' => 'Dairy & Cold Chain',
            'payment_terms' => 'Net 30',
            'sourcing_channel' => 'Direct',
            'is_active' => true,
        ]);
    }

    public function test_stock_in_page_hydrates_phase5_tabs_putaway_and_landed_costs(): void
    {
        $response = $this->actingAs($this->user)->get(route('inventory.stock-in'));

        $response->assertOk();
        $response->assertSee('Posted GRNs', false);
        $response->assertSee('Landed Cost Allocation', false);
        $response->assertSee('Putaway Rules', false);
        $response->assertSee('stock-in-phase5', false);
    }

    public function test_grn_draft_post_putaway_rule_cost_layer_gl_and_atomic_reversal(): void
    {
        $item = InventoryItem::create([
            'sku' => 'CREAM-COLD-01',
            'name' => 'Chilled Cooking Cream 1L',
            'category' => 'Dairy',
            'uom' => 'PACK',
            'inventory_class' => 'RAW_MATERIAL',
            'lifecycle_status' => 'ACTIVE',
            'cost_price' => 100.00,
            'selling_price' => 160.00,
            'current_stock' => 0,
            'is_active' => true,
        ]);

        // 1. Configure Putaway Rule for Dairy -> COLD-ZONE-C1
        $this->actingAs($this->user)->postJson(route('inventory.api.putaway-rules.save'), [
            'warehouse_id' => $this->warehouse->warehouse_id,
            'rule_name' => 'Route Dairy to Chiller C1',
            'priority' => 5,
            'match_category' => 'Dairy',
            'requires_cold_chain' => true,
            'target_location_id' => $this->coldBin->location_id,
        ])->assertOk()->assertJsonPath('success', true);

        $po = PurchaseOrder::create([
            'po_number' => 'PO-2026-8801',
            'po_type' => 'vendor',
            'vendor_id' => $this->vendor->vendor_code,
            'vendor_name' => $this->vendor->legal_name,
            'delivery_location' => $this->warehouse->warehouse_name,
            'status' => 'Approved / Issued',
            'gross_total' => 1000.00,
        ]);
        $poItem = PurchaseOrderItem::create([
            'purchase_order_id' => $po->id,
            'sku' => $item->sku,
            'item_name' => $item->name,
            'uom' => 'PACK',
            'quantity' => 10,
            'unit_price' => 100.00,
            'total_amount' => 1000.00,
            'received_quantity' => 0,
            'status' => 'PENDING',
        ]);

        // 2. Save Draft GRN (6 accepted, 1 rejected) -> Zero ledger / stock / PO impact
        $draft = $this->actingAs($this->user)->postJson(route('inventory.api.stock-in.save-draft'), [
            'purchase_order_id' => $po->id,
            'warehouse_id' => $this->warehouse->warehouse_id,
            'received_at' => '2026-11-24',
            'lines' => [
                [
                    'inventory_item_id' => $item->id,
                    'purchase_order_item_id' => $poItem->id,
                    'accepted_qty' => 6,
                    'rejected_qty' => 1,
                    'unit_cost' => 100.00,
                    'lot_number' => 'LOT-DAIRY-01',
                ],
            ],
        ])->assertOk();

        $grnId = (int) $draft->json('receipt.id');
        $this->assertSame('DRAFT', $draft->json('receipt.status'));
        $this->assertSame('COLD-ZONE-C1', $draft->json('receipt.items.0.putaway_location_code'));
        $this->assertEquals(0.0, (float) $item->fresh()->current_stock);
        $this->assertEquals(0.0, (float) $poItem->fresh()->received_quantity);

        // 3. Post Draft GRN -> Assigns GRN-YYYY-NNNNN, Cost Layer, Branch Stock + Quarantine, GL Journal (DR 600 / CR GRNI 600)
        $posted = $this->actingAs($this->user)->postJson(route('inventory.api.stock-in.post', ['id' => $grnId]))->assertOk();
        $grnNo = $posted->json('receipt.grn_number');
        $this->assertStringStartsWith('GRN-2026-', $grnNo);
        $this->assertSame('POSTED', $posted->json('receipt.status'));

        $this->assertEquals(6.0, (float) $item->fresh()->current_stock);
        $this->assertEquals(6.0, (float) $poItem->fresh()->received_quantity);
        $this->assertSame('Partially Received', $po->fresh()->status);

        $bal = BranchStockBalance::where('branch_id', $this->branch->branch_id)->where('inventory_item_id', $item->id)->firstOrFail();
        $this->assertEquals(6.0, (float) $bal->on_hand_qty);
        $this->assertEquals(1.0, (float) $bal->quarantined_qty);

        $glId = $posted->json('receipt.gl_journal_id');
        $this->assertNotEmpty($glId);
        $gl = GlJournalHeader::with('lines')->where('journal_id', $glId)->firstOrFail();
        $this->assertEquals(600.00, (float) $gl->total_debit);
        $this->assertTrue($gl->lines->contains(fn ($l) => $l->account_code === '2020' && (float) $l->base_credit === 600.00));

        // 4. Reverse Posted GRN -> Restores PO balance, zero stock, zero quarantine, REV-GRN-*, and REVERSED GL
        $rev = $this->actingAs($this->user)->postJson(route('inventory.api.stock-in.reverse', ['id' => $grnId]), [
            'reason' => 'Wrong supplier shipment accepted',
            'reversal_date' => '2026-11-25',
        ])->assertOk();

        $this->assertSame('REV-' . $grnNo, $rev->json('reversal_doc_no'));
        $this->assertEquals(0.0, (float) $item->fresh()->current_stock);
        $this->assertEquals(0.0, (float) $bal->fresh()->on_hand_qty);
        $this->assertEquals(0.0, (float) $bal->fresh()->quarantined_qty);
        $this->assertEquals(0.0, (float) $poItem->fresh()->received_quantity);
        $this->assertSame('Approved / Issued', $po->fresh()->status);
        $this->assertSame('REVERSED', $gl->fresh()->status);
    }

    public function test_three_way_match_detects_matched_qty_mismatch_and_price_variance(): void
    {
        $item = InventoryItem::create([
            'sku' => 'FLOUR-3WM-01',
            'name' => 'Bread Flour 25kg',
            'category' => 'Dry Goods',
            'uom' => 'BAG',
            'inventory_class' => 'RAW_MATERIAL',
            'lifecycle_status' => 'ACTIVE',
            'cost_price' => 100.00,
            'selling_price' => 140.00,
            'current_stock' => 0,
            'is_active' => true,
        ]);

        $po = PurchaseOrder::create([
            'po_number' => 'PO-3WM-1001',
            'po_type' => 'vendor',
            'vendor_id' => $this->vendor->vendor_code,
            'vendor_name' => $this->vendor->legal_name,
            'delivery_location' => $this->warehouse->warehouse_name,
            'status' => 'Approved / Issued',
            'gross_total' => 1000.00,
        ]);
        $poLine = PurchaseOrderItem::create([
            'purchase_order_id' => $po->id,
            'sku' => $item->sku,
            'item_name' => $item->name,
            'uom' => 'BAG',
            'quantity' => 10,
            'unit_price' => 100.00,
            'total_amount' => 1000.00,
            'received_quantity' => 0,
            'status' => 'PENDING',
        ]);

        $draft = $this->actingAs($this->user)->postJson(route('inventory.api.stock-in.save-draft'), [
            'purchase_order_id' => $po->id,
            'warehouse_id' => $this->warehouse->warehouse_id,
            'received_at' => '2026-11-24',
            'lines' => [
                ['inventory_item_id' => $item->id, 'purchase_order_item_id' => $poLine->id, 'accepted_qty' => 10, 'unit_cost' => 100.00],
            ],
        ])->assertOk();

        $grnId = (int) $draft->json('receipt.id');
        $this->actingAs($this->user)->postJson(route('inventory.api.stock-in.post', ['id' => $grnId]))->assertOk();

        // Create matching Vendor Bill in Accounting
        $bill = VendorBillHeader::create([
            'vendor_bill_number' => 'BILL-2026-0001',
            'vendor_invoice_number' => 'INV-VND-901',
            'company_id' => (string) $this->company->company_id,
            'branch_id' => (string) $this->branch->branch_id,
            'vendor_id' => $this->vendor->id,
            'purchase_order_id' => $po->id,
            'vendor_invoice_date' => '2026-11-24',
            'bill_received_date' => '2026-11-24',
            'bill_due_date' => '2026-12-24',
            'bill_payment_terms_code' => 'NET30',
            'bill_currency_code' => 'PHP',
            'bill_exchange_rate' => 1.0,
            'bill_subtotal_amount' => 1000.00,
            'bill_tax_amount' => 0.00,
            'bill_shipping_amount' => 0.00,
            'bill_total_amount' => 1000.00,
            'bill_paid_amount' => 0.00,
            'bill_match_status' => 'UNMATCHED',
            'vendor_bill_status' => 'POSTED',
            'vendor_bill_approval_status' => 'APPROVED',
        ]);
        VendorBillLine::create([
            'vendor_bill_id' => $bill->vendor_bill_id,
            'line_number' => 1,
            'item_id' => (string) $item->id,
            'po_line_id' => (string) $poLine->id,
            'bill_line_description' => $item->name,
            'bill_quantity' => 10,
            'purchase_uom_code' => 'BAG',
            'bill_unit_price' => 100.00,
            'bill_line_tax_amount' => 0,
            'bill_line_subtotal' => 1000.00,
            'bill_line_total' => 1000.00,
        ]);

        // 1. Exact 3-Way Match -> MATCHED & syncs VendorBillHeader
        $this->actingAs($this->user)->postJson(route('inventory.api.stock-in.three-way-match', ['id' => $grnId]))
            ->assertOk()
            ->assertJsonPath('match.match_status', 'MATCHED');
        $this->assertSame('MATCHED', $bill->fresh()->bill_match_status);

        // 2. Price variance check (billed 115 vs PO 100)
        $this->actingAs($this->user)->postJson(route('inventory.api.stock-in.three-way-match', ['id' => $grnId]), [
            'invoice_lines' => [
                ['po_line_id' => $poLine->id, 'sku' => $item->sku, 'billed_qty' => 10, 'billed_unit_price' => 115.00],
            ],
        ])->assertOk()->assertJsonPath('match.match_status', 'PRICE_VARIANCE');

        // 3. Over-billed check (billed 12 vs PO 10)
        $this->actingAs($this->user)->postJson(route('inventory.api.stock-in.three-way-match', ['id' => $grnId]), [
            'invoice_lines' => [
                ['po_line_id' => $poLine->id, 'sku' => $item->sku, 'billed_qty' => 12, 'billed_unit_price' => 100.00],
            ],
        ])->assertOk()->assertJsonPath('match.match_status', 'OVER_BILLED');
    }

    public function test_post_receipt_landed_cost_allocation_splits_inventory_vs_cogs_and_reverses(): void
    {
        $itemA = InventoryItem::create([
            'sku' => 'LC-OLIVE-01',
            'name' => 'Extra Virgin Olive Oil 1L',
            'category' => 'Oils',
            'uom' => 'BTL',
            'inventory_class' => 'RAW_MATERIAL',
            'lifecycle_status' => 'ACTIVE',
            'cost_price' => 100.00,
            'selling_price' => 180.00,
            'current_stock' => 0,
            'is_active' => true,
        ]);
        $itemB = InventoryItem::create([
            'sku' => 'LC-TRUFFLE-01',
            'name' => 'Black Truffle Paste 500g',
            'category' => 'Specialty',
            'uom' => 'JAR',
            'inventory_class' => 'RAW_MATERIAL',
            'lifecycle_status' => 'ACTIVE',
            'cost_price' => 300.00,
            'selling_price' => 500.00,
            'current_stock' => 0,
            'is_active' => true,
        ]);

        // Receive 10 x 100 = ₱1000 (25%) and 10 x 300 = ₱3000 (75%)
        $draft = $this->actingAs($this->user)->postJson(route('inventory.api.stock-in.save-draft'), [
            'warehouse_id' => $this->warehouse->warehouse_id,
            'received_at' => '2026-11-24',
            'lines' => [
                ['inventory_item_id' => $itemA->id, 'accepted_qty' => 10, 'unit_cost' => 100.00],
                ['inventory_item_id' => $itemB->id, 'accepted_qty' => 10, 'unit_cost' => 300.00],
            ],
        ])->assertOk();

        $grnId = (int) $draft->json('receipt.id');
        $posted = $this->actingAs($this->user)->postJson(route('inventory.api.stock-in.post', ['id' => $grnId]))->assertOk();
        $grnNo = $posted->json('receipt.grn_number');

        // Simulate 5 of Item A already sold/consumed (50% remaining inventory, 50% COGS)
        $layerA = StockCostLayer::where('source_doc_no', $grnNo)->where('sku', $itemA->sku)->firstOrFail();
        $layerA->update(['remaining_qty' => 5.0000]);
        $itemA->update(['current_stock' => 5.00]);

        $layerB = StockCostLayer::where('source_doc_no', $grnNo)->where('sku', $itemB->sku)->firstOrFail();

        // Allocate ₱400 Freight + Customs BY_VALUE weeks after receipt
        $allocRes = $this->actingAs($this->user)->postJson(route('inventory.api.landed-costs.allocate'), [
            'goods_receipt_id' => $grnId,
            'allocation_date' => '2026-11-26',
            'allocation_method' => 'BY_VALUE',
            'vendor_bill_ref' => 'FWD-INV-400',
            'freight_cost' => 300.00,
            'customs_cost' => 100.00,
        ])->assertOk();

        $voucherId = (int) $allocRes->json('voucher.id');
        $voucherNo = $allocRes->json('voucher.voucher_number');
        $this->assertStringStartsWith('LCV-2026-', $voucherNo);
        $this->assertEquals(400.00, (float) $allocRes->json('voucher.total_landed_cost'));
        // Item A = ₱100 split 50/50 (₱50 Inv + ₱50 COGS); Item B = ₱300 (100% Inv) => Inv ₱350 / COGS ₱50
        $this->assertEquals(350.00, (float) $allocRes->json('voucher.allocated_to_inventory'));
        $this->assertEquals(50.00, (float) $allocRes->json('voucher.allocated_to_cogs'));

        $this->assertEquals(110.00, (float) $layerA->fresh()->unit_cost);
        $this->assertEquals(330.00, (float) $layerB->fresh()->unit_cost);
        $this->assertEquals(400.00, (float) GoodsReceipt::findOrFail($grnId)->landed_cost_allocated_total);

        $glId = $allocRes->json('voucher.gl_journal_id');
        $this->assertNotEmpty($glId);
        $gl = GlJournalHeader::with('lines')->where('journal_id', $glId)->firstOrFail();
        $this->assertEquals(400.00, (float) $gl->total_debit);
        $this->assertTrue($gl->lines->contains(fn ($l) => $l->account_code === '1220' && (float) $l->base_credit === 400.00));

        $this->assertDatabaseHas('inventory_ledger', [
            'reference_no' => $voucherNo,
            'transaction_type' => 'LANDED_COST_ALLOCATION',
        ]);

        // Reverse Landed Cost Voucher cleanly -> Restores original layer costs & reverses GL
        $revRes = $this->actingAs($this->user)->postJson(route('inventory.api.landed-costs.reverse', ['id' => $voucherId]), [
            'reason' => 'Freight invoice billed to wrong shipment',
            'reversal_date' => '2026-11-27',
        ])->assertOk();

        $this->assertSame('REV-' . $voucherNo, $revRes->json('reversal_doc_no'));
        $this->assertEquals(100.00, (float) $layerA->fresh()->unit_cost);
        $this->assertEquals(300.00, (float) $layerB->fresh()->unit_cost);
        $this->assertEquals(0.00, (float) GoodsReceipt::findOrFail($grnId)->landed_cost_allocated_total);
        $this->assertSame('REVERSED', $gl->fresh()->status);
    }
}

