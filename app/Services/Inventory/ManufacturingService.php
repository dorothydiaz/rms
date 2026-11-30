<?php

namespace App\Services\Inventory;

use App\Models\Inventory\BillOfMaterials;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\ProductionOrder;
use App\Models\Inventory\ProductionOrderItem;
use App\Models\Inventory\ProductionOrderOutput;
use App\Models\Inventory\StockLedger;
use App\Models\Inventory\UnitOfMeasure;
use App\Services\CompanyBranchContext;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

class ManufacturingService
{
    public function resolveUomFactor(string $fromCode, string $toCode, Collection $uomMap): array
    {
        $fromUpper = strtoupper(trim($fromCode));
        $toUpper = strtoupper(trim($toCode));
        if ($fromUpper === '' || $toUpper === '' || $fromUpper === $toUpper) {
            return ['linked' => true, 'factor' => 1.0];
        }

        $fromUnit = $uomMap->get($fromUpper);
        $toUnit = $uomMap->get($toUpper);
        if (!$fromUnit || !$toUnit) {
            return ['linked' => false, 'factor' => 1.0];
        }

        if (strtoupper((string) $fromUnit->uom_category) !== strtoupper((string) $toUnit->uom_category)) {
            return ['linked' => false, 'factor' => 1.0];
        }

        $toRatio = (float) ($toUnit->base_ratio ?: 1.0);
        $factor = $toRatio > 0 ? ((float) ($fromUnit->base_ratio ?: 1.0) / $toRatio) : 1.0;

        return ['linked' => true, 'factor' => $factor];
    }

    public function suggestAutoGrade(array $qcMetrics): array
    {
        $defect = isset($qcMetrics['defect_pct']) && $qcMetrics['defect_pct'] !== '' ? (float) $qcMetrics['defect_pct'] : 0.0;
        $brix = isset($qcMetrics['brix']) && $qcMetrics['brix'] !== '' ? (float) $qcMetrics['brix'] : null;
        $moisture = isset($qcMetrics['moisture_pct']) && $qcMetrics['moisture_pct'] !== '' ? (float) $qcMetrics['moisture_pct'] : null;

        if ($defect > 15.0 || ($brix !== null && $brix < 8.0)) {
            return [
                'grade' => 'Reject / Scrap',
                'code' => 'REJECT',
                'reason' => 'Defect % > 15% or Brix below minimum 8.0° threshold.',
            ];
        }
        if ($defect <= 3.0 && ($brix === null || $brix >= 14.0) && ($moisture === null || $moisture <= 82.0)) {
            return [
                'grade' => 'Grade A (Export)',
                'code' => 'GRADE_A',
                'reason' => 'Defect ≤ 3%, high Brix (≥ 14°), optimal moisture.',
            ];
        }
        if ($defect <= 8.0 && ($brix === null || $brix >= 11.0)) {
            return [
                'grade' => 'Grade B (Local)',
                'code' => 'GRADE_B',
                'reason' => 'Defect ≤ 8%, standard Brix (≥ 11°).',
            ];
        }

        return [
            'grade' => 'Grade C (Processing)',
            'code' => 'GRADE_C',
            'reason' => 'Cosmetic/moisture tolerance suited for puree or secondary processing.',
        ];
    }

    public function createBatch(array $payload, string $performedBy): array
    {
        $bom = BillOfMaterials::with(['finishedItem', 'items.rawItem', 'outputs.outputItem'])
            ->findOrFail($payload['bill_of_materials_id']);

        $uomMap = UnitOfMeasure::where('uom_is_active', true)
            ->get()
            ->keyBy(fn($u) => strtoupper((string) $u->uom_code));

        $plannedQty = max(0.01, (float) $payload['planned_quantity']);
        $baseYield = max(0.0001, (float) ($bom->yield_quantity ?: 1.0));
        $scale = $plannedQty / $baseYield;

        $qcHoldRequired = !empty($payload['qc_hold_required']);
        $requestedStatus = strtoupper((string) ($payload['target_status'] ?? 'COMPLETED'));
        if (!in_array($requestedStatus, ['PLANNED', 'IN_PROGRESS', 'QC_HOLD', 'COMPLETED'], true)) {
            $requestedStatus = 'COMPLETED';
        }
        if ($qcHoldRequired && $requestedStatus === 'COMPLETED') {
            $requestedStatus = 'QC_HOLD';
        }
        if ($requestedStatus === 'QC_HOLD') {
            $qcHoldRequired = true;
        }

        $allocationMethod = strtoupper((string) ($payload['allocation_method'] ?? 'FIXED_PCT'));
        if (!in_array($allocationMethod, ['FIXED_PCT', 'WEIGHT', 'NRV', 'SHARED_GRADE'], true)) {
            $allocationMethod = 'FIXED_PCT';
        }

        // 1. Prepare Components (from submitted components OR BOM defaults)
        $rawCompInputs = !empty($payload['components']) && is_array($payload['components'])
            ? $payload['components']
            : $bom->items->map(function ($line) use ($scale) {
                return [
                    'raw_item_id' => (int) $line->raw_item_id,
                    'uom' => (string) $line->uom,
                    'required_qty' => round($scale * (float) $line->quantity * (1 + ((float) ($line->waste_percentage ?? 0) / 100)), 4),
                    'actual_consumed_qty' => round($scale * (float) $line->quantity * (1 + ((float) ($line->waste_percentage ?? 0) / 100)), 4),
                    'bom_standard_qty' => (float) $line->quantity,
                    'is_substitute' => false,
                ];
            })->values()->all();

        $compItemIds = collect($rawCompInputs)->pluck('raw_item_id')->filter()->unique()->values();
        $compItemsMap = InventoryItem::whereIn('id', $compItemIds)->get()->keyBy('id');

        $preparedComponents = [];
        $shortages = [];
        $totalRawCost = 0.0;
        $totalMaterialVarianceCost = 0.0;

        foreach ($rawCompInputs as $row) {
            $rawItem = $compItemsMap->get((int) ($row['raw_item_id'] ?? 0));
            if (!$rawItem) {
                continue;
            }
            $compUom = strtoupper(trim((string) ($row['uom'] ?? $rawItem->uom ?? 'PCS')));
            $baseUom = strtoupper(trim((string) ($rawItem->uom ?? $compUom)));
            $uomRes = $this->resolveUomFactor($compUom, $baseUom, $uomMap);
            $factor = (float) $uomRes['factor'];

            $reqQty = max(0.0, (float) ($row['required_qty'] ?? 0));
            $actualQty = max(0.0, (float) ($row['actual_consumed_qty'] ?? $reqQty));
            $varianceQty = round($actualQty - $reqQty, 4);

            // Resolve component variant cost & label if variant_sku is selected
            $variantSku = trim((string) ($row['variant_sku'] ?? '')) ?: null;
            $variantName = trim((string) ($row['variant_name'] ?? '')) ?: null;
            $variantGroup = trim((string) ($row['variant_group'] ?? '')) ?: null;
            $baseUnitCost = (float) ($rawItem->cost_price ?? 0);

            if ($variantSku !== null) {
                $variants = is_array($rawItem->metadata) ? ($rawItem->metadata['variants'] ?? []) : [];
                foreach ($variants as $v) {
                    if (strcasecmp((string) ($v['sku'] ?? ''), $variantSku) === 0) {
                        $variantName = $variantName ?: (string) ($v['name'] ?? '');
                        $variantGroup = $variantGroup ?: (string) ($v['group'] ?? '');
                        if (isset($v['costPrice']) && (float) $v['costPrice'] > 0) {
                            $baseUnitCost = (float) $v['costPrice'];
                        }
                        break;
                    }
                }
            }

            $convertedUnitCost = round($baseUnitCost * $factor, 4);
            $lineCost = round($actualQty * $convertedUnitCost, 2);
            $totalRawCost += $lineCost;
            $totalMaterialVarianceCost += ($varianceQty * $convertedUnitCost);

            $consumedBaseQty = round($actualQty * $factor, 4);
            $availableBaseStock = (float) $rawItem->current_stock;
            $isShortage = $consumedBaseQty > $availableBaseStock + 0.0001;

            if ($isShortage) {
                $shortages[] = [
                    'item_id' => (int) $rawItem->id,
                    'sku' => $variantSku ?: (string) $rawItem->sku,
                    'name' => $variantName ? "{$rawItem->name} ({$variantName})" : (string) $rawItem->name,
                    'uom' => $baseUom,
                    'required_qty' => $consumedBaseQty,
                    'available_stock' => round($availableBaseStock, 4),
                    'deficit' => round($consumedBaseQty - $availableBaseStock, 4),
                ];
            }

            $preparedComponents[] = [
                'raw_item_id' => (int) $rawItem->id,
                'sku' => (string) $rawItem->sku,
                'item_name' => (string) $rawItem->name,
                'uom' => $compUom,
                'base_uom' => $baseUom,
                'uom_conversion_factor' => $factor,
                'bom_standard_qty' => (float) ($row['bom_standard_qty'] ?? $reqQty),
                'required_qty' => $reqQty,
                'actual_consumed_qty' => $actualQty,
                'variance_qty' => $varianceQty,
                'source_lot_number' => trim((string) ($row['source_lot_number'] ?? '')) ?: null,
                'variant_sku' => $variantSku,
                'variant_name' => $variantName,
                'variant_group' => $variantGroup,
                'is_substitute' => !empty($row['is_substitute']),
                'available_stock_before' => $availableBaseStock,
                'is_shortage' => $isShortage,
                'base_unit_cost' => $baseUnitCost,
                'consumed_base_qty' => $consumedBaseQty,
                'unit_cost' => $convertedUnitCost,
                'total_cost' => $lineCost,
                'notes' => $row['notes'] ?? null,
            ];
        }

        $proceedWithShortage = !empty($payload['proceed_with_shortage']);
        if (in_array($requestedStatus, ['COMPLETED', 'QC_HOLD'], true) && !empty($shortages) && !$proceedWithShortage) {
            return [
                'has_shortage' => true,
                'shortages' => $shortages,
            ];
        }

        // 2. Prepare Outputs (Multi-Output, Grades, Co-Products, By-Products & Scrap)
        $rawOutputInputs = !empty($payload['outputs']) && is_array($payload['outputs'])
            ? $payload['outputs']
            : $this->buildDefaultOutputsFromBom($bom, $plannedQty, (float) ($payload['actual_quantity'] ?? $plannedQty), $scale);

        $outItemIds = collect($rawOutputInputs)->pluck('output_item_id')->filter()->unique()->values();
        $outItemsMap = $outItemIds->isNotEmpty()
            ? InventoryItem::whereIn('id', $outItemIds)->get()->keyBy('id')
            : collect();

        $laborCost = isset($payload['labor_cost']) && is_numeric($payload['labor_cost'])
            ? (float) $payload['labor_cost']
            : round((float) $bom->labor_cost * $scale, 2);
        $overheadCost = isset($payload['overhead_cost']) && is_numeric($payload['overhead_cost'])
            ? (float) $payload['overhead_cost']
            : round((float) $bom->overhead_cost * $scale, 2);

        $byproductCreditTotal = 0.0;
        $disposalCostTotal = 0.0;
        $totalGoodAndPrimaryQty = 0.0;
        $totalPrimaryQty = 0.0;
        $totalScrapQty = 0.0;
        $scrapReasonNotes = [];

        $normalizedOutputs = [];
        foreach ($rawOutputInputs as $idx => $outRow) {
            $type = strtoupper((string) ($outRow['output_type'] ?? 'PRIMARY'));
            if (!in_array($type, ['PRIMARY', 'QUALITY_GRADE', 'CO_PRODUCT', 'BY_PRODUCT', 'SCRAP'], true)) {
                $type = 'PRIMARY';
            }

            $outItem = $outItemsMap->get((int) ($outRow['output_item_id'] ?? 0)) ?: $bom->finishedItem;
            $qty = max(0.0, (float) ($outRow['output_quantity'] ?? 0));
            $scrapQty = $type === 'SCRAP' ? $qty : max(0.0, (float) ($outRow['output_scrap_quantity'] ?? 0));
            $expectedQty = max(0.0, (float) ($outRow['expected_quantity'] ?? $qty));
            $outUom = strtoupper(trim((string) ($outRow['uom'] ?? $outItem?->uom ?? $bom->uom ?? 'PCS')));

            $disposition = strtoupper((string) ($outRow['disposition'] ?? ($type === 'SCRAP' ? 'WASTE_DISPOSAL' : 'INVENTORY')));
            if ($qcHoldRequired && in_array($type, ['PRIMARY', 'QUALITY_GRADE', 'CO_PRODUCT'], true) && $disposition === 'INVENTORY') {
                $disposition = 'QC_HOLD';
            }

            $salvageUnit = max(0.0, (float) ($outRow['salvage_unit_value'] ?? 0));
            $salvageCredit = 0.0;
            $disposalCost = max(0.0, (float) ($outRow['disposal_cost'] ?? 0));

            if ($type === 'BY_PRODUCT' && in_array($disposition, ['INVENTORY', 'RECYCLE', 'QC_HOLD'], true) && $salvageUnit > 0) {
                $salvageCredit = round($qty * $salvageUnit, 2);
                $byproductCreditTotal += $salvageCredit;
            }
            if ($disposition === 'WASTE_DISPOSAL') {
                $disposalCostTotal += $disposalCost;
            }
            if ($type === 'SCRAP') {
                $totalScrapQty += $qty;
                if (!empty($outRow['scrap_reason_code'])) {
                    $scrapReasonNotes[] = (string) $outRow['scrap_reason_code'];
                }
            } else {
                $totalGoodAndPrimaryQty += $qty;
                if (in_array($type, ['PRIMARY', 'QUALITY_GRADE'], true)) {
                    $totalPrimaryQty += $qty;
                }
            }

            $normalizedOutputs[] = [
                'index' => $idx,
                'output_type' => $type,
                'output_item_id' => $outItem ? (int) $outItem->id : null,
                'sku' => (string) ($outItem?->sku ?? $bom->sku),
                'item_name' => (string) ($outItem?->name ?? $bom->item_name),
                'grade_label' => trim((string) ($outRow['grade_label'] ?? '')) ?: null,
                'uom' => $outUom,
                'base_uom' => strtoupper((string) ($outItem?->uom ?? $outUom)),
                'expected_quantity' => $expectedQty,
                'output_quantity' => $qty,
                'output_scrap_quantity' => $scrapQty,
                'cost_allocation_pct' => (float) ($outRow['cost_allocation_pct'] ?? 0),
                'salvage_unit_value' => $salvageUnit,
                'salvage_credit_total' => $salvageCredit,
                'disposal_cost' => $disposalCost,
                'disposition' => $disposition,
                'scrap_reason_code' => trim((string) ($outRow['scrap_reason_code'] ?? '')) ?: null,
                'catch_weight_kg' => isset($outRow['catch_weight_kg']) && is_numeric($outRow['catch_weight_kg']) ? (float) $outRow['catch_weight_kg'] : null,
                'selling_price' => (float) ($outItem?->selling_price ?? 0),
            ];
        }

        $totalRawCost = round($totalRawCost, 2);
        $totalProductionCost = round($totalRawCost + $laborCost + $overheadCost + $disposalCostTotal, 2);
        $netProductionCost = round(max(0.0, $totalProductionCost - $byproductCreditTotal), 2);

        $normalizedOutputs = $this->allocateCostsAcrossOutputs($normalizedOutputs, $netProductionCost, $allocationMethod);

        // Overall primary yield qty reported on header
        $reportedActualQty = $totalPrimaryQty > 0
            ? $totalPrimaryQty
            : ($totalGoodAndPrimaryQty > 0 ? $totalGoodAndPrimaryQty : max(0.01, (float) ($payload['actual_quantity'] ?? $plannedQty)));
        $efficiencyPercent = $plannedQty > 0 ? round(($reportedActualQty / $plannedQty) * 100, 2) : 100.0;
        $headerUnitCost = $reportedActualQty > 0 ? round($netProductionCost / $reportedActualQty, 4) : 0.0;

        $productionDate = $payload['production_date'];
        $expiryDate = $payload['expiry_date'] ?? null;
        if (!$expiryDate && ($bom->shelf_life_days ?? 0) > 0) {
            $expiryDate = date('Y-m-d', strtotime("+{$bom->shelf_life_days} days", strtotime($productionDate)));
        }

        $shortageNotes = !empty($shortages)
            ? implode(', ', array_map(fn($s) => "{$s['name']} (Deficit: -{$s['deficit']} {$s['uom']})", $shortages))
            : null;

        $qcMetrics = is_array($payload['qc_metrics'] ?? null) ? $payload['qc_metrics'] : [];
        if (!empty($qcMetrics) && empty($qcMetrics['suggested_grade'])) {
            $qcMetrics['suggested'] = $this->suggestAutoGrade($qcMetrics);
        }

        $varianceSummary = [
            'material_usage_variance_cost' => round($totalMaterialVarianceCost, 2),
            'planned_yield_qty' => $plannedQty,
            'actual_good_qty' => $reportedActualQty,
            'yield_variance_qty' => round($reportedActualQty - $plannedQty, 4),
            'scrap_qty' => round($totalScrapQty, 4),
        ];

        return DB::transaction(function () use (
            $payload,
            $bom,
            $plannedQty,
            $reportedActualQty,
            $totalScrapQty,
            $scrapReasonNotes,
            $efficiencyPercent,
            $totalRawCost,
            $laborCost,
            $overheadCost,
            $byproductCreditTotal,
            $disposalCostTotal,
            $totalProductionCost,
            $netProductionCost,
            $headerUnitCost,
            $productionDate,
            $expiryDate,
            $requestedStatus,
            $allocationMethod,
            $qcHoldRequired,
            $qcMetrics,
            $varianceSummary,
            $proceedWithShortage,
            $shortageNotes,
            $preparedComponents,
            $normalizedOutputs,
            $performedBy,
            $uomMap
        ) {
            $yearMonth = date('Ymd');
            $seq = ProductionOrder::whereDate('created_at', date('Y-m-d'))->count() + 1;
            do {
                $productionNumber = sprintf('PRD-%s-%04d', $yearMonth, $seq);
                $batchLotNumber = sprintf('LOT-PRD-%s-%04d', $yearMonth, $seq);
                $seq++;
            } while (ProductionOrder::where('production_number', $productionNumber)->exists());

            $finishedItem = InventoryItem::where('id', $bom->finished_item_id)->lockForUpdate()->firstOrFail();

            $order = ProductionOrder::create([
                'production_number' => $productionNumber,
                'batch_lot_number' => $batchLotNumber,
                'finished_item_id' => $finishedItem->id,
                'bill_of_materials_id' => $bom->id,
                'sku' => $finishedItem->sku,
                'item_name' => $finishedItem->name,
                'uom' => $finishedItem->uom,
                'status' => $requestedStatus,
                'allocation_method' => $allocationMethod,
                'execution_mode' => strtoupper((string) ($payload['execution_mode'] ?? 'BACKFLUSH')),
                'kitchen_station' => $payload['kitchen_station'] ?? 'Central Commissary - Prep Kitchen',
                'work_center' => $payload['work_center'] ?? null,
                'destination_location_id' => $payload['destination_location_id'] ?? null,
                'subcontractor_vendor_id' => $payload['subcontractor_vendor_id'] ?? null,
                'planned_quantity' => $plannedQty,
                'actual_quantity' => $reportedActualQty,
                'scrap_quantity' => round($totalScrapQty, 4),
                'scrap_reason' => !empty($scrapReasonNotes) ? implode(', ', array_unique($scrapReasonNotes)) : ($payload['scrap_reason'] ?? null),
                'yield_efficiency_percent' => $efficiencyPercent,
                'total_raw_cost' => $totalRawCost,
                'labor_cost' => $laborCost,
                'overhead_cost' => $overheadCost,
                'byproduct_credit_total' => round($byproductCreditTotal, 2),
                'disposal_cost_total' => round($disposalCostTotal, 2),
                'total_production_cost' => $totalProductionCost,
                'net_production_cost' => $netProductionCost,
                'unit_production_cost' => $headerUnitCost,
                'production_date' => $productionDate,
                'expiry_date' => $expiryDate,
                'produced_by' => $payload['produced_by'] ?? $performedBy,
                'verified_by' => $payload['verified_by'] ?? null,
                'proceed_with_shortage' => $proceedWithShortage,
                'shortage_notes' => $shortageNotes,
                'quality_notes' => $payload['quality_notes'] ?? null,
                'qc_hold_required' => $qcHoldRequired,
                'qc_status' => $qcHoldRequired ? ($requestedStatus === 'QC_HOLD' ? 'PENDING' : 'PENDING') : ($requestedStatus === 'COMPLETED' ? 'PASSED' : 'NONE'),
                'qc_metrics' => $qcMetrics ?: null,
                'downtime_minutes' => (int) ($payload['downtime_minutes'] ?? 0),
                'downtime_reason' => $payload['downtime_reason'] ?? null,
                'variance_summary' => $varianceSummary,
            ]);

            foreach ($preparedComponents as $comp) {
                ProductionOrderItem::create([
                    'production_order_id' => $order->id,
                    'raw_item_id' => $comp['raw_item_id'],
                    'sku' => $comp['sku'],
                    'item_name' => $comp['item_name'],
                    'uom' => $comp['uom'],
                    'base_uom' => $comp['base_uom'],
                    'uom_conversion_factor' => $comp['uom_conversion_factor'],
                    'bom_standard_qty' => $comp['bom_standard_qty'],
                    'required_qty' => $comp['required_qty'],
                    'actual_consumed_qty' => $comp['actual_consumed_qty'],
                    'variance_qty' => $comp['variance_qty'],
                    'source_lot_number' => $comp['source_lot_number'],
                    'variant_sku' => $comp['variant_sku'],
                    'variant_name' => $comp['variant_name'],
                    'variant_group' => $comp['variant_group'],
                    'is_substitute' => $comp['is_substitute'],
                    'available_stock_before' => $comp['available_stock_before'],
                    'is_shortage' => $comp['is_shortage'],
                    'unit_cost' => $comp['unit_cost'],
                    'total_cost' => $comp['total_cost'],
                    'notes' => $comp['notes'],
                ]);
            }

            foreach ($normalizedOutputs as $idx => $out) {
                $suffix = match ($out['output_type']) {
                    'PRIMARY' => 'P',
                    'QUALITY_GRADE' => 'G' . ($idx + 1),
                    'CO_PRODUCT' => 'CP' . ($idx + 1),
                    'BY_PRODUCT' => 'BP' . ($idx + 1),
                    'SCRAP' => 'SCR' . ($idx + 1),
                    default => 'O' . ($idx + 1),
                };
                $producedLot = $out['output_type'] === 'SCRAP' ? null : "{$batchLotNumber}-{$suffix}";
                $outQcStatus = $out['output_type'] === 'SCRAP'
                    ? 'REJECTED'
                    : ($qcHoldRequired ? 'HOLD' : ($requestedStatus === 'COMPLETED' ? 'PASSED' : 'PENDING'));

                ProductionOrderOutput::create([
                    'work_order_output_id' => (string) Str::uuid(),
                    'work_order_id' => (string) $order->id,
                    'production_order_id' => $order->id,
                    'output_item_id' => $out['output_item_id'],
                    'sku' => $out['sku'],
                    'item_name' => $out['item_name'],
                    'output_type' => $out['output_type'],
                    'grade_label' => $out['grade_label'],
                    'expected_quantity' => $out['expected_quantity'],
                    'output_date' => $productionDate,
                    'output_quantity' => $out['output_quantity'],
                    'output_scrap_quantity' => $out['output_scrap_quantity'],
                    'base_uom_code' => $out['uom'],
                    'produced_lot_number' => $producedLot,
                    'destination_location_id' => $payload['destination_location_id'] ?? null,
                    'cost_allocation_pct' => $out['cost_allocation_pct'],
                    'salvage_unit_value' => $out['salvage_unit_value'],
                    'salvage_credit_total' => $out['salvage_credit_total'],
                    'disposal_cost' => $out['disposal_cost'],
                    'output_unit_cost' => $out['output_unit_cost'],
                    'allocated_total_cost' => $out['allocated_total_cost'],
                    'disposition' => $out['disposition'],
                    'scrap_reason_code' => $out['scrap_reason_code'],
                    'qc_status' => $outQcStatus,
                    'expiry_date' => $expiryDate,
                    'catch_weight_kg' => $out['catch_weight_kg'],
                    'work_order_output_created_by' => $performedBy,
                ]);
            }

            $touchedItemIds = [];
            if (in_array($requestedStatus, ['COMPLETED', 'QC_HOLD'], true)) {
                $branchCtx = app(CompanyBranchContext::class);
                $activeBranch = $branchCtx->getActiveBranch();
                $companyId = $activeBranch?->company_id !== null ? (int) $activeBranch->company_id : null;
                app(InventoryPolicyService::class)->assertOpenAccountingPeriod($companyId, $productionDate);
                $this->deductOrderComponentsFromStock($order->fresh('items.rawItem'), $performedBy);
            }
            if ($requestedStatus === 'COMPLETED') {
                $touchedItemIds = $this->postOrderOutputsToStock($order->fresh('outputs.outputItem'), $uomMap, $performedBy);
            }

            return [
                'has_shortage' => false,
                'order' => $order->fresh(['items.rawItem', 'outputs.outputItem', 'finishedItem', 'billOfMaterials']),
                'touched_item_ids' => $touchedItemIds,
            ];
        });
    }

    public function transitionBatch(int $id, array $payload, string $performedBy): array
    {
        $order = ProductionOrder::with(['items.rawItem', 'outputs.outputItem', 'finishedItem', 'billOfMaterials'])
            ->findOrFail($id);
        $action = strtoupper((string) ($payload['action'] ?? ''));
        $uomMap = UnitOfMeasure::where('uom_is_active', true)->get()->keyBy(fn($u) => strtoupper((string) $u->uom_code));

        return DB::transaction(function () use ($order, $action, $payload, $performedBy, $uomMap) {
            if ($action === 'START') {
                if ($order->status !== 'PLANNED') {
                    throw new InvalidArgumentException('Only PLANNED work orders can be started.');
                }
                $order->update(['status' => 'IN_PROGRESS']);
                return ['order' => $order->fresh(['items.rawItem', 'outputs.outputItem', 'finishedItem', 'billOfMaterials']), 'touched_item_ids' => []];
            }

            if ($action === 'COMPLETE') {
                if (!in_array($order->status, ['PLANNED', 'IN_PROGRESS'], true)) {
                    throw new InvalidArgumentException('Only PLANNED or IN_PROGRESS work orders can be completed.');
                }
                $holdQc = !empty($payload['qc_hold_required']) || $order->qc_hold_required;
                $newStatus = $holdQc ? 'QC_HOLD' : 'COMPLETED';

                $this->deductOrderComponentsFromStock($order, $performedBy);
                $touched = [];
                if ($newStatus === 'COMPLETED') {
                    $order->outputs()->where('qc_status', '!=', 'REJECTED')->update(['qc_status' => 'PASSED']);
                    $touched = $this->postOrderOutputsToStock($order->fresh('outputs.outputItem'), $uomMap, $performedBy);
                } else {
                    $order->outputs()->where('output_type', '!=', 'SCRAP')->update(['qc_status' => 'HOLD', 'disposition' => 'QC_HOLD']);
                }

                $order->update([
                    'status' => $newStatus,
                    'qc_hold_required' => $holdQc,
                    'qc_status' => $holdQc ? 'PENDING' : 'PASSED',
                ]);
                return ['order' => $order->fresh(['items.rawItem', 'outputs.outputItem', 'finishedItem', 'billOfMaterials']), 'touched_item_ids' => $touched];
            }

            if ($action === 'RELEASE_QC') {
                if ($order->status !== 'QC_HOLD') {
                    throw new InvalidArgumentException('Only QC_HOLD work orders can be released by Quality Control.');
                }

                $qcMetrics = is_array($payload['qc_metrics'] ?? null) ? $payload['qc_metrics'] : ($order->qc_metrics ?? []);
                if (!empty($qcMetrics)) {
                    $qcMetrics['suggested'] = $this->suggestAutoGrade($qcMetrics);
                }

                $order->outputs()->where('qc_status', 'HOLD')->update([
                    'qc_status' => 'PASSED',
                    'disposition' => 'INVENTORY',
                    'qc_metrics' => !empty($qcMetrics) ? $qcMetrics : null,
                ]);
                $touched = $this->postOrderOutputsToStock($order->fresh('outputs.outputItem'), $uomMap, $performedBy);

                $order->update([
                    'status' => 'COMPLETED',
                    'qc_status' => 'PASSED',
                    'qc_released_at' => now(),
                    'qc_released_by' => $payload['verified_by'] ?? $performedBy,
                    'verified_by' => $payload['verified_by'] ?? $order->verified_by,
                    'qc_metrics' => $qcMetrics ?: $order->qc_metrics,
                    'quality_notes' => $payload['quality_notes'] ?? $order->quality_notes,
                ]);

                return ['order' => $order->fresh(['items.rawItem', 'outputs.outputItem', 'finishedItem', 'billOfMaterials']), 'touched_item_ids' => $touched];
            }

            if ($action === 'REGRADE_OUTPUT') {
                if ($order->status !== 'COMPLETED') {
                    throw new InvalidArgumentException('Outputs can only be re-graded after a batch is COMPLETED.');
                }
                $sourceOutId = (string) ($payload['source_output_id'] ?? '');
                $sourceOut = ProductionOrderOutput::where('production_order_id', $order->id)
                    ->where('work_order_output_id', $sourceOutId)
                    ->firstOrFail();

                $regradeQty = (float) ($payload['regrade_quantity'] ?? 0);
                if ($regradeQty <= 0 || $regradeQty > (float) $sourceOut->output_quantity + 0.0001) {
                    throw new InvalidArgumentException('Re-grade quantity must be > 0 and <= current output quantity.');
                }

                $targetItemId = (int) ($payload['target_item_id'] ?: $sourceOut->output_item_id);
                $targetItem = InventoryItem::where('id', $targetItemId)->lockForUpdate()->firstOrFail();
                $sourceItem = $sourceOut->output_item_id
                    ? InventoryItem::where('id', $sourceOut->output_item_id)->lockForUpdate()->first()
                    : null;

                $newUnitCost = isset($payload['target_unit_cost']) && is_numeric($payload['target_unit_cost'])
                    ? (float) $payload['target_unit_cost']
                    : (float) $sourceOut->output_unit_cost;
                $newGradeLabel = trim((string) ($payload['target_grade_label'] ?? 'Grade B')) ?: 'Grade B';

                $branchCtx = app(CompanyBranchContext::class);
                $activeBranch = $branchCtx->getActiveBranch();
                $branchId = $activeBranch ? (int) $activeBranch->branch_id : null;
                $companyId = $activeBranch?->company_id !== null ? (int) $activeBranch->company_id : null;
                $branchStockSvc = app(BranchStockService::class);

                // Deduct from source output SKU if it was in stock
                $uomResSrc = $this->resolveUomFactor((string) $sourceOut->base_uom_code, (string) ($sourceItem?->uom ?? $sourceOut->base_uom_code), $uomMap);
                $srcBaseQty = round($regradeQty * $uomResSrc['factor'], 4);
                if ($sourceItem) {
                    $beforeSrc = (float) $sourceItem->current_stock;
                    $afterSrc = $beforeSrc - $srcBaseQty;
                    $sourceItem->current_stock = $afterSrc;
                    $sourceItem->save();
                    if ($branchId !== null) {
                        $branchStockSvc->adjustBranchOnHand($branchId, (int) $sourceItem->id, -$srcBaseQty, (float) $sourceOut->output_unit_cost, $companyId);
                    }
                    StockLedger::create([
                        'transaction_uuid' => (string) Str::uuid(),
                        'branch_id' => $branchId,
                        'sku' => $sourceItem->sku,
                        'inventory_item_id' => $sourceItem->id,
                        'item_name' => $sourceItem->name,
                        'transaction_type' => 'REGRADE_OUT',
                        'reference_type' => 'production_orders',
                        'reference_id' => $order->id,
                        'reference_no' => $order->production_number,
                        'before_quantity' => $beforeSrc,
                        'quantity_change' => -$srcBaseQty,
                        'after_quantity' => $afterSrc,
                        'unit_cost' => round((float) $sourceOut->output_unit_cost, 2),
                        'total_value' => round($regradeQty * (float) $sourceOut->output_unit_cost, 2),
                        'batch_lot_no' => $sourceOut->produced_lot_number,
                        'storage_location' => $sourceItem->storage_location ?? 'Finished Goods',
                        'performed_by' => $performedBy,
                        'notes' => "Re-graded {$regradeQty} {$sourceOut->base_uom_code} to {$newGradeLabel} ({$targetItem->sku})",
                    ]);
                }

                // Decrement source output quantity
                $remainingQty = round(max(0.0, (float) $sourceOut->output_quantity - $regradeQty), 4);
                $sourceOut->update([
                    'output_quantity' => $remainingQty,
                    'allocated_total_cost' => round($remainingQty * (float) $sourceOut->output_unit_cost, 2),
                    'work_order_output_updated_by' => $performedBy,
                ]);

                // Credit target output SKU + create child output lot record
                $newLot = ($sourceOut->produced_lot_number ?: $order->batch_lot_number) . '-RG';
                $regradedCostTotal = round($regradeQty * $newUnitCost, 2);
                ProductionOrderOutput::create([
                    'work_order_output_id' => (string) Str::uuid(),
                    'work_order_id' => (string) $order->id,
                    'production_order_id' => $order->id,
                    'output_item_id' => $targetItem->id,
                    'sku' => $targetItem->sku,
                    'item_name' => $targetItem->name,
                    'output_type' => 'QUALITY_GRADE',
                    'grade_label' => $newGradeLabel,
                    'expected_quantity' => $regradeQty,
                    'output_date' => date('Y-m-d'),
                    'output_quantity' => $regradeQty,
                    'output_scrap_quantity' => 0,
                    'base_uom_code' => $sourceOut->base_uom_code,
                    'produced_lot_number' => $newLot,
                    'destination_location_id' => $sourceOut->destination_location_id,
                    'cost_allocation_pct' => 0,
                    'salvage_unit_value' => 0,
                    'salvage_credit_total' => 0,
                    'disposal_cost' => 0,
                    'output_unit_cost' => $newUnitCost,
                    'allocated_total_cost' => $regradedCostTotal,
                    'disposition' => 'INVENTORY',
                    'qc_status' => 'PASSED',
                    'expiry_date' => $sourceOut->expiry_date,
                    'regraded_from_output_id' => $sourceOut->work_order_output_id,
                    'work_order_output_created_by' => $performedBy,
                ]);

                $uomResTgt = $this->resolveUomFactor((string) $sourceOut->base_uom_code, (string) ($targetItem->uom ?? $sourceOut->base_uom_code), $uomMap);
                $tgtBaseQty = round($regradeQty * $uomResTgt['factor'], 4);
                $beforeTgt = (float) $targetItem->current_stock;
                $afterTgt = $beforeTgt + $tgtBaseQty;
                $targetItem->current_stock = $afterTgt;
                if ($newUnitCost > 0) {
                    $targetItem->cost_price = round($newUnitCost, 2);
                }
                $targetItem->save();
                if ($branchId !== null) {
                    $branchStockSvc->adjustBranchOnHand($branchId, (int) $targetItem->id, +$tgtBaseQty, $newUnitCost, $companyId);
                }
                StockLedger::create([
                    'transaction_uuid' => (string) Str::uuid(),
                    'branch_id' => $branchId,
                    'sku' => $targetItem->sku,
                    'inventory_item_id' => $targetItem->id,
                    'item_name' => $targetItem->name,
                    'transaction_type' => 'REGRADE_IN',
                    'reference_type' => 'production_orders',
                    'reference_id' => $order->id,
                    'reference_no' => $order->production_number,
                    'before_quantity' => $beforeTgt,
                    'quantity_change' => +$tgtBaseQty,
                    'after_quantity' => $afterTgt,
                    'unit_cost' => round($newUnitCost, 2),
                    'total_value' => $regradedCostTotal,
                    'batch_lot_no' => $newLot,
                    'expiry_date' => $sourceOut->expiry_date,
                    'storage_location' => $targetItem->storage_location ?? 'Finished Goods',
                    'performed_by' => $performedBy,
                    'notes' => "Re-graded into {$newGradeLabel} from {$sourceOut->produced_lot_number}",
                ]);

                $touched = array_values(array_unique(array_filter([$sourceItem?->id, $targetItem->id])));
                return ['order' => $order->fresh(['items.rawItem', 'outputs.outputItem', 'finishedItem', 'billOfMaterials']), 'touched_item_ids' => $touched];
            }

            if ($action === 'CANCEL') {
                if ($order->status === 'CANCELLED') {
                    throw new InvalidArgumentException('Batch is already cancelled.');
                }
                $touched = [];
                $branchCtx = app(CompanyBranchContext::class);
                $activeBranch = $branchCtx->getActiveBranch();
                $branchId = $activeBranch ? (int) $activeBranch->branch_id : null;
                $companyId = $activeBranch?->company_id !== null ? (int) $activeBranch->company_id : null;
                $branchStockSvc = app(BranchStockService::class);

                if (in_array($order->status, ['COMPLETED', 'QC_HOLD'], true)) {
                    foreach ($order->items as $comp) {
                        $rawItem = InventoryItem::where('id', $comp->raw_item_id)->lockForUpdate()->first();
                        if (!$rawItem) continue;
                        $factor = (float) ($comp->uom_conversion_factor ?: 1.0);
                        $returnBaseQty = round((float) $comp->actual_consumed_qty * $factor, 4);
                        $before = (float) $rawItem->current_stock;
                        $after = $before + $returnBaseQty;
                        $rawItem->current_stock = $after;
                        $rawItem->save();
                        if ($branchId !== null) {
                            $branchStockSvc->adjustBranchOnHand($branchId, (int) $rawItem->id, +$returnBaseQty, (float) $comp->unit_cost, $companyId);
                        }
                        StockLedger::create([
                            'transaction_uuid' => (string) Str::uuid(),
                            'branch_id' => $branchId,
                            'sku' => $rawItem->sku,
                            'inventory_item_id' => $rawItem->id,
                            'item_name' => $rawItem->name,
                            'transaction_type' => 'PRODUCTION_CANCEL_RETURN',
                            'reference_type' => 'production_orders',
                            'reference_id' => $order->id,
                            'reference_no' => $order->production_number,
                            'before_quantity' => $before,
                            'quantity_change' => +$returnBaseQty,
                            'after_quantity' => $after,
                            'unit_cost' => round((float) $comp->unit_cost, 2),
                            'total_value' => (float) $comp->total_cost,
                            'batch_lot_no' => $comp->source_lot_number ?: $order->batch_lot_number,
                            'performed_by' => $performedBy,
                            'notes' => "Reversed raw consumption for cancelled batch {$order->production_number}",
                        ]);
                    }
                }

                if ($order->status === 'COMPLETED') {
                    foreach ($order->outputs as $out) {
                        if ($out->output_type === 'SCRAP' || !in_array($out->disposition, ['INVENTORY', 'RECYCLE'], true) || (float) $out->output_quantity <= 0) {
                            continue;
                        }
                        $outItem = $out->output_item_id ? InventoryItem::where('id', $out->output_item_id)->lockForUpdate()->first() : null;
                        if (!$outItem) continue;
                        $uomRes = $this->resolveUomFactor((string) $out->base_uom_code, (string) ($outItem->uom ?? $out->base_uom_code), $uomMap);
                        $revBaseQty = round((float) $out->output_quantity * $uomRes['factor'], 4);
                        $before = (float) $outItem->current_stock;
                        $after = $before - $revBaseQty;
                        $outItem->current_stock = $after;
                        $outItem->save();
                        if ($branchId !== null) {
                            $branchStockSvc->adjustBranchOnHand($branchId, (int) $outItem->id, -$revBaseQty, (float) $out->output_unit_cost, $companyId);
                        }
                        StockLedger::create([
                            'transaction_uuid' => (string) Str::uuid(),
                            'branch_id' => $branchId,
                            'sku' => $outItem->sku,
                            'inventory_item_id' => $outItem->id,
                            'item_name' => $outItem->name,
                            'transaction_type' => 'PRODUCTION_CANCEL_REVERSAL',
                            'reference_type' => 'production_orders',
                            'reference_id' => $order->id,
                            'reference_no' => $order->production_number,
                            'before_quantity' => $before,
                            'quantity_change' => -$revBaseQty,
                            'after_quantity' => $after,
                            'unit_cost' => round((float) $out->output_unit_cost, 2),
                            'total_value' => (float) $out->allocated_total_cost,
                            'batch_lot_no' => $out->produced_lot_number ?: $order->batch_lot_number,
                            'performed_by' => $performedBy,
                            'notes' => "Reversed produced output for cancelled batch {$order->production_number}",
                        ]);
                        $touched[] = (int) $outItem->id;
                    }
                }

                $order->update(['status' => 'CANCELLED']);
                return ['order' => $order->fresh(['items.rawItem', 'outputs.outputItem', 'finishedItem', 'billOfMaterials']), 'touched_item_ids' => array_values(array_unique($touched))];
            }

            throw new InvalidArgumentException("Unsupported transition action: {$action}");
        });
    }

    public function traceLot(string $lotQuery): array
    {
        $q = trim($lotQuery);
        if ($q === '') {
            return ['query' => '', 'orders' => [], 'ledger' => []];
        }

        $orderIdsFromHeader = ProductionOrder::where('batch_lot_number', 'like', "%{$q}%")
            ->orWhere('production_number', 'like', "%{$q}%")
            ->pluck('id')->all();
        $orderIdsFromComps = ProductionOrderItem::where('source_lot_number', 'like', "%{$q}%")
            ->pluck('production_order_id')->all();
        $orderIdsFromOutputs = ProductionOrderOutput::where('produced_lot_number', 'like', "%{$q}%")
            ->pluck('production_order_id')->all();

        $allOrderIds = array_values(array_unique(array_filter(array_merge($orderIdsFromHeader, $orderIdsFromComps, $orderIdsFromOutputs))));

        $orders = !empty($allOrderIds)
            ? ProductionOrder::with(['items', 'outputs', 'finishedItem'])->whereIn('id', $allOrderIds)->orderByDesc('id')->get()
            : collect();

        $ledger = StockLedger::where('batch_lot_no', 'like', "%{$q}%")
            ->orWhere('reference_no', 'like', "%{$q}%")
            ->orderByDesc('id')
            ->take(50)
            ->get();

        return [
            'query' => $q,
            'orders' => $orders,
            'ledger' => $ledger,
        ];
    }

    public function buildAnalytics(Collection $orders): array
    {
        $gradeTotals = [
            'PRIMARY' => 0.0,
            'QUALITY_GRADE' => 0.0,
            'CO_PRODUCT' => 0.0,
            'BY_PRODUCT' => 0.0,
            'SCRAP' => 0.0,
        ];
        $gradeValuation = [];
        $totalPlanned = 0.0;
        $totalActual = 0.0;
        $totalDowntimeMins = 0;
        $completedCount = 0;
        $qcHoldCount = 0;

        foreach ($orders as $order) {
            if ($order->status === 'CANCELLED') continue;
            if ($order->status === 'QC_HOLD') $qcHoldCount++;
            if ($order->status === 'COMPLETED') $completedCount++;

            $totalPlanned += (float) $order->planned_quantity;
            $totalActual += (float) $order->actual_quantity;
            $totalDowntimeMins += (int) ($order->downtime_minutes ?? 0);

            foreach ($order->outputs ?? [] as $out) {
                $t = (string) ($out->output_type ?? 'PRIMARY');
                $qty = (float) ($out->output_quantity ?? 0);
                if (isset($gradeTotals[$t])) {
                    $gradeTotals[$t] += $qty;
                }
                if ($t !== 'SCRAP' && $qty > 0) {
                    $key = $out->sku . '|' . ($out->grade_label ?: $t);
                    if (!isset($gradeValuation[$key])) {
                        $gradeValuation[$key] = [
                            'sku' => $out->sku,
                            'item_name' => $out->item_name,
                            'output_type' => $t,
                            'grade_label' => $out->grade_label ?: $t,
                            'total_qty' => 0.0,
                            'total_cost' => 0.0,
                            'uom' => $out->base_uom_code,
                        ];
                    }
                    $gradeValuation[$key]['total_qty'] += $qty;
                    $gradeValuation[$key]['total_cost'] += (float) ($out->allocated_total_cost ?? 0);
                }
            }
        }

        $totalMass = array_sum($gradeTotals);
        $distribution = [];
        foreach ($gradeTotals as $type => $qty) {
            $distribution[$type] = [
                'qty' => round($qty, 2),
                'pct' => $totalMass > 0 ? round(($qty / $totalMass) * 100, 1) : 0.0,
            ];
        }

        $costByGrade = array_values(array_map(function ($row) {
            $row['avg_unit_cost'] = $row['total_qty'] > 0 ? round($row['total_cost'] / $row['total_qty'], 4) : 0.0;
            $row['total_qty'] = round($row['total_qty'], 2);
            $row['total_cost'] = round($row['total_cost'], 2);
            return $row;
        }, $gradeValuation));

        // OEE Estimate across tracked runs: assume 480 planned runtime mins per active order when downtime logged
        $activeOrdersCount = max(1, $orders->where('status', '!=', 'CANCELLED')->count());
        $plannedMinutes = $activeOrdersCount * 480;
        $availability = $plannedMinutes > 0 ? max(0.0, min(1.0, ($plannedMinutes - $totalDowntimeMins) / $plannedMinutes)) : 1.0;
        $performance = $totalPlanned > 0 ? max(0.0, min(1.0, ($totalActual + $gradeTotals['SCRAP']) / $totalPlanned)) : 1.0;
        $totalProducedWithScrap = $totalActual + $gradeTotals['SCRAP'];
        $quality = $totalProducedWithScrap > 0 ? max(0.0, min(1.0, $totalActual / $totalProducedWithScrap)) : 1.0;
        $oeePct = round($availability * $performance * $quality * 100, 1);

        return [
            'completed_count' => $completedCount,
            'qc_hold_count' => $qcHoldCount,
            'grade_distribution' => $distribution,
            'cost_by_grade' => $costByGrade,
            'total_downtime_minutes' => $totalDowntimeMins,
            'oee' => [
                'availability_pct' => round($availability * 100, 1),
                'performance_pct' => round($performance * 100, 1),
                'quality_pct' => round($quality * 100, 1),
                'oee_pct' => $oeePct,
            ],
        ];
    }

    private function buildDefaultOutputsFromBom(BillOfMaterials $bom, float $plannedQty, float $actualQty, float $scale): array
    {
        $outputs = [
            [
                'output_type' => 'PRIMARY',
                'output_item_id' => $bom->finished_item_id,
                'expected_quantity' => $plannedQty,
                'output_quantity' => $actualQty,
                'uom' => $bom->uom ?? $bom->finishedItem?->uom ?? 'PCS',
                'cost_allocation_pct' => 100.0,
                'disposition' => 'INVENTORY',
            ],
        ];

        $otherPct = 0.0;
        foreach ($bom->outputs ?? [] as $bomOut) {
            if ($bomOut->output_type === 'CO_PRODUCT') {
                $otherPct += (float) $bomOut->cost_allocation_pct;
            }
            $outputs[] = [
                'output_type' => $bomOut->output_type,
                'output_item_id' => $bomOut->output_item_id,
                'expected_quantity' => round((float) $bomOut->expected_quantity * $scale, 4),
                'output_quantity' => round((float) $bomOut->expected_quantity * $scale, 4),
                'uom' => $bomOut->uom,
                'cost_allocation_pct' => (float) $bomOut->cost_allocation_pct,
                'disposition' => 'INVENTORY',
            ];
        }
        $outputs[0]['cost_allocation_pct'] = max(0.0, 100.0 - min(100.0, $otherPct));

        return $outputs;
    }

    private function allocateCostsAcrossOutputs(array $outputs, float $netCost, string $method): array
    {
        $allocatableIdx = [];
        $gradeIdx = [];
        foreach ($outputs as $i => $row) {
            if (in_array($row['output_type'], ['PRIMARY', 'QUALITY_GRADE', 'CO_PRODUCT'], true) && $row['output_quantity'] > 0) {
                $allocatableIdx[] = $i;
                if (in_array($row['output_type'], ['PRIMARY', 'QUALITY_GRADE'], true)) {
                    $gradeIdx[] = $i;
                }
            }
        }

        if (empty($allocatableIdx)) {
            return $outputs;
        }

        if ($method === 'FIXED_PCT') {
            $explicitSum = 0.0;
            foreach ($allocatableIdx as $i) {
                $explicitSum += max(0.0, (float) $outputs[$i]['cost_allocation_pct']);
            }
            if ($explicitSum > 100.05) {
                throw new InvalidArgumentException("Total Fixed % cost allocation ({$explicitSum}%) cannot exceed 100%.");
            }
            // If user entered percentages that don't sum to 100 (e.g. primary 0% on newly added grades), normalize safely or distribute remainder to index 0
            $norm = $explicitSum > 0 ? $explicitSum : 100.0;
            foreach ($allocatableIdx as $pos => $i) {
                $pct = $explicitSum > 0
                    ? ($outputs[$i]['cost_allocation_pct'] / $norm) * 100.0
                    : ($pos === 0 ? 100.0 : 0.0);
                $outputs[$i]['cost_allocation_pct'] = round($pct, 2);
                $allocated = round($netCost * ($pct / 100.0), 2);
                $outputs[$i]['allocated_total_cost'] = $allocated;
                $outputs[$i]['output_unit_cost'] = $outputs[$i]['output_quantity'] > 0 ? round($allocated / $outputs[$i]['output_quantity'], 4) : 0.0;
            }
        } elseif ($method === 'WEIGHT') {
            $totalWeight = 0.0;
            foreach ($allocatableIdx as $i) {
                $totalWeight += (float) ($outputs[$i]['catch_weight_kg'] ?: $outputs[$i]['output_quantity']);
            }
            foreach ($allocatableIdx as $i) {
                $w = (float) ($outputs[$i]['catch_weight_kg'] ?: $outputs[$i]['output_quantity']);
                $pct = $totalWeight > 0 ? ($w / $totalWeight) * 100.0 : 0.0;
                $outputs[$i]['cost_allocation_pct'] = round($pct, 2);
                $allocated = round($netCost * ($pct / 100.0), 2);
                $outputs[$i]['allocated_total_cost'] = $allocated;
                $outputs[$i]['output_unit_cost'] = $outputs[$i]['output_quantity'] > 0 ? round($allocated / $outputs[$i]['output_quantity'], 4) : 0.0;
            }
        } elseif ($method === 'NRV') {
            $totalNrv = 0.0;
            foreach ($allocatableIdx as $i) {
                $totalNrv += $outputs[$i]['output_quantity'] * max(0.01, (float) $outputs[$i]['selling_price']);
            }
            foreach ($allocatableIdx as $i) {
                $nrv = $outputs[$i]['output_quantity'] * max(0.01, (float) $outputs[$i]['selling_price']);
                $pct = $totalNrv > 0 ? ($nrv / $totalNrv) * 100.0 : 0.0;
                $outputs[$i]['cost_allocation_pct'] = round($pct, 2);
                $allocated = round($netCost * ($pct / 100.0), 2);
                $outputs[$i]['allocated_total_cost'] = $allocated;
                $outputs[$i]['output_unit_cost'] = $outputs[$i]['output_quantity'] > 0 ? round($allocated / $outputs[$i]['output_quantity'], 4) : 0.0;
            }
        } else {
            // SHARED_GRADE: equal per-unit cost across Primary + Quality Grades (subtracting any explicit Co-Product % first)
            $coProdPct = 0.0;
            foreach ($allocatableIdx as $i) {
                if ($outputs[$i]['output_type'] === 'CO_PRODUCT') {
                    $coProdPct += max(0.0, (float) $outputs[$i]['cost_allocation_pct']);
                }
            }
            $coProdPct = min(100.0, $coProdPct);
            $gradePoolCost = $netCost * ((100.0 - $coProdPct) / 100.0);
            $gradeQtySum = 0.0;
            foreach ($gradeIdx as $i) {
                $gradeQtySum += $outputs[$i]['output_quantity'];
            }
            $sharedUnitCost = $gradeQtySum > 0 ? ($gradePoolCost / $gradeQtySum) : 0.0;
            foreach ($allocatableIdx as $i) {
                if ($outputs[$i]['output_type'] === 'CO_PRODUCT') {
                    $pct = max(0.0, (float) $outputs[$i]['cost_allocation_pct']);
                    $allocated = round($netCost * ($pct / 100.0), 2);
                    $outputs[$i]['allocated_total_cost'] = $allocated;
                    $outputs[$i]['output_unit_cost'] = $outputs[$i]['output_quantity'] > 0 ? round($allocated / $outputs[$i]['output_quantity'], 4) : 0.0;
                } else {
                    $allocated = round($outputs[$i]['output_quantity'] * $sharedUnitCost, 2);
                    $outputs[$i]['allocated_total_cost'] = $allocated;
                    $outputs[$i]['cost_allocation_pct'] = $netCost > 0 ? round(($allocated / $netCost) * 100.0, 2) : 0.0;
                    $outputs[$i]['output_unit_cost'] = round($sharedUnitCost, 4);
                }
            }
        }

        // Fill zero-cost placeholders on By-Products and Scrap
        foreach ($outputs as $i => $row) {
            if (!isset($row['allocated_total_cost'])) {
                $outputs[$i]['allocated_total_cost'] = 0.0;
                $outputs[$i]['output_unit_cost'] = $row['output_type'] === 'BY_PRODUCT' ? round((float) $row['salvage_unit_value'], 4) : 0.0;
            }
        }

        return $outputs;
    }

    private function deductOrderComponentsFromStock(ProductionOrder $order, string $performedBy): void
    {
        $branchCtx = app(CompanyBranchContext::class);
        $activeBranch = $branchCtx->getActiveBranch();
        $branchId = $activeBranch ? (int) $activeBranch->branch_id : null;
        $companyId = $activeBranch?->company_id !== null ? (int) $activeBranch->company_id : null;
        $branchStockSvc = app(BranchStockService::class);

        foreach ($order->items as $comp) {
            $rawItem = InventoryItem::where('id', $comp->raw_item_id)->lockForUpdate()->first();
            if (!$rawItem) continue;

            $factor = (float) ($comp->uom_conversion_factor ?: 1.0);
            $consumedBaseQty = round((float) $comp->actual_consumed_qty * $factor, 4);

            $before = (float) $rawItem->current_stock;
            $after = $before - $consumedBaseQty;
            $rawItem->current_stock = $after;
            $rawItem->save();

            if ($branchId !== null) {
                $branchStockSvc->adjustBranchOnHand($branchId, (int) $rawItem->id, -$consumedBaseQty, (float) $comp->unit_cost, $companyId);
            }

            $variantNote = $comp->variant_sku ? " | Variant: {$comp->variant_name} ({$comp->variant_sku})" : '';
            $subNote = $comp->is_substitute ? ' | Substitute Material' : '';
            StockLedger::create([
                'transaction_uuid' => (string) Str::uuid(),
                'branch_id' => $branchId,
                'sku' => $comp->variant_sku ?: $rawItem->sku,
                'inventory_item_id' => $rawItem->id,
                'item_name' => $comp->variant_name ? "{$rawItem->name} ({$comp->variant_name})" : $rawItem->name,
                'transaction_type' => 'PRODUCTION_OUT',
                'reference_type' => 'production_orders',
                'reference_id' => $order->id,
                'reference_no' => $order->production_number,
                'before_quantity' => $before,
                'quantity_change' => -$consumedBaseQty,
                'after_quantity' => $after,
                'unit_cost' => round((float) $comp->unit_cost, 2),
                'total_value' => (float) $comp->total_cost,
                'batch_lot_no' => $comp->source_lot_number ?: $order->batch_lot_number,
                'storage_location' => $rawItem->storage_location ?? 'Prep Kitchen',
                'performed_by' => $performedBy,
                'notes' => "Consumed {$comp->actual_consumed_qty} {$comp->uom} in Batch #{$order->production_number}{$variantNote}{$subNote}",
            ]);
        }
    }

    private function postOrderOutputsToStock(ProductionOrder $order, Collection $uomMap, string $performedBy): array
    {
        $branchCtx = app(CompanyBranchContext::class);
        $activeBranch = $branchCtx->getActiveBranch();
        $branchId = $activeBranch ? (int) $activeBranch->branch_id : null;
        $companyId = $activeBranch?->company_id !== null ? (int) $activeBranch->company_id : null;
        $branchStockSvc = app(BranchStockService::class);
        $touchedIds = [];

        foreach ($order->outputs as $out) {
            if ($out->output_type === 'SCRAP' || !in_array($out->disposition, ['INVENTORY', 'RECYCLE'], true) || (float) $out->output_quantity <= 0) {
                continue;
            }
            $outItem = $out->output_item_id ? InventoryItem::where('id', $out->output_item_id)->lockForUpdate()->first() : null;
            if (!$outItem) continue;

            $uomRes = $this->resolveUomFactor((string) $out->base_uom_code, (string) ($outItem->uom ?? $out->base_uom_code), $uomMap);
            $outBaseQty = round((float) $out->output_quantity * $uomRes['factor'], 4);
            $unitCostInBase = $uomRes['factor'] > 0 ? ((float) $out->output_unit_cost / $uomRes['factor']) : (float) $out->output_unit_cost;

            $before = (float) $outItem->current_stock;
            $after = $before + $outBaseQty;
            $outItem->current_stock = $after;
            if ($unitCostInBase > 0 && in_array($out->output_type, ['PRIMARY', 'QUALITY_GRADE', 'CO_PRODUCT'], true)) {
                $outItem->cost_price = round($unitCostInBase, 2);
            }
            $outItem->save();
            $touchedIds[] = (int) $outItem->id;

            if ($branchId !== null) {
                $branchStockSvc->adjustBranchOnHand($branchId, (int) $outItem->id, +$outBaseQty, $unitCostInBase, $companyId);
            }

            $gradeNote = $out->grade_label ? " | Grade: {$out->grade_label}" : '';
            StockLedger::create([
                'transaction_uuid' => (string) Str::uuid(),
                'branch_id' => $branchId,
                'sku' => $outItem->sku,
                'inventory_item_id' => $outItem->id,
                'item_name' => $outItem->name,
                'transaction_type' => 'PRODUCTION_IN',
                'reference_type' => 'production_orders',
                'reference_id' => $order->id,
                'reference_no' => $order->production_number,
                'before_quantity' => $before,
                'quantity_change' => +$outBaseQty,
                'after_quantity' => $after,
                'unit_cost' => round($unitCostInBase, 2),
                'total_value' => (float) $out->allocated_total_cost,
                'batch_lot_no' => $out->produced_lot_number ?: $order->batch_lot_number,
                'expiry_date' => $out->expiry_date ?: $order->expiry_date,
                'storage_location' => $outItem->storage_location ?? 'Main Storage / Finished Goods',
                'performed_by' => $performedBy,
                'notes' => "{$out->output_type} yield ({$out->output_quantity} {$out->base_uom_code}) from Batch #{$order->production_number}{$gradeNote}",
            ]);
        }

        return array_values(array_unique($touchedIds));
    }
}

