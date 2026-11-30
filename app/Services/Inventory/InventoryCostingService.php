<?php

declare(strict_types=1);

namespace App\Services\Inventory;

use App\Models\Accounting\ChartOfAccount;
use App\Models\Accounting\GlJournalHeader;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\StockCostLayer;
use App\Models\Inventory\StockCostLayerConsumption;
use App\Models\Inventory\StockLedger;
use App\Services\Accounting\AccountingPostingService;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class InventoryCostingService
{
    public function __construct(
        protected InventoryPolicyService $policyService,
        protected AccountingPostingService $postingService
    ) {
    }

    /**
     * Record an inbound stock cost layer, automatically settling any prior
     * negative-stock deficit layers and posting cost-variance revaluations.
     */
    public function recordInboundLayer(array $params): array
    {
        /** @var InventoryItem $item */
        $item = $params['item'];
        $qty = round(max(0.0, (float) ($params['qty'] ?? 0)), 4);
        $actualUnitCost = round(max(0.0, (float) ($params['unit_cost'] ?? $item->cost_price ?? 0)), 4);
        $companyId = isset($params['company_id']) ? (int) $params['company_id'] : null;
        $branchId = isset($params['branch_id']) ? (int) $params['branch_id'] : null;
        $warehouseId = isset($params['warehouse_id']) ? (string) $params['warehouse_id'] : null;
        $locationId = isset($params['location_id']) ? (string) $params['location_id'] : null;
        $sourceDocType = (string) ($params['source_doc_type'] ?? 'GOODS_RECEIPT');
        $sourceDocId = (string) ($params['source_doc_id'] ?? Str::uuid());
        $sourceDocNo = (string) ($params['source_doc_no'] ?? 'GRN-MANUAL');
        $lotNumber = $params['lot_number'] ?? null;
        $receivedAt = $params['received_at'] ?? now();
        $performedBy = (string) ($params['performed_by'] ?? 'System');
        $valuationMethod = strtoupper((string) ($params['valuation_method'] ?? 'WEIGHTED_AVERAGE'));

        if ($qty <= 0) {
            return [
                'layer' => null,
                'settled_deficit_qty' => 0.0,
                'revaluation_variance' => 0.0,
                'revaluation_journal' => null,
            ];
        }

        return DB::transaction(function () use (
            $item, $qty, $actualUnitCost, $companyId, $branchId, $warehouseId,
            $locationId, $sourceDocType, $sourceDocId, $sourceDocNo, $lotNumber,
            $receivedAt, $performedBy, $valuationMethod
        ) {
            $remainingInbound = $qty;
            $totalSettledDeficit = 0.0;
            $totalRevaluationVariance = 0.0;

            $deficitLayers = StockCostLayer::query()
                ->where('inventory_item_id', $item->id)
                ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId))
                ->where('is_negative_deficit', true)
                ->where('is_closed', false)
                ->orderBy('received_at')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            foreach ($deficitLayers as $defLayer) {
                if ($remainingInbound <= 0.0001) {
                    break;
                }
                $openDeficit = abs((float) $defLayer->remaining_qty);
                if ($openDeficit <= 0.0001) {
                    $defLayer->update(['remaining_qty' => 0, 'is_closed' => true]);
                    continue;
                }

                $settleQty = round(min($remainingInbound, $openDeficit), 4);
                $newDefRemaining = round($openDeficit - $settleQty, 4);
                $defLayer->remaining_qty = $newDefRemaining > 0.0001 ? -$newDefRemaining : 0.0;
                $defLayer->is_closed = $newDefRemaining <= 0.0001;
                $defLayer->notes = trim(($defLayer->notes ? $defLayer->notes . ' | ' : '') . "Settled {$settleQty} via {$sourceDocNo}");
                $defLayer->save();

                $variance = round(($actualUnitCost - (float) $defLayer->unit_cost) * $settleQty, 2);
                $totalSettledDeficit += $settleQty;
                $totalRevaluationVariance += $variance;
                $remainingInbound = round($remainingInbound - $settleQty, 4);

                if (abs($variance) >= 0.01) {
                    $currentBalance = (float) ($item->fresh()->current_stock ?? $item->current_stock);
                    StockLedger::create([
                        'transaction_uuid' => (string) Str::uuid(),
                        'branch_id' => $branchId,
                        'sku' => $item->sku,
                        'inventory_item_id' => $item->id,
                        'item_name' => $item->name,
                        'transaction_type' => 'NEGATIVE_STOCK_REVALUATION',
                        'reference_type' => $sourceDocType,
                        'reference_id' => is_numeric($sourceDocId) ? (int) $sourceDocId : null,
                        'reference_no' => $sourceDocNo,
                        'before_quantity' => $currentBalance,
                        'quantity_change' => 0.0,
                        'after_quantity' => $currentBalance,
                        'unit_cost' => round($actualUnitCost, 2),
                        'total_value' => $variance,
                        'batch_lot_no' => $lotNumber,
                        'storage_location' => $item->storage_location ?? 'Main Storage',
                        'performed_by' => $performedBy,
                        'notes' => sprintf(
                            'Negative stock cost variance true-up for %s units settled by %s (Fallback ₱%.2f vs Actual ₱%.2f)',
                            $settleQty,
                            $sourceDocNo,
                            (float) $defLayer->unit_cost,
                            $actualUnitCost
                        ),
                    ]);
                }
            }

            $layer = StockCostLayer::create([
                'company_id' => $companyId,
                'branch_id' => $branchId,
                'warehouse_id' => $warehouseId,
                'location_id' => $locationId,
                'inventory_item_id' => $item->id,
                'sku' => $item->sku,
                'valuation_method' => $valuationMethod,
                'source_doc_type' => $sourceDocType,
                'source_doc_id' => $sourceDocId,
                'source_doc_no' => $sourceDocNo,
                'lot_number' => $lotNumber,
                'received_at' => $receivedAt,
                'initial_qty' => $qty,
                'remaining_qty' => $remainingInbound,
                'unit_cost' => $actualUnitCost,
                'total_initial_value' => round($qty * $actualUnitCost, 2),
                'is_negative_deficit' => false,
                'is_closed' => $remainingInbound <= 0.0001,
                'notes' => $totalSettledDeficit > 0
                    ? "Settled {$totalSettledDeficit} unit(s) of prior negative stock deficit."
                    : null,
            ]);

            $revalJournal = null;
            if (abs($totalRevaluationVariance) >= 0.01 && $companyId !== null) {
                $revalJournal = $this->tryPostRevaluationJournal(
                    $companyId,
                    $branchId,
                    $sourceDocType,
                    $sourceDocId,
                    $sourceDocNo,
                    round($totalRevaluationVariance, 2),
                    $item,
                    $performedBy
                );
            }

            return [
                'layer' => $layer,
                'settled_deficit_qty' => round($totalSettledDeficit, 4),
                'revaluation_variance' => round($totalRevaluationVariance, 2),
                'revaluation_journal' => $revalJournal,
            ];
        });
    }

    /**
     * Consume inventory layers via FIFO or Weighted Average, creating a negative-deficit
     * cost layer when negative stock is permitted by InventoryPolicyService.
     */
    public function consumeLayers(array $params): array
    {
        /** @var InventoryItem $item */
        $item = $params['item'];
        $qty = round(max(0.0, (float) ($params['qty'] ?? 0)), 4);
        $companyId = isset($params['company_id']) ? (int) $params['company_id'] : null;
        $branchId = isset($params['branch_id']) ? (int) $params['branch_id'] : null;
        $warehouseId = isset($params['warehouse_id']) ? (string) $params['warehouse_id'] : null;
        $locationId = isset($params['location_id']) ? (string) $params['location_id'] : null;
        $docType = (string) ($params['consuming_doc_type'] ?? 'STOCK_OUT');
        $docId = (string) ($params['consuming_doc_id'] ?? Str::uuid());
        $docNo = (string) ($params['consuming_doc_no'] ?? 'OUT-MANUAL');
        $lotNumber = $params['lot_number'] ?? null;

        if ($qty <= 0) {
            return ['total_cost' => 0.0, 'effective_unit_cost' => 0.0, 'consumptions' => [], 'deficit_layer' => null];
        }

        $policy = $this->policyService->resolvePolicy(
            $companyId,
            $warehouseId,
            $locationId,
            (string) ($item->category ?? '')
        );
        $valuationMethod = strtoupper((string) ($params['valuation_method'] ?? $policy['default_valuation_method']));
        $allowNegative = array_key_exists('allow_negative', $params)
            ? (bool) $params['allow_negative']
            : (bool) $policy['allow_negative_stock'];
        $fallbackUnitCost = round((float) ($params['fallback_unit_cost'] ?? $item->cost_price ?? 0), 4);

        return DB::transaction(function () use (
            $item, $qty, $companyId, $branchId, $warehouseId, $locationId,
            $docType, $docId, $docNo, $lotNumber, $valuationMethod, $allowNegative, $fallbackUnitCost
        ) {
            $openLayers = StockCostLayer::query()
                ->where('inventory_item_id', $item->id)
                ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId))
                ->where('is_negative_deficit', false)
                ->where('is_closed', false)
                ->where('remaining_qty', '>', 0)
                ->orderBy('received_at')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $remainingNeed = $qty;
            $totalCost = 0.0;
            $consumptions = [];

            // Compute weighted average across currently open positive layers when not FIFO
            $wavgCost = $fallbackUnitCost;
            if ($valuationMethod !== 'FIFO' && $openLayers->isNotEmpty()) {
                $sumQty = (float) $openLayers->sum('remaining_qty');
                $sumVal = $openLayers->sum(fn (StockCostLayer $l) => (float) $l->remaining_qty * (float) $l->unit_cost);
                if ($sumQty > 0.0001) {
                    $wavgCost = round($sumVal / $sumQty, 4);
                }
            }

            foreach ($openLayers as $layer) {
                if ($remainingNeed <= 0.0001) {
                    break;
                }
                $avail = (float) $layer->remaining_qty;
                $take = round(min($remainingNeed, $avail), 4);
                $layerUnitCost = $valuationMethod === 'FIFO' ? (float) $layer->unit_cost : $wavgCost;
                $lineCost = round($take * $layerUnitCost, 2);

                $newRem = round($avail - $take, 4);
                $layer->remaining_qty = $newRem;
                $layer->is_closed = $newRem <= 0.0001;
                $layer->save();

                $consumptions[] = StockCostLayerConsumption::create([
                    'cost_layer_id' => $layer->id,
                    'inventory_item_id' => $item->id,
                    'consuming_doc_type' => $docType,
                    'consuming_doc_id' => $docId,
                    'consuming_doc_no' => $docNo,
                    'consumed_qty' => $take,
                    'unit_cost' => $layerUnitCost,
                    'total_cost' => $lineCost,
                    'is_reversed' => false,
                ]);

                $totalCost += $lineCost;
                $remainingNeed = round($remainingNeed - $take, 4);
            }

            $deficitLayer = null;
            if ($remainingNeed > 0.0001) {
                if (!$allowNegative) {
                    throw new DomainException("Insufficient cost layer stock for SKU [{$item->sku}]: shortfall of {$remainingNeed}.");
                }

                $defCostTotal = round($remainingNeed * $fallbackUnitCost, 2);
                $deficitLayer = StockCostLayer::create([
                    'company_id' => $companyId,
                    'branch_id' => $branchId,
                    'warehouse_id' => $warehouseId,
                    'location_id' => $locationId,
                    'inventory_item_id' => $item->id,
                    'sku' => $item->sku,
                    'valuation_method' => $valuationMethod,
                    'source_doc_type' => $docType,
                    'source_doc_id' => $docId,
                    'source_doc_no' => $docNo,
                    'lot_number' => $lotNumber,
                    'received_at' => now(),
                    'initial_qty' => -$remainingNeed,
                    'remaining_qty' => -$remainingNeed,
                    'unit_cost' => $fallbackUnitCost,
                    'total_initial_value' => -$defCostTotal,
                    'is_negative_deficit' => true,
                    'is_closed' => false,
                    'notes' => "Open negative stock deficit layer from {$docNo}",
                ]);

                $consumptions[] = StockCostLayerConsumption::create([
                    'cost_layer_id' => $deficitLayer->id,
                    'inventory_item_id' => $item->id,
                    'consuming_doc_type' => $docType,
                    'consuming_doc_id' => $docId,
                    'consuming_doc_no' => $docNo,
                    'consumed_qty' => $remainingNeed,
                    'unit_cost' => $fallbackUnitCost,
                    'total_cost' => $defCostTotal,
                    'is_reversed' => false,
                ]);

                $totalCost += $defCostTotal;
            }

            return [
                'total_cost' => round($totalCost, 2),
                'effective_unit_cost' => $qty > 0 ? round($totalCost / $qty, 4) : 0.0,
                'consumptions' => $consumptions,
                'deficit_layer' => $deficitLayer,
            ];
        });
    }

    /**
     * Restore exact FIFO/WAVG layer quantities consumed by a document, OR close unconsumed
     * inbound layers created by an inbound document during a REV-* reversal.
     */
    public function reverseDocumentLayers(string $docType, string|int $docId, string $reversalDocNo): array
    {
        $docIdStr = (string) $docId;
        $restoredQty = 0.0;
        $restoredValue = 0.0;
        $closedInboundQty = 0.0;
        $closedInboundValue = 0.0;

        // 1. Restore any outbound consumptions
        $consumptions = StockCostLayerConsumption::query()
            ->where('consuming_doc_type', $docType)
            ->where('consuming_doc_id', $docIdStr)
            ->where('is_reversed', false)
            ->lockForUpdate()
            ->get();

        foreach ($consumptions as $c) {
            $layer = StockCostLayer::where('id', $c->cost_layer_id)->lockForUpdate()->first();
            if ($layer) {
                if ($layer->is_negative_deficit) {
                    $newRem = round((float) $layer->remaining_qty + (float) $c->consumed_qty, 4);
                    $layer->remaining_qty = min(0.0, $newRem);
                    $layer->is_closed = abs((float) $layer->remaining_qty) <= 0.0001;
                } else {
                    $layer->remaining_qty = round((float) $layer->remaining_qty + (float) $c->consumed_qty, 4);
                    $layer->is_closed = false;
                }
                $layer->save();
            }

            $c->update([
                'is_reversed' => true,
                'reversal_doc_no' => $reversalDocNo,
            ]);

            $restoredQty += (float) $c->consumed_qty;
            $restoredValue += (float) $c->total_cost;
        }

        // 2. Close inbound layers created by this document (must not already be consumed)
        $inboundLayers = StockCostLayer::query()
            ->where('source_doc_type', $docType)
            ->where('source_doc_id', $docIdStr)
            ->where('is_negative_deficit', false)
            ->lockForUpdate()
            ->get();

        foreach ($inboundLayers as $inLayer) {
            $rem = (float) $inLayer->remaining_qty;
            $init = (float) $inLayer->initial_qty;
            if ($rem < $init - 0.0001) {
                throw new DomainException(
                    "Cannot reverse inbound layer [{$inLayer->source_doc_no}] for SKU [{$inLayer->sku}]: " .
                    round($init - $rem, 4) . ' units have already been consumed downstream.'
                );
            }
            $closedInboundQty += $rem;
            $closedInboundValue += round($rem * (float) $inLayer->unit_cost, 2);
            $inLayer->update([
                'remaining_qty' => 0,
                'is_closed' => true,
                'notes' => trim(($inLayer->notes ? $inLayer->notes . ' | ' : '') . "Reversed via {$reversalDocNo}"),
            ]);
        }

        return [
            'restored_qty' => round($restoredQty, 4),
            'restored_value' => round($restoredValue, 2),
            'closed_inbound_qty' => round($closedInboundQty, 4),
            'closed_inbound_value' => round($closedInboundValue, 2),
        ];
    }

    private function tryPostRevaluationJournal(
        int $companyId,
        ?int $branchId,
        string $sourceDocType,
        string $sourceDocId,
        string $sourceDocNo,
        float $variance,
        InventoryItem $item,
        string $performedBy
    ): ?GlJournalHeader {
        $policy = $this->policyService->resolvePolicy($companyId, null, null, (string) ($item->category ?? ''));
        if ($policy['gl_posting_mode'] === 'DISABLED') {
            return null;
        }

        $companyStr = (string) $companyId;
        $hasAccounts = ChartOfAccount::where('company_id', $companyStr)
            ->whereIn('system_role', ['INVENTORY_ASSET', 'COGS'])
            ->where('is_active', true)
            ->count() >= 2;

        if (!$hasAccounts) {
            return null;
        }

        $absAmt = round(abs($variance), 2);
        // Positive variance: actual purchase cost exceeded fallback COGS -> Dr COGS / Cr Inventory Asset
        // Negative variance: actual purchase cost was below fallback COGS -> Dr Inventory Asset / Cr COGS
        $lines = $variance > 0
            ? [
                ['system_role' => 'COGS', 'debit' => $absAmt, 'credit' => 0, 'description' => "Negative stock COGS true-up ({$item->sku})"],
                ['system_role' => 'INVENTORY_ASSET', 'debit' => 0, 'credit' => $absAmt, 'description' => "Inventory asset true-up ({$item->sku})"],
            ]
            : [
                ['system_role' => 'INVENTORY_ASSET', 'debit' => $absAmt, 'credit' => 0, 'description' => "Inventory asset true-up ({$item->sku})"],
                ['system_role' => 'COGS', 'debit' => 0, 'credit' => $absAmt, 'description' => "Negative stock COGS true-up ({$item->sku})"],
            ];

        $targetStatus = $policy['gl_posting_mode'] === 'AUTO_POST' ? 'POSTED' : 'DRAFT';

        return $this->postingService->saveDraftOrPostJournal([
            'company_id' => $companyStr,
            'branch_id' => $branchId !== null ? (string) $branchId : '1',
            'journal_date' => now()->toDateString(),
            'journal_type' => 'SYSTEM_INVENTORY',
            'source_module' => 'INVENTORY',
            'source_document_type' => $sourceDocType,
            'source_document_id' => $sourceDocId,
            'source_document_number' => $sourceDocNo,
            'description' => "Auto-revaluation for negative stock settlement via {$sourceDocNo} ({$item->sku})",
            'acted_by' => $performedBy,
        ], $lines, $targetStatus);
    }
}

