<?php

declare(strict_types=1);

namespace App\Services\Inventory;

use App\Models\Accounting\ChartOfAccount;
use App\Models\Accounting\GlJournalHeader;
use App\Models\Inventory\BranchStockBalance;
use App\Models\Inventory\GoodsReceipt;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\LandedCostAllocation;
use App\Models\Inventory\LandedCostVoucher;
use App\Models\Inventory\StockCostLayer;
use App\Models\Inventory\StockLedger;
use App\Services\Accounting\AccountingPostingService;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class LandedCostService
{
    public const METHODS = ['BY_VALUE', 'BY_QUANTITY', 'BY_WEIGHT', 'BY_VOLUME', 'EQUAL'];

    public function __construct(
        protected InventoryPolicyService $policyService,
        protected InventoryDocumentEngine $documentEngine,
        protected AccountingPostingService $postingService,
        protected ItemLifecycleService $lifecycleService
    ) {
    }

    /**
     * Allocate Freight / Customs / Insurance / Handling onto a posted GRN post-receipt,
     * splitting proportionally between Open Inventory Cost Layers vs Already-Consumed COGS.
     */
    public function allocatePostReceipt(array $payload, ?int $companyId, ?int $branchId, string $actor): array
    {
        return DB::transaction(function () use ($payload, $companyId, $branchId, $actor) {
            $grn = GoodsReceipt::with('items')->lockForUpdate()->findOrFail((int) $payload['goods_receipt_id']);
            $grnStatus = strtoupper((string) $grn->status);
            if (in_array($grnStatus, ['DRAFT', 'CANCELLED', 'REVERSED'], true)) {
                throw new DomainException("Landed cost can only be allocated to a Posted/Completed GRN (current: {$grn->status}).");
            }

            $allocDate = !empty($payload['allocation_date']) ? (string) $payload['allocation_date'] : now()->toDateString();
            $effCompanyId = $grn->company_id !== null ? (int) $grn->company_id : $companyId;
            $effBranchId = $grn->branch_id !== null ? (int) $grn->branch_id : $branchId;

            $this->policyService->assertOpenAccountingPeriod($effCompanyId, $allocDate);

            $method = strtoupper(trim((string) ($payload['allocation_method'] ?? 'BY_VALUE')));
            if (!in_array($method, self::METHODS, true)) {
                throw new DomainException("Unsupported landed cost allocation method [{$method}].");
            }

            $freight = round(max(0.0, (float) ($payload['freight_cost'] ?? 0)), 2);
            $customs = round(max(0.0, (float) ($payload['customs_cost'] ?? 0)), 2);
            $insurance = round(max(0.0, (float) ($payload['insurance_cost'] ?? 0)), 2);
            $handling = round(max(0.0, (float) ($payload['handling_cost'] ?? 0)), 2);
            $other = round(max(0.0, (float) ($payload['other_cost'] ?? 0)), 2);
            $totalLanded = round($freight + $customs + $insurance + $handling + $other, 2);

            if ($totalLanded <= 0) {
                throw new DomainException('Total landed cost charges must be greater than zero.');
            }

            $eligibleLines = $grn->items->filter(fn ($l) => (float) ($l->accepted_qty ?? $l->received_qty) > 0)->values();
            if ($eligibleLines->isEmpty()) {
                throw new DomainException("GRN [{$grn->grn_number}] has no accepted lines eligible for landed cost allocation.");
            }

            $bases = [];
            foreach ($eligibleLines as $line) {
                $accepted = (float) ($line->accepted_qty ?? $line->received_qty);
                $baseQty = (float) ($line->base_qty ?: ($accepted * max(0.0001, (float) ($line->uom_multiplier ?: 1))));
                $basis = match ($method) {
                    'BY_QUANTITY' => $baseQty,
                    'BY_WEIGHT' => (float) ($line->weight_kg ?? 0) > 0 ? (float) $line->weight_kg : $baseQty,
                    'BY_VOLUME' => (float) ($line->volume_cbm ?? 0) > 0 ? (float) $line->volume_cbm : $baseQty,
                    'EQUAL' => 1.0,
                    default => max(0.01, (float) $line->total_cost),
                };
                $bases[$line->id] = max(0.0001, $basis);
            }

            $sumBasis = array_sum($bases);
            $voucherNo = $this->generateNextVoucherNumber($allocDate);

            // Compute proportional line allocations and reconcile rounding centavo onto largest line
            $allocAmounts = [];
            $largestLineId = null;
            $largestBasis = -1.0;
            $runningSum = 0.0;

            foreach ($eligibleLines as $line) {
                $b = $bases[$line->id];
                if ($b > $largestBasis) {
                    $largestBasis = $b;
                    $largestLineId = $line->id;
                }
                $amt = round(($b / $sumBasis) * $totalLanded, 2);
                $allocAmounts[$line->id] = $amt;
                $runningSum = round($runningSum + $amt, 2);
            }

            $centDiff = round($totalLanded - $runningSum, 2);
            if ($largestLineId !== null && abs($centDiff) >= 0.01) {
                $allocAmounts[$largestLineId] = round($allocAmounts[$largestLineId] + $centDiff, 2);
            }

            $voucher = LandedCostVoucher::create([
                'voucher_uuid' => (string) Str::uuid(),
                'voucher_number' => $voucherNo,
                'company_id' => $effCompanyId,
                'branch_id' => $effBranchId,
                'goods_receipt_id' => $grn->id,
                'grn_number' => $grn->grn_number,
                'vendor_bill_ref' => !empty($payload['vendor_bill_ref']) ? trim((string) $payload['vendor_bill_ref']) : null,
                'allocation_date' => $allocDate,
                'allocation_method' => $method,
                'freight_cost' => $freight,
                'customs_cost' => $customs,
                'insurance_cost' => $insurance,
                'handling_cost' => $handling,
                'other_cost' => $other,
                'total_landed_cost' => $totalLanded,
                'status' => 'POSTED',
                'notes' => !empty($payload['notes']) ? trim((string) $payload['notes']) : null,
                'created_by' => $actor,
            ]);

            $totalInvPortion = 0.0;
            $totalCogsPortion = 0.0;
            $invDebitsByAccount = [];
            $cogsDebitsByAccount = [];
            $now = now();

            foreach ($eligibleLines as $line) {
                $item = InventoryItem::where('sku', $line->sku)->lockForUpdate()->first();
                $accepted = (float) ($line->accepted_qty ?? $line->received_qty);
                $baseQty = (float) ($line->base_qty ?: ($accepted * max(0.0001, (float) ($line->uom_multiplier ?: 1))));
                $allocated = (float) $allocAmounts[$line->id];
                $sharePct = round(($bases[$line->id] / $sumBasis) * 100, 4);

                $layer = StockCostLayer::query()
                    ->where('source_doc_type', 'GOODS_RECEIPT')
                    ->where('source_doc_no', $grn->grn_number)
                    ->where('sku', $line->sku)
                    ->lockForUpdate()
                    ->first();

                $remainingRatio = 1.0;
                $unitCostBefore = $layer
                    ? (float) $layer->unit_cost
                    : ($baseQty > 0 ? round((float) $line->total_cost / $baseQty, 4) : (float) $line->unit_cost);

                if ($layer && (float) $layer->initial_qty > 0) {
                    $remainingRatio = min(1.0, max(0.0, (float) $layer->remaining_qty / (float) $layer->initial_qty));
                }

                $invPortion = round($allocated * $remainingRatio, 2);
                $cogsPortion = round($allocated - $invPortion, 2);

                $unitDelta = $baseQty > 0 ? round($allocated / $baseQty, 4) : 0.0;
                $unitCostAfter = round($unitCostBefore + $unitDelta, 4);

                if ($layer) {
                    $layer->unit_cost = $unitCostAfter;
                    $layer->total_initial_value = round((float) $layer->initial_qty * $unitCostAfter, 2);
                    $layer->notes = trim(($layer->notes ? $layer->notes . ' | ' : '') . "Landed Cost +₱{$allocated} ({$voucherNo})");
                    $layer->save();
                }

                $newLineAllocated = round((float) ($line->allocated_landed_cost ?? 0) + $allocated, 2);
                $line->allocated_landed_cost = $newLineAllocated;
                $line->effective_landed_unit_cost = $baseQty > 0
                    ? round(((float) $line->total_cost + $newLineAllocated) / $baseQty, 4)
                    : $unitCostAfter;
                $line->save();

                if ($item) {
                    $currStock = (float) $item->current_stock;
                    if ($currStock > 0 && $invPortion > 0) {
                        $item->cost_price = round(((($currStock * (float) $item->cost_price) + $invPortion) / $currStock), 2);
                        $item->save();
                    }
                    if ($effBranchId !== null && $invPortion > 0) {
                        $bBal = BranchStockBalance::where('branch_id', $effBranchId)
                            ->where('inventory_item_id', $item->id)
                            ->lockForUpdate()
                            ->first();
                        if ($bBal && (float) $bBal->on_hand_qty > 0) {
                            $bBal->avg_unit_cost = round((((float) $bBal->on_hand_qty * (float) $bBal->avg_unit_cost) + $invPortion) / (float) $bBal->on_hand_qty, 4);
                            $bBal->save();
                        }
                    }

                    StockLedger::create([
                        'transaction_uuid' => (string) Str::uuid(),
                        'branch_id' => $effBranchId,
                        'sku' => $item->sku,
                        'inventory_item_id' => $item->id,
                        'item_name' => $item->name,
                        'transaction_type' => 'LANDED_COST_ALLOCATION',
                        'reference_type' => 'landed_cost_vouchers',
                        'reference_id' => $voucher->id,
                        'reference_no' => $voucherNo,
                        'before_quantity' => $currStock,
                        'quantity_change' => 0.0,
                        'after_quantity' => $currStock,
                        'unit_cost' => round($unitCostAfter, 2),
                        'total_value' => $allocated,
                        'batch_lot_no' => $line->lot_number,
                        'storage_location' => $line->putaway_location_code ?: ($grn->delivery_location ?: 'Main Storage'),
                        'performed_by' => $actor,
                        'notes' => "Landed cost {$voucherNo} on {$grn->grn_number} ({$method}): Inventory ₱{$invPortion}, COGS ₱{$cogsPortion}",
                        'created_at' => $now,
                    ]);

                    $glAccounts = $this->lifecycleService->resolveEffectiveGlAccounts($item, $effCompanyId);
                    if (!empty($glAccounts['inventory_asset']) && $invPortion > 0) {
                        $idKey = (string) $glAccounts['inventory_asset'];
                        $invDebitsByAccount[$idKey] = round(($invDebitsByAccount[$idKey] ?? 0.0) + $invPortion, 2);
                    }
                    if (!empty($glAccounts['cogs']) && $cogsPortion > 0) {
                        $cogsKey = (string) $glAccounts['cogs'];
                        $cogsDebitsByAccount[$cogsKey] = round(($cogsDebitsByAccount[$cogsKey] ?? 0.0) + $cogsPortion, 2);
                    }
                }

                LandedCostAllocation::create([
                    'landed_cost_voucher_id' => $voucher->id,
                    'goods_receipt_item_id' => $line->id,
                    'inventory_item_id' => $item?->id,
                    'sku' => $line->sku,
                    'item_name' => $line->item_name,
                    'basis_value' => round($bases[$line->id], 4),
                    'share_percentage' => $sharePct,
                    'allocated_amount' => $allocated,
                    'inventory_portion' => $invPortion,
                    'cogs_portion' => $cogsPortion,
                    'accepted_base_qty' => $baseQty,
                    'unit_cost_before' => $unitCostBefore,
                    'unit_cost_after' => $unitCostAfter,
                    'cost_layer_id' => $layer?->id,
                ]);

                $totalInvPortion = round($totalInvPortion + $invPortion, 2);
                $totalCogsPortion = round($totalCogsPortion + $cogsPortion, 2);
            }

            $grn->update([
                'total_landed_costs' => round((float) $grn->total_landed_costs + $totalLanded, 2),
                'freight_cost' => round((float) $grn->freight_cost + $freight, 2),
                'customs_cost' => round((float) $grn->customs_cost + $customs, 2),
                'handling_cost' => round((float) $grn->handling_cost + $handling + $insurance + $other, 2),
                'landed_cost_allocated_total' => round((float) ($grn->landed_cost_allocated_total ?? 0) + $totalLanded, 2),
            ]);

            $glJournal = $this->postLandedCostGlJournal(
                $voucher,
                $effCompanyId,
                $effBranchId,
                $grn->warehouse_id,
                $allocDate,
                $invDebitsByAccount,
                $cogsDebitsByAccount,
                $totalLanded,
                $actor
            );

            $voucher->update([
                'allocated_to_inventory' => $totalInvPortion,
                'allocated_to_cogs' => $totalCogsPortion,
                'gl_journal_id' => $glJournal?->journal_id,
                'gl_journal_number' => $glJournal?->journal_number,
            ]);

            return [
                'voucher' => $voucher->fresh(['allocations', 'receipt']),
                'gl_journal' => $glJournal,
            ];
        });
    }

    public function reverseVoucher(int $voucherId, string $reason, ?string $reversalDate, string $actor): array
    {
        return DB::transaction(function () use ($voucherId, $reason, $reversalDate, $actor) {
            $voucher = LandedCostVoucher::with(['allocations', 'receipt'])->lockForUpdate()->findOrFail($voucherId);
            if (strtoupper((string) $voucher->status) === 'REVERSED') {
                throw new DomainException("Landed Cost Voucher [{$voucher->voucher_number}] was already reversed under [{$voucher->reversal_doc_no}].");
            }

            $revDate = $reversalDate ?: now()->toDateString();
            $this->policyService->assertOpenAccountingPeriod($voucher->company_id, $revDate);

            $reversalDocNo = 'REV-' . $voucher->voucher_number;
            $now = now();

            foreach ($voucher->allocations as $alloc) {
                $grnLine = $alloc->receiptItem()->lockForUpdate()->first();
                if ($grnLine) {
                    $newAlloc = max(0.0, round((float) $grnLine->allocated_landed_cost - (float) $alloc->allocated_amount, 2));
                    $grnLine->allocated_landed_cost = $newAlloc;
                    $baseQty = (float) $alloc->accepted_base_qty;
                    $grnLine->effective_landed_unit_cost = $baseQty > 0
                        ? round(((float) $grnLine->total_cost + $newAlloc) / $baseQty, 4)
                        : (float) $alloc->unit_cost_before;
                    $grnLine->save();
                }

                if ($alloc->cost_layer_id) {
                    $layer = StockCostLayer::lockForUpdate()->find($alloc->cost_layer_id);
                    if ($layer) {
                        $layer->unit_cost = (float) $alloc->unit_cost_before;
                        $layer->total_initial_value = round((float) $layer->initial_qty * (float) $alloc->unit_cost_before, 2);
                        $layer->save();
                    }
                }

                if ($alloc->inventory_item_id) {
                    $item = InventoryItem::lockForUpdate()->find($alloc->inventory_item_id);
                    if ($item) {
                        $currStock = (float) $item->current_stock;
                        if ($currStock > 0 && (float) $alloc->inventory_portion > 0) {
                            $revertedCost = (($currStock * (float) $item->cost_price) - (float) $alloc->inventory_portion) / $currStock;
                            $item->cost_price = max(0.0, round($revertedCost, 2));
                            $item->save();
                        }

                        if ($voucher->branch_id !== null && (float) $alloc->inventory_portion > 0) {
                            $bBal = BranchStockBalance::where('branch_id', $voucher->branch_id)
                                ->where('inventory_item_id', $item->id)
                                ->lockForUpdate()
                                ->first();
                            if ($bBal && (float) $bBal->on_hand_qty > 0) {
                                $revertedAvg = (((float) $bBal->on_hand_qty * (float) $bBal->avg_unit_cost) - (float) $alloc->inventory_portion) / (float) $bBal->on_hand_qty;
                                $bBal->avg_unit_cost = max(0.0, round($revertedAvg, 4));
                                $bBal->save();
                            }
                        }

                        StockLedger::create([
                            'transaction_uuid' => (string) Str::uuid(),
                            'branch_id' => $voucher->branch_id,
                            'sku' => $item->sku,
                            'inventory_item_id' => $item->id,
                            'item_name' => $item->name,
                            'transaction_type' => 'LANDED_COST_REVERSAL',
                            'reference_type' => 'landed_cost_vouchers',
                            'reference_id' => $voucher->id,
                            'reference_no' => $reversalDocNo,
                            'before_quantity' => $currStock,
                            'quantity_change' => 0.0,
                            'after_quantity' => $currStock,
                            'unit_cost' => round((float) $alloc->unit_cost_before, 2),
                            'total_value' => -(float) $alloc->allocated_amount,
                            'storage_location' => $voucher->receipt?->delivery_location ?: 'Main Storage',
                            'performed_by' => $actor,
                            'notes' => "Reversal of {$voucher->voucher_number} ({$reason})",
                            'created_at' => $now,
                        ]);
                    }
                }
            }

            if ($voucher->receipt) {
                $voucher->receipt->update([
                    'landed_cost_allocated_total' => max(0.0, round((float) $voucher->receipt->landed_cost_allocated_total - (float) $voucher->total_landed_cost, 2)),
                    'total_landed_costs' => max(0.0, round((float) $voucher->receipt->total_landed_costs - (float) $voucher->total_landed_cost, 2)),
                ]);
            }

            $reversalJournal = null;
            if (!empty($voucher->gl_journal_id)) {
                $gl = GlJournalHeader::where('journal_id', $voucher->gl_journal_id)->first();
                if ($gl && strtoupper((string) $gl->status) === 'POSTED') {
                    $reversalJournal = $this->postingService->reverseJournal(
                        $voucher->gl_journal_id,
                        "{$reversalDocNo}: {$reason}",
                        $revDate,
                        $actor
                    );
                }
            }

            $voucher->update([
                'status' => 'REVERSED',
                'reversal_doc_no' => $reversalDocNo,
                'reversed_by' => $actor,
                'reversed_at' => $now,
            ]);

            return [
                'voucher' => $voucher->fresh(['allocations', 'receipt']),
                'reversal_doc_no' => $reversalDocNo,
                'reversal_journal' => $reversalJournal,
            ];
        });
    }

    private function postLandedCostGlJournal(
        LandedCostVoucher $voucher,
        ?int $companyId,
        ?int $branchId,
        ?string $warehouseId,
        string $allocDate,
        array $invDebitsByAccount,
        array $cogsDebitsByAccount,
        float $totalLanded,
        string $actor
    ): ?GlJournalHeader {
        if ($companyId === null || $totalLanded <= 0) {
            return null;
        }

        $clearingAccount = ChartOfAccount::where('company_id', (string) $companyId)
            ->where('system_role', 'LANDED_COST_CLEARING')
            ->where('is_active', true)
            ->first();

        if (!$clearingAccount) {
            return null;
        }

        $branchStr = (string) ($branchId ?? '1');
        $lines = [];
        $debitSum = 0.0;

        foreach ($invDebitsByAccount as $acctId => $amt) {
            if ($amt <= 0) {
                continue;
            }
            $lines[] = [
                'account_id' => $acctId,
                'branch_id' => $branchStr,
                'description' => "Landed Cost Capitalized to Inventory ({$voucher->voucher_number})",
                'debit' => $amt,
                'credit' => 0.0,
            ];
            $debitSum = round($debitSum + $amt, 2);
        }

        foreach ($cogsDebitsByAccount as $acctId => $amt) {
            if ($amt <= 0) {
                continue;
            }
            $lines[] = [
                'account_id' => $acctId,
                'branch_id' => $branchStr,
                'description' => "Landed Cost Expensed to COGS for Sold Qty ({$voucher->voucher_number})",
                'debit' => $amt,
                'credit' => 0.0,
            ];
            $debitSum = round($debitSum + $amt, 2);
        }

        if ($debitSum <= 0) {
            return null;
        }

        $lines[] = [
            'account_id' => $clearingAccount->account_id,
            'branch_id' => $branchStr,
            'description' => "Landed Cost Clearing Offset ({$voucher->voucher_number})",
            'debit' => 0.0,
            'credit' => $debitSum,
        ];

        return $this->documentEngine->postPerpetualGlJournal([
            'company_id' => $companyId,
            'branch_id' => (int) ($branchId ?? 1),
            'warehouse_id' => $warehouseId,
            'journal_date' => $allocDate,
            'journal_type' => 'LANDED_COST',
            'source_document_type' => 'LANDED_COST_VOUCHER',
            'source_document_id' => (string) $voucher->id,
            'source_document_number' => $voucher->voucher_number,
            'description' => "Post-Receipt Landed Cost Allocation {$voucher->voucher_number} for {$voucher->grn_number}",
            'performed_by' => $actor,
            'lines' => $lines,
        ]);
    }

    private function generateNextVoucherNumber(string $date): string
    {
        $year = substr($date, 0, 4) ?: now()->format('Y');
        $prefix = "LCV-{$year}-";

        $lastNo = LandedCostVoucher::query()
            ->where('voucher_number', 'like', $prefix . '%')
            ->lockForUpdate()
            ->orderByDesc('voucher_number')
            ->value('voucher_number');

        $seq = 1;
        if ($lastNo && preg_match('/^LCV-\d{4}-(\d+)$/', (string) $lastNo, $m)) {
            $seq = ((int) $m[1]) + 1;
        }

        return sprintf('%s%05d', $prefix, $seq);
    }
}

