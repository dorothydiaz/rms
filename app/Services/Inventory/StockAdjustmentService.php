<?php

declare(strict_types=1);

namespace App\Services\Inventory;

use App\Models\Accounting\ChartOfAccount;
use App\Models\Inventory\BranchStockBalance;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\StockAdjustment;
use App\Models\Inventory\StockAdjustmentLine;
use App\Models\Inventory\StockAdjustmentReason;
use App\Models\Inventory\StockCostLayer;
use App\Models\Inventory\StockLedger;
use App\Models\Inventory\Warehouse;
use App\Models\Inventory\WarehouseLocation;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class StockAdjustmentService
{
    public const DEFAULT_REASONS = [
        ['code' => 'DAMAGED', 'name' => 'Damaged / Spoiled Stock', 'direction' => 'DECREASE', 'role' => 'GAIN_LOSS_DISPOSAL', 'notes' => true],
        ['code' => 'STOLEN', 'name' => 'Theft / Pilferage', 'direction' => 'DECREASE', 'role' => 'GAIN_LOSS_DISPOSAL', 'notes' => true],
        ['code' => 'EXPIRED', 'name' => 'Expired Stock Write-Off', 'direction' => 'DECREASE', 'role' => 'GAIN_LOSS_DISPOSAL', 'notes' => true],
        ['code' => 'COUNT_VARIANCE', 'name' => 'Physical Cycle Count Variance', 'direction' => 'BOTH', 'role' => 'PURCHASE_PRICE_VARIANCE', 'notes' => false],
        ['code' => 'SCRAP', 'name' => 'Production / Handling Scrap', 'direction' => 'DECREASE', 'role' => 'GAIN_LOSS_DISPOSAL', 'notes' => false],
        ['code' => 'SHRINKAGE', 'name' => 'Unexplained Shrinkage / Evaporation', 'direction' => 'DECREASE', 'role' => 'GAIN_LOSS_DISPOSAL', 'notes' => false],
        ['code' => 'FOUND_STOCK', 'name' => 'Found / Unrecorded Excess Stock', 'direction' => 'INCREASE', 'role' => 'PURCHASE_PRICE_VARIANCE', 'notes' => true],
    ];

    public function __construct(
        protected InventoryPolicyService $policyService,
        protected InventoryCostingService $costingService,
        protected InventoryDocumentEngine $documentEngine,
        protected BranchStockService $branchStockService,
        protected ItemLifecycleService $lifecycleService
    ) {
    }

    /**
     * Ensure standard GL-mapped Adjustment Reason Codes exist for the company.
     */
    public function ensureDefaultReasonCodes(?int $companyId): Collection
    {
        $existing = StockAdjustmentReason::query()
            ->when($companyId !== null, fn ($q) => $q->where('company_id', $companyId), fn ($q) => $q->whereNull('company_id'))
            ->get()
            ->keyBy(fn (StockAdjustmentReason $r) => strtoupper((string) $r->reason_code));

        $coaByRole = [];
        $fallbackExpense = null;
        if ($companyId !== null) {
            $coaByRole = ChartOfAccount::query()
                ->where('company_id', (string) $companyId)
                ->where('is_active', true)
                ->whereIn('system_role', ['GAIN_LOSS_DISPOSAL', 'PURCHASE_PRICE_VARIANCE', 'COGS'])
                ->get()
                ->keyBy(fn (ChartOfAccount $a) => strtoupper((string) $a->system_role));

            $fallbackExpense = ChartOfAccount::query()
                ->where('company_id', (string) $companyId)
                ->where('is_active', true)
                ->whereIn('account_type', ['EXPENSE', 'COGS'])
                ->orderBy('account_code')
                ->first();
        }

        foreach (self::DEFAULT_REASONS as $def) {
            if ($existing->has($def['code'])) {
                $row = $existing->get($def['code']);
                if (empty($row->gl_account_id) && $companyId !== null) {
                    $acc = $coaByRole[$def['role']] ?? $coaByRole['GAIN_LOSS_DISPOSAL'] ?? $fallbackExpense;
                    if ($acc) {
                        $row->update([
                            'gl_account_id' => $acc->account_id,
                            'gl_account_code' => $acc->account_code,
                            'gl_account_name' => $acc->account_name,
                        ]);
                    }
                }
                continue;
            }

            $acc = $coaByRole[$def['role']] ?? $coaByRole['GAIN_LOSS_DISPOSAL'] ?? $fallbackExpense;
            StockAdjustmentReason::create([
                'company_id' => $companyId,
                'reason_code' => $def['code'],
                'reason_name' => $def['name'],
                'direction_mode' => $def['direction'],
                'gl_account_id' => $acc?->account_id,
                'gl_account_code' => $acc?->account_code,
                'gl_account_name' => $acc?->account_name,
                'requires_notes' => $def['notes'],
                'is_system' => true,
                'is_active' => true,
            ]);
        }

        return StockAdjustmentReason::query()
            ->when($companyId !== null, fn ($q) => $q->where('company_id', $companyId), fn ($q) => $q->whereNull('company_id'))
            ->orderByDesc('is_system')
            ->orderBy('reason_code')
            ->get();
    }

    public function listAdjustmentGlAccounts(?int $companyId): array
    {
        if ($companyId === null) {
            return [];
        }

        return ChartOfAccount::query()
            ->where('company_id', (string) $companyId)
            ->where('is_active', true)
            ->whereIn('account_type', ['EXPENSE', 'COGS', 'REVENUE', 'EQUITY'])
            ->orderBy('account_code')
            ->get()
            ->map(fn (ChartOfAccount $a) => [
                'account_id' => $a->account_id,
                'account_code' => $a->account_code,
                'account_name' => $a->account_name,
                'account_type' => $a->account_type,
                'system_role' => $a->system_role,
            ])
            ->values()
            ->all();
    }

    public function saveReasonCode(array $payload, ?int $companyId): StockAdjustmentReason
    {
        $code = strtoupper(trim((string) ($payload['reason_code'] ?? '')));
        if ($code === '') {
            throw new DomainException('Reason code is required.');
        }

        $direction = strtoupper(trim((string) ($payload['direction_mode'] ?? 'BOTH')));
        if (!in_array($direction, ['INCREASE', 'DECREASE', 'BOTH'], true)) {
            $direction = 'BOTH';
        }

        $account = null;
        if (!empty($payload['gl_account_id']) && $companyId !== null) {
            $account = ChartOfAccount::where('company_id', (string) $companyId)
                ->where('account_id', (string) $payload['gl_account_id'])
                ->where('is_active', true)
                ->first();
        }

        $reason = !empty($payload['id'])
            ? StockAdjustmentReason::findOrFail((int) $payload['id'])
            : StockAdjustmentReason::where('company_id', $companyId)->where('reason_code', $code)->first();

        $attrs = [
            'company_id' => $companyId,
            'reason_code' => $code,
            'reason_name' => trim((string) ($payload['reason_name'] ?? $code)),
            'direction_mode' => $direction,
            'gl_account_id' => $account?->account_id,
            'gl_account_code' => $account?->account_code,
            'gl_account_name' => $account?->account_name,
            'requires_notes' => (bool) ($payload['requires_notes'] ?? false),
            'is_active' => array_key_exists('is_active', $payload) ? (bool) $payload['is_active'] : true,
        ];

        if ($reason) {
            $reason->update($attrs);
            return $reason->fresh();
        }

        $attrs['is_system'] = false;
        return StockAdjustmentReason::create($attrs);
    }

    /**
     * Assert neither targeted bins nor warehouse bins are currently frozen for an active Cycle Count.
     */
    public function assertLocationsNotFrozen(?string $warehouseId, array $locationIds = []): void
    {
        $cleanIds = array_values(array_unique(array_filter(array_map('strval', $locationIds))));

        $query = WarehouseLocation::query()->where('is_count_frozen', true);
        if (!empty($cleanIds)) {
            $query->whereIn('location_id', $cleanIds);
        } elseif (!empty($warehouseId)) {
            $query->where('warehouse_id', $warehouseId);
        } else {
            return;
        }

        $frozen = $query->first();
        if ($frozen) {
            throw new DomainException(
                "Inventory Frozen: Bin [{$frozen->location_code}] is currently locked for Cycle Count audit #{$frozen->frozen_by_cycle_count_id}. Complete or cancel the physical count first."
            );
        }
    }

    public function saveDraft(array $payload, ?int $companyId, ?int $branchId, string $actor): StockAdjustment
    {
        return DB::transaction(function () use ($payload, $companyId, $branchId, $actor) {
            $adj = null;
            if (!empty($payload['id'])) {
                $adj = StockAdjustment::lockForUpdate()->findOrFail((int) $payload['id']);
                if (!in_array(strtoupper((string) $adj->status), ['DRAFT', 'REJECTED'], true)) {
                    throw new DomainException("Adjustment [{$adj->adjustment_number}] is {$adj->status} and cannot be modified.");
                }
            }

            $warehouse = null;
            if (!empty($payload['warehouse_id'])) {
                $warehouse = Warehouse::where('warehouse_id', (string) $payload['warehouse_id'])->first();
                if (!$warehouse) {
                    throw new DomainException("Warehouse [{$payload['warehouse_id']}] does not exist.");
                }
            }

            $effCompanyId = $warehouse && $warehouse->company_id !== null ? (int) $warehouse->company_id : $companyId;
            $effBranchId = $warehouse && $warehouse->branch_id !== null ? (int) $warehouse->branch_id : $branchId;

            $reasons = $this->ensureDefaultReasonCodes($effCompanyId);
            $reason = null;
            if (!empty($payload['reason_id'])) {
                $reason = $reasons->firstWhere('id', (int) $payload['reason_id']);
            } elseif (!empty($payload['reason_code'])) {
                $reason = $reasons->firstWhere('reason_code', strtoupper(trim((string) $payload['reason_code'])));
            }

            if (!$reason || !$reason->is_active) {
                throw new DomainException('A valid active Adjustment Reason Code is required.');
            }

            $notes = trim((string) ($payload['notes'] ?? ''));
            if ($reason->requires_notes && $notes === '') {
                throw new DomainException("Reason [{$reason->reason_code}] requires explanatory notes before saving.");
            }

            $rawLines = $payload['lines'] ?? [];
            if (empty($rawLines) || !is_array($rawLines)) {
                throw new DomainException('Stock Adjustment requires at least one item line.');
            }

            $preparedLines = [];
            $totalAbsValue = 0.0;
            $netValueImpact = 0.0;

            foreach ($rawLines as $idx => $line) {
                $lineNo = $idx + 1;
                $item = !empty($line['inventory_item_id'])
                    ? InventoryItem::find((int) $line['inventory_item_id'])
                    : (!empty($line['sku']) ? InventoryItem::whereRaw('LOWER(sku) = ?', [strtolower(trim((string) $line['sku']))])->first() : null);

                if (!$item) {
                    throw new DomainException("Line #{$lineNo}: Item could not be matched in Item Master.");
                }

                $lifecycle = strtoupper((string) ($item->lifecycle_status ?? 'ACTIVE'));
                if ($lifecycle === 'OBSOLETE') {
                    throw new DomainException("Line #{$lineNo}: SKU [{$item->sku}] is OBSOLETE and cannot be adjusted.");
                }
                if (strtoupper((string) ($item->inventory_class ?? 'RAW_MATERIAL')) === 'SERVICE') {
                    throw new DomainException("Line #{$lineNo}: SKU [{$item->sku}] is Non-Stock/Service and cannot be adjusted.");
                }

                $delta = round((float) ($line['qty_delta'] ?? 0), 4);
                if (abs($delta) <= 0.0001) {
                    throw new DomainException("Line #{$lineNo}: Quantity delta cannot be zero.");
                }
                if ($reason->direction_mode === 'INCREASE' && $delta < 0) {
                    throw new DomainException("Line #{$lineNo}: Reason [{$reason->reason_code}] permits positive (INCREASE) quantities only.");
                }
                if ($reason->direction_mode === 'DECREASE' && $delta > 0) {
                    throw new DomainException("Line #{$lineNo}: Reason [{$reason->reason_code}] permits negative (DECREASE) quantities only.");
                }

                $loc = null;
                if (!empty($line['location_id'])) {
                    $loc = WarehouseLocation::where('location_id', (string) $line['location_id'])->first();
                } elseif (!empty($line['location_code']) && $warehouse) {
                    $loc = WarehouseLocation::where('warehouse_id', $warehouse->warehouse_id)
                        ->whereRaw('LOWER(location_code) = ?', [strtolower(trim((string) $line['location_code']))])
                        ->first();
                }

                $unitCost = array_key_exists('unit_cost', $line) && $line['unit_cost'] !== '' && $line['unit_cost'] !== null
                    ? round(max(0.0, (float) $line['unit_cost']), 4)
                    : round((float) $item->cost_price, 4);

                $lineValue = round(abs($delta) * $unitCost, 2);
                $signedValue = round($delta * $unitCost, 2);

                $systemSnap = array_key_exists('system_qty_snapshot', $line) && $line['system_qty_snapshot'] !== null
                    ? (float) $line['system_qty_snapshot']
                    : (float) $item->current_stock;

                $preparedLines[] = [
                    'inventory_item_id' => $item->id,
                    'sku' => $item->sku,
                    'item_name' => $item->name,
                    'location_id' => $loc?->location_id ?? ($line['location_id'] ?? null),
                    'location_code' => $loc?->location_code ?? ($line['location_code'] ?? null),
                    'batch_lot_no' => !empty($line['batch_lot_no']) ? trim((string) $line['batch_lot_no']) : null,
                    'uom' => strtoupper(trim((string) ($line['uom'] ?? $item->uom ?? 'PCS'))),
                    'system_qty_snapshot' => $systemSnap,
                    'qty_delta' => $delta,
                    'unit_cost' => $unitCost,
                    'total_value' => $lineValue,
                    'line_reason_note' => !empty($line['line_reason_note']) ? trim((string) $line['line_reason_note']) : null,
                ];

                $totalAbsValue = round($totalAbsValue + $lineValue, 2);
                $netValueImpact = round($netValueImpact + $signedValue, 2);
            }

            $policy = $this->policyService->resolvePolicy($effCompanyId, $warehouse?->warehouse_id);
            $threshold = (float) ($policy['adjustment_approval_threshold'] ?? 5000.00);
            $requiresApproval = $totalAbsValue > $threshold;

            $offsetAccountId = $reason->gl_account_id;
            $offsetAccountCode = $reason->gl_account_code;
            $offsetAccountName = $reason->gl_account_name;
            if (!empty($payload['offset_gl_account_id']) && $effCompanyId !== null) {
                $override = ChartOfAccount::where('company_id', (string) $effCompanyId)
                    ->where('account_id', (string) $payload['offset_gl_account_id'])
                    ->where('is_active', true)
                    ->first();
                if ($override) {
                    $offsetAccountId = $override->account_id;
                    $offsetAccountCode = $override->account_code;
                    $offsetAccountName = $override->account_name;
                }
            }

            $attrs = [
                'company_id' => $effCompanyId,
                'branch_id' => $effBranchId,
                'warehouse_id' => $warehouse?->warehouse_id,
                'warehouse_name' => $warehouse?->warehouse_name ?? 'Default Warehouse',
                'adjustment_date' => !empty($payload['adjustment_date']) ? (string) $payload['adjustment_date'] : now()->toDateString(),
                'reason_id' => $reason->id,
                'reason_code' => $reason->reason_code,
                'reason_name' => $reason->reason_name,
                'offset_gl_account_id' => $offsetAccountId,
                'offset_gl_account_code' => $offsetAccountCode,
                'offset_gl_account_name' => $offsetAccountName,
                'source_cycle_count_id' => $payload['source_cycle_count_id'] ?? null,
                'status' => 'DRAFT',
                'requires_approval' => $requiresApproval,
                'approval_threshold_snapshot' => $threshold,
                'total_lines' => count($preparedLines),
                'total_abs_value' => $totalAbsValue,
                'net_value_impact' => $netValueImpact,
                'rejected_reason' => null,
                'notes' => $notes !== '' ? $notes : null,
            ];

            if ($adj) {
                $adj->update($attrs);
                $adj->lines()->delete();
            } else {
                $attrs['adjustment_uuid'] = (string) Str::uuid();
                $attrs['adjustment_number'] = 'DRAFT-ADJ-' . strtoupper(Str::random(6));
                $attrs['created_by'] = $actor;
                $adj = StockAdjustment::create($attrs);
            }

            foreach ($preparedLines as $l) {
                $l['stock_adjustment_id'] = $adj->id;
                StockAdjustmentLine::create($l);
            }

            return $adj->fresh(['lines']);
        });
    }

    public function submitForApproval(int $id, string $actor): StockAdjustment
    {
        return DB::transaction(function () use ($id, $actor) {
            $adj = StockAdjustment::lockForUpdate()->findOrFail($id);
            if (!in_array(strtoupper((string) $adj->status), ['DRAFT', 'REJECTED'], true)) {
                throw new DomainException("Only DRAFT or REJECTED adjustments can be submitted for approval.");
            }
            $adj->update([
                'status' => 'PENDING_APPROVAL',
                'submitted_by' => $actor,
                'submitted_at' => now(),
                'rejected_reason' => null,
            ]);
            return $adj->fresh(['lines']);
        });
    }

    public function approve(int $id, string $actor): StockAdjustment
    {
        return DB::transaction(function () use ($id, $actor) {
            $adj = StockAdjustment::lockForUpdate()->findOrFail($id);
            if (strtoupper((string) $adj->status) !== 'PENDING_APPROVAL') {
                throw new DomainException("Only PENDING_APPROVAL adjustments can be approved.");
            }
            $gov = app(InventoryGovernanceService::class);
            $gov->assertSegregationOfDuties(
                $adj->company_id !== null ? (int) $adj->company_id : null,
                'Stock Adjustment',
                (string) $adj->adjustment_number,
                $adj->created_by,
                $actor
            );
            $gov->assertBranchWarehouseAccess(
                auth()->user(),
                $adj->company_id !== null ? (int) $adj->company_id : null,
                $adj->branch_id !== null ? (int) $adj->branch_id : null,
                $adj->warehouse_id,
                'approve'
            );
            $adj->update([
                'status' => 'APPROVED',
                'approved_by' => $actor,
                'approved_at' => now(),
            ]);
            return $adj->fresh(['lines']);
        });
    }

    public function reject(int $id, string $reason, string $actor): StockAdjustment
    {
        return DB::transaction(function () use ($id, $actor, $reason) {
            $adj = StockAdjustment::lockForUpdate()->findOrFail($id);
            if (strtoupper((string) $adj->status) !== 'PENDING_APPROVAL') {
                throw new DomainException("Only PENDING_APPROVAL adjustments can be rejected.");
            }
            $adj->update([
                'status' => 'REJECTED',
                'rejected_reason' => trim($reason) ?: "Rejected by {$actor}",
            ]);
            return $adj->fresh(['lines']);
        });
    }

    public function postAdjustment(
        int $id,
        string $actor,
        bool $bypassFreezeCheck = false,
        bool $bypassApprovalGate = false
    ): array {
        return DB::transaction(function () use ($id, $actor, $bypassFreezeCheck, $bypassApprovalGate) {
            $adj = StockAdjustment::with('lines')->lockForUpdate()->findOrFail($id);
            $status = strtoupper((string) $adj->status);

            if (in_array($status, ['POSTED', 'REVERSED', 'CANCELLED'], true)) {
                throw new DomainException("Adjustment [{$adj->adjustment_number}] is already {$status}.");
            }

            if ($adj->lines->isEmpty()) {
                throw new DomainException("Adjustment [{$adj->adjustment_number}] has no lines.");
            }

            if (!$bypassApprovalGate && $adj->requires_approval && $status !== 'APPROVED') {
                throw new DomainException(
                    sprintf(
                        'Approval Required: Adjustment value ₱%s exceeds policy threshold ₱%s. Submit for Manager/Finance Approval before posting.',
                        number_format((float) $adj->total_abs_value, 2),
                        number_format((float) $adj->approval_threshold_snapshot, 2)
                    )
                );
            }

            $adjDate = $adj->adjustment_date ? $adj->adjustment_date->toDateString() : now()->toDateString();
            $gov = app(InventoryGovernanceService::class);
            $gov->assertBranchWarehouseAccess(
                auth()->user(),
                $adj->company_id !== null ? (int) $adj->company_id : null,
                $adj->branch_id !== null ? (int) $adj->branch_id : null,
                $adj->warehouse_id,
                'post_adjustment'
            );
            if (!$bypassApprovalGate && $adj->requires_approval) {
                $gov->assertSegregationOfDuties(
                    $adj->company_id !== null ? (int) $adj->company_id : null,
                    'Stock Adjustment',
                    (string) $adj->adjustment_number,
                    $adj->created_by,
                    $actor
                );
            }
            $this->policyService->assertOpenAccountingPeriod($adj->company_id, $adjDate);

            if (!$bypassFreezeCheck) {
                $locIds = $adj->lines->pluck('location_id')->filter()->values()->all();
                $this->assertLocationsNotFrozen($adj->warehouse_id, $locIds);
            }

            $permanentNo = $this->generateNextPermanentNumber($adjDate);
            $warehouse = $adj->warehouse_id ? Warehouse::where('warehouse_id', $adj->warehouse_id)->first() : null;
            $effBranchId = $warehouse && $warehouse->branch_id !== null
                ? (int) $warehouse->branch_id
                : ($adj->branch_id !== null ? (int) $adj->branch_id : null);

            $journalLines = [];
            $now = now();
            $totalAbsVal = 0.0;
            $netValImpact = 0.0;

            foreach ($adj->lines as $line) {
                $item = InventoryItem::lockForUpdate()->find($line->inventory_item_id);
                if (!$item) {
                    throw new DomainException("Item [{$line->sku}] no longer exists.");
                }
                $this->lifecycleService->assertOperationAllowed($item, 'MOVEMENT');

                $delta = round((float) $line->qty_delta, 4);
                $unitCost = round((float) $line->unit_cost, 4);
                $glAndVal = $this->lifecycleService->resolveEffectiveGlAccounts($item, $adj->company_id);
                $valuationMethod = $glAndVal['valuation_method'] ?? 'WEIGHTED_AVERAGE';

                $before = (float) $item->current_stock;
                $after = round($before + $delta, 4);
                $lineMonetaryValue = round(abs($delta) * $unitCost, 2);

                if ($delta < 0) {
                    $absQty = abs($delta);
                    $availQty = $before;
                    if ($effBranchId !== null) {
                        $bBal = BranchStockBalance::where('branch_id', $effBranchId)
                            ->where('inventory_item_id', $item->id)
                            ->first();
                        if ($bBal) {
                            $availQty = (float) $bBal->on_hand_qty;
                        }
                    }

                    $deductionCheck = $this->policyService->assertStockDeductionAllowed($item, $availQty, $absQty, [
                        'company_id' => $adj->company_id,
                        'warehouse_id' => $adj->warehouse_id,
                        'location_id' => $line->location_id,
                        'lot_number' => $line->batch_lot_no,
                    ]);

                    $hasLayers = StockCostLayer::query()
                        ->where('inventory_item_id', $item->id)
                        ->when($effBranchId !== null, fn ($q) => $q->where('branch_id', $effBranchId))
                        ->where('is_negative_deficit', false)
                        ->where('is_closed', false)
                        ->where('remaining_qty', '>', 0)
                        ->exists();

                    if ($hasLayers) {
                        $consumed = $this->costingService->consumeLayers([
                            'item' => $item,
                            'qty' => $absQty,
                            'company_id' => $adj->company_id,
                            'branch_id' => $effBranchId,
                            'warehouse_id' => $adj->warehouse_id,
                            'location_id' => $line->location_id,
                            'consuming_doc_type' => 'STOCK_ADJUSTMENT',
                            'consuming_doc_id' => (string) $adj->id,
                            'consuming_doc_no' => $permanentNo,
                            'lot_number' => $line->batch_lot_no,
                            'valuation_method' => $valuationMethod,
                            'allow_negative' => (bool) ($deductionCheck['policy']['allow_negative_stock'] ?? false),
                            'fallback_unit_cost' => $unitCost ?: ($deductionCheck['fallback_unit_cost'] ?? 0),
                        ]);
                        if ((float) $consumed['total_cost'] > 0) {
                            $lineMonetaryValue = round((float) $consumed['total_cost'], 2);
                            $unitCost = (float) ($consumed['effective_unit_cost'] ?: $unitCost);
                        }
                    }
                } else {
                    $this->costingService->recordInboundLayer([
                        'item' => $item,
                        'qty' => $delta,
                        'unit_cost' => $unitCost,
                        'company_id' => $adj->company_id,
                        'branch_id' => $effBranchId,
                        'warehouse_id' => $adj->warehouse_id,
                        'location_id' => $line->location_id,
                        'source_doc_type' => 'STOCK_ADJUSTMENT',
                        'source_doc_id' => (string) $adj->id,
                        'source_doc_no' => $permanentNo,
                        'lot_number' => $line->batch_lot_no,
                        'received_at' => $adjDate,
                        'performed_by' => $actor,
                        'valuation_method' => $valuationMethod,
                    ]);
                }

                $item->current_stock = $after;
                $item->save();

                if ($effBranchId !== null) {
                    $this->branchStockService->adjustBranchOnHand($effBranchId, (int) $item->id, $delta, $unitCost, $adj->company_id);
                }

                StockLedger::create([
                    'transaction_uuid' => (string) Str::uuid(),
                    'branch_id' => $effBranchId,
                    'sku' => $item->sku,
                    'inventory_item_id' => $item->id,
                    'item_name' => $item->name,
                    'transaction_type' => $delta > 0 ? 'ADJUSTMENT_IN' : 'ADJUSTMENT_OUT',
                    'reference_type' => 'STOCK_ADJUSTMENT',
                    'reference_id' => $adj->id,
                    'reference_no' => $permanentNo,
                    'before_quantity' => $before,
                    'quantity_change' => $delta,
                    'after_quantity' => $after,
                    'unit_cost' => round($unitCost, 2),
                    'total_value' => $lineMonetaryValue,
                    'batch_lot_no' => $line->batch_lot_no,
                    'storage_location' => $line->location_code ?: ($adj->warehouse_name ?: 'Main Storage'),
                    'performed_by' => $actor,
                    'notes' => "[{$adj->reason_code}] {$adj->reason_name}" . ($line->line_reason_note ? " — {$line->line_reason_note}" : ''),
                    'created_at' => $now,
                ]);

                $totalAbsVal = round($totalAbsVal + $lineMonetaryValue, 2);
                $netValImpact = round($netValImpact + ($delta < 0 ? -$lineMonetaryValue : $lineMonetaryValue), 2);

                $assetAcctId = $glAndVal['inventory_asset'] ?? null;
                $reasonAcctId = $adj->offset_gl_account_id;
                if ($adj->company_id !== null && $assetAcctId && $reasonAcctId && $lineMonetaryValue > 0) {
                    $bStr = (string) ($effBranchId ?? $adj->branch_id ?? '1');
                    if ($delta < 0) {
                        $journalLines[] = [
                            'account_id' => $reasonAcctId,
                            'branch_id' => $bStr,
                            'description' => "{$adj->reason_name}: {$item->sku} ({$permanentNo})",
                            'debit' => $lineMonetaryValue,
                            'credit' => 0.0,
                        ];
                        $journalLines[] = [
                            'account_id' => $assetAcctId,
                            'branch_id' => $bStr,
                            'description' => "Inventory Adjustment Out: {$item->sku} ({$permanentNo})",
                            'debit' => 0.0,
                            'credit' => $lineMonetaryValue,
                        ];
                    } else {
                        $journalLines[] = [
                            'account_id' => $assetAcctId,
                            'branch_id' => $bStr,
                            'description' => "Inventory Adjustment In: {$item->sku} ({$permanentNo})",
                            'debit' => $lineMonetaryValue,
                            'credit' => 0.0,
                        ];
                        $journalLines[] = [
                            'account_id' => $reasonAcctId,
                            'branch_id' => $bStr,
                            'description' => "{$adj->reason_name}: {$item->sku} ({$permanentNo})",
                            'debit' => 0.0,
                            'credit' => $lineMonetaryValue,
                        ];
                    }
                }
            }

            $glJournal = null;
            if ($adj->company_id !== null && count($journalLines) >= 2) {
                $glJournal = $this->documentEngine->postPerpetualGlJournal([
                    'company_id' => (int) $adj->company_id,
                    'branch_id' => (int) ($effBranchId ?? $adj->branch_id ?? 1),
                    'warehouse_id' => $adj->warehouse_id,
                    'journal_date' => $adjDate,
                    'journal_type' => 'STOCK_ADJUSTMENT',
                    'source_document_type' => 'STOCK_ADJUSTMENT',
                    'source_document_id' => (string) $adj->id,
                    'source_document_number' => $permanentNo,
                    'description' => "Stock Adjustment {$permanentNo} [{$adj->reason_code}]",
                    'performed_by' => $actor,
                    'lines' => $journalLines,
                ]);
            }

            $adj->update([
                'adjustment_number' => $permanentNo,
                'branch_id' => $effBranchId,
                'status' => 'POSTED',
                'total_abs_value' => $totalAbsVal,
                'net_value_impact' => $netValImpact,
                'gl_journal_id' => $glJournal?->journal_id,
                'gl_journal_number' => $glJournal?->journal_number,
                'posted_by' => $actor,
                'posted_at' => $now,
            ]);

            return [
                'adjustment' => $adj->fresh(['lines']),
                'gl_journal' => $glJournal,
            ];
        });
    }

    public function reversePostedAdjustment(int $id, string $reason, ?string $reversalDate, string $actor): array
    {
        return DB::transaction(function () use ($id, $reason, $reversalDate, $actor) {
            $adj = StockAdjustment::lockForUpdate()->findOrFail($id);
            $this->documentEngine->assertTransitionAllowed($adj->status, 'REVERSED');

            $res = $this->documentEngine->reversePostedDocument([
                'company_id' => $adj->company_id,
                'branch_id' => $adj->branch_id,
                'original_doc_type' => 'STOCK_ADJUSTMENT',
                'original_doc_id' => (string) $adj->id,
                'original_doc_no' => $adj->adjustment_number,
                'reversal_reason' => $reason ?: 'Stock Adjustment Reversal',
                'reversal_date' => $reversalDate ?: now()->toDateString(),
                'journal_id' => $adj->gl_journal_id,
                'performed_by' => $actor,
            ]);

            $adj->update([
                'status' => 'REVERSED',
                'reversal_doc_no' => $res['reversal']->reversal_doc_no,
                'reversed_by' => $actor,
                'reversed_at' => now(),
            ]);

            return [
                'adjustment' => $adj->fresh(['lines']),
                'reversal' => $res['reversal'],
                'reversal_journal' => $res['reversal_journal'],
            ];
        });
    }

    public function formatAdjustment(StockAdjustment $adj): array
    {
        return [
            'id' => $adj->id,
            'adjustment_uuid' => $adj->adjustment_uuid,
            'adjustment_number' => $adj->adjustment_number,
            'company_id' => $adj->company_id,
            'branch_id' => $adj->branch_id,
            'warehouse_id' => $adj->warehouse_id,
            'warehouse_name' => $adj->warehouse_name,
            'adjustment_date' => $adj->adjustment_date ? $adj->adjustment_date->toDateString() : null,
            'reason_id' => $adj->reason_id,
            'reason_code' => $adj->reason_code,
            'reason_name' => $adj->reason_name,
            'offset_gl_account_id' => $adj->offset_gl_account_id,
            'offset_gl_account_code' => $adj->offset_gl_account_code,
            'offset_gl_account_name' => $adj->offset_gl_account_name,
            'source_cycle_count_id' => $adj->source_cycle_count_id,
            'status' => $adj->status,
            'requires_approval' => (bool) $adj->requires_approval,
            'approval_threshold_snapshot' => (float) $adj->approval_threshold_snapshot,
            'total_lines' => (int) $adj->total_lines,
            'total_abs_value' => (float) $adj->total_abs_value,
            'net_value_impact' => (float) $adj->net_value_impact,
            'gl_journal_id' => $adj->gl_journal_id,
            'gl_journal_number' => $adj->gl_journal_number,
            'reversal_doc_no' => $adj->reversal_doc_no,
            'notes' => $adj->notes,
            'rejected_reason' => $adj->rejected_reason,
            'created_by' => $adj->created_by,
            'approved_by' => $adj->approved_by,
            'posted_by' => $adj->posted_by,
            'posted_at' => $adj->posted_at ? $adj->posted_at->toDateTimeString() : null,
            'lines' => $adj->relationLoaded('lines')
                ? $adj->lines->map(fn (StockAdjustmentLine $l) => [
                    'id' => $l->id,
                    'inventory_item_id' => $l->inventory_item_id,
                    'sku' => $l->sku,
                    'item_name' => $l->item_name,
                    'location_id' => $l->location_id,
                    'location_code' => $l->location_code,
                    'batch_lot_no' => $l->batch_lot_no,
                    'uom' => $l->uom,
                    'system_qty_snapshot' => (float) $l->system_qty_snapshot,
                    'qty_delta' => (float) $l->qty_delta,
                    'unit_cost' => (float) $l->unit_cost,
                    'total_value' => (float) $l->total_value,
                    'line_reason_note' => $l->line_reason_note,
                ])->values()->all()
                : [],
        ];
    }

    private function generateNextPermanentNumber(string $date): string
    {
        $year = substr($date, 0, 4) ?: now()->format('Y');
        $prefix = "ADJ-{$year}-";

        $lastNo = StockAdjustment::query()
            ->where('adjustment_number', 'like', $prefix . '%')
            ->lockForUpdate()
            ->orderByDesc('adjustment_number')
            ->value('adjustment_number');

        $seq = 1;
        if ($lastNo && preg_match('/^ADJ-\d{4}-(\d+)$/', (string) $lastNo, $m)) {
            $seq = ((int) $m[1]) + 1;
        }

        return sprintf('%s%05d', $prefix, $seq);
    }
}

