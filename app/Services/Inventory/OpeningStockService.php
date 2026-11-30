<?php

declare(strict_types=1);

namespace App\Services\Inventory;

use App\Models\Accounting\ChartOfAccount;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\OpeningStockBatch;
use App\Models\Inventory\OpeningStockLine;
use App\Models\Inventory\StockLedger;
use App\Models\Inventory\Warehouse;
use App\Models\Inventory\WarehouseLocation;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class OpeningStockService
{
    public function __construct(
        protected InventoryPolicyService $policyService,
        protected InventoryCostingService $costingService,
        protected InventoryDocumentEngine $documentEngine,
        protected BranchStockService $branchStockService,
        protected ItemLifecycleService $lifecycleService
    ) {
    }

    /**
     * Resolve or auto-provision the company's Inventory Opening Balance / Migration Clearing account.
     */
    public function ensureDefaultOffsetAccount(?int $companyId): ?ChartOfAccount
    {
        if ($companyId === null) {
            return null;
        }

        $companyKey = (string) $companyId;

        $existing = ChartOfAccount::query()
            ->where('company_id', $companyKey)
            ->where(function ($q) {
                $q->where('account_code', '3900')
                    ->orWhere('account_name', 'Inventory Opening Balance / Migration Clearing');
            })
            ->where('is_active', true)
            ->first();

        if ($existing) {
            return $existing;
        }

        // Only auto-provision if the company already maintains a Chart of Accounts
        $hasCoa = ChartOfAccount::where('company_id', $companyKey)->exists();
        if (!$hasCoa) {
            return null;
        }

        try {
            return ChartOfAccount::create([
                'account_id' => (string) Str::uuid(),
                'company_id' => $companyKey,
                'account_code' => '3900',
                'account_name' => 'Inventory Opening Balance / Migration Clearing',
                'account_type' => 'EQUITY',
                'normal_balance' => 'CREDIT',
                'cash_flow_category' => 'NONE',
                'system_role' => null,
                'allow_manual_journal' => true,
                'is_active' => true,
                'description' => 'Auto-created clearing account for Go-Live Opening Stock offsets.',
            ]);
        } catch (Throwable $e) {
            return ChartOfAccount::query()
                ->where('company_id', $companyKey)
                ->where(function ($q) {
                    $q->where('account_code', '3900')
                        ->orWhere('system_role', 'RETAINED_EARNINGS');
                })
                ->where('is_active', true)
                ->first();
        }
    }

    /**
     * List Equity & Liability accounts eligible as Opening Balance GL offset.
     */
    public function listOffsetAccountOptions(?int $companyId): array
    {
        if ($companyId === null) {
            return [];
        }

        $default = $this->ensureDefaultOffsetAccount($companyId);

        return ChartOfAccount::query()
            ->where('company_id', (string) $companyId)
            ->whereIn('account_type', ['EQUITY', 'LIABILITY'])
            ->where('is_active', true)
            ->orderByRaw("CASE WHEN account_code = '3900' THEN 0 WHEN system_role = 'RETAINED_EARNINGS' THEN 1 ELSE 2 END")
            ->orderBy('account_code')
            ->get()
            ->map(fn (ChartOfAccount $acc) => [
                'account_id' => $acc->account_id,
                'account_code' => $acc->account_code,
                'account_name' => $acc->account_name,
                'account_type' => $acc->account_type,
                'system_role' => $acc->system_role,
                'is_default' => $default && $default->account_id === $acc->account_id,
            ])
            ->values()
            ->all();
    }

    /**
     * Save or update a DRAFT Opening Stock Cutover batch. Zero ledger/GL impact until posted.
     */
    public function saveDraftBatch(array $payload, ?int $companyId, ?int $branchId, string $actor): OpeningStockBatch
    {
        return DB::transaction(function () use ($payload, $companyId, $branchId, $actor) {
            $batch = null;
            if (!empty($payload['id'])) {
                $batch = OpeningStockBatch::lockForUpdate()->findOrFail((int) $payload['id']);
                if (strtoupper((string) $batch->status) !== 'DRAFT') {
                    throw new DomainException("Opening Stock batch [{$batch->batch_number}] is {$batch->status} and can no longer be edited.");
                }
            }

            $warehouse = null;
            if (!empty($payload['warehouse_id'])) {
                $warehouse = Warehouse::where('warehouse_id', (string) $payload['warehouse_id'])->first();
                if (!$warehouse) {
                    throw new DomainException("Selected warehouse [{$payload['warehouse_id']}] does not exist.");
                }
            }

            $effCompanyId = $warehouse && $warehouse->company_id !== null ? (int) $warehouse->company_id : $companyId;
            $effBranchId = $warehouse && $warehouse->branch_id !== null ? (int) $warehouse->branch_id : $branchId;

            $offsetAccount = null;
            if (!empty($payload['offset_gl_account_id']) && $effCompanyId !== null) {
                $offsetAccount = ChartOfAccount::where('company_id', (string) $effCompanyId)
                    ->where('account_id', (string) $payload['offset_gl_account_id'])
                    ->where('is_active', true)
                    ->first();
            }
            if (!$offsetAccount) {
                $offsetAccount = $this->ensureDefaultOffsetAccount($effCompanyId);
            }

            $rawLines = $payload['lines'] ?? [];
            if (empty($rawLines) || !is_array($rawLines)) {
                throw new DomainException('Opening Stock batch requires at least one item line.');
            }

            $preparedLines = [];
            $totalQty = 0.0;
            $totalValue = 0.0;

            foreach ($rawLines as $idx => $line) {
                $lineNo = $idx + 1;
                $item = null;
                if (!empty($line['inventory_item_id'])) {
                    $item = InventoryItem::find((int) $line['inventory_item_id']);
                } elseif (!empty($line['sku'])) {
                    $item = InventoryItem::whereRaw('LOWER(sku) = ?', [strtolower(trim((string) $line['sku']))])->first();
                }

                if (!$item) {
                    throw new DomainException("Line #{$lineNo}: Item could not be matched in Item Master.");
                }

                $lifecycle = strtoupper((string) ($item->lifecycle_status ?? 'ACTIVE'));
                if ($lifecycle === 'OBSOLETE') {
                    throw new DomainException("Line #{$lineNo}: SKU [{$item->sku}] is OBSOLETE / Archived and cannot hold opening stock.");
                }
                $invClass = strtoupper((string) ($item->inventory_class ?? 'RAW_MATERIAL'));
                if ($invClass === 'SERVICE') {
                    throw new DomainException("Line #{$lineNo}: SKU [{$item->sku}] is a Non-Stock/Service item and cannot carry physical stock.");
                }

                $qty = round((float) ($line['quantity'] ?? 0), 4);
                if ($qty <= 0) {
                    throw new DomainException("Line #{$lineNo}: Opening quantity for [{$item->sku}] must be greater than zero.");
                }

                $unitCost = round(max(0.0, (float) ($line['unit_cost'] ?? $item->cost_price ?? 0)), 4);
                $lineVal = round($qty * $unitCost, 2);

                $location = null;
                if (!empty($line['location_id'])) {
                    $location = WarehouseLocation::where('location_id', (string) $line['location_id'])->first();
                } elseif (!empty($line['location_code']) && $warehouse) {
                    $location = WarehouseLocation::where('warehouse_id', $warehouse->warehouse_id)
                        ->whereRaw('LOWER(location_code) = ?', [strtolower(trim((string) $line['location_code']))])
                        ->first();
                }

                $locCode = $location?->location_code
                    ?? (!empty($line['location_code']) ? trim((string) $line['location_code']) : null);

                $preparedLines[] = [
                    'inventory_item_id' => $item->id,
                    'sku' => $item->sku,
                    'item_name' => $item->name,
                    'warehouse_id' => $warehouse?->warehouse_id ?? ($line['warehouse_id'] ?? null),
                    'location_id' => $location?->location_id,
                    'location_code' => $locCode,
                    'batch_lot_no' => !empty($line['batch_lot_no']) ? trim((string) $line['batch_lot_no']) : null,
                    'serial_no' => !empty($line['serial_no']) ? trim((string) $line['serial_no']) : null,
                    'expiry_date' => !empty($line['expiry_date']) ? (string) $line['expiry_date'] : null,
                    'uom' => strtoupper(trim((string) ($line['uom'] ?? $item->uom ?? 'PCS'))),
                    'quantity' => $qty,
                    'unit_cost' => $unitCost,
                    'total_value' => $lineVal,
                    'notes' => !empty($line['notes']) ? trim((string) $line['notes']) : null,
                ];

                $totalQty = round($totalQty + $qty, 4);
                $totalValue = round($totalValue + $lineVal, 2);
            }

            $cutoverDate = !empty($payload['cutover_date'])
                ? (string) $payload['cutover_date']
                : now()->toDateString();

            $attrs = [
                'company_id' => $effCompanyId,
                'branch_id' => $effBranchId,
                'warehouse_id' => $warehouse?->warehouse_id,
                'warehouse_name' => $warehouse?->warehouse_name ?? ($payload['warehouse_name'] ?? 'Default Warehouse'),
                'cutover_date' => $cutoverDate,
                'status' => 'DRAFT',
                'offset_gl_account_id' => $offsetAccount?->account_id,
                'offset_gl_account_code' => $offsetAccount?->account_code,
                'offset_gl_account_name' => $offsetAccount?->account_name,
                'total_lines' => count($preparedLines),
                'total_quantity' => $totalQty,
                'total_value' => $totalValue,
                'notes' => !empty($payload['notes']) ? trim((string) $payload['notes']) : null,
            ];

            if ($batch) {
                $batch->update($attrs);
                $batch->lines()->delete();
            } else {
                $attrs['batch_uuid'] = (string) Str::uuid();
                $attrs['batch_number'] = 'DRAFT-OB-' . strtoupper(Str::random(6));
                $attrs['created_by'] = $actor;
                $batch = OpeningStockBatch::create($attrs);
            }

            foreach ($preparedLines as $lineData) {
                $lineData['opening_stock_batch_id'] = $batch->id;
                OpeningStockLine::create($lineData);
            }

            return $batch->fresh(['lines']);
        });
    }

    /**
     * Post a DRAFT Opening Stock batch: writes Immutable Stock Ledger rows,
     * FIFO/WAVG cost layers, Branch Stock balances, Lot records, and Opening Balance GL offset.
     */
    public function postBatch(int $batchId, string $actor): array
    {
        return DB::transaction(function () use ($batchId, $actor) {
            $batch = OpeningStockBatch::with('lines')->lockForUpdate()->findOrFail($batchId);
            $this->documentEngine->assertTransitionAllowed($batch->status, 'POSTED');

            if ($batch->lines->isEmpty()) {
                throw new DomainException("Opening Stock batch [{$batch->batch_number}] has no lines to post.");
            }

            $cutoverDate = $batch->cutover_date ? $batch->cutover_date->toDateString() : now()->toDateString();
            $this->policyService->assertOpenAccountingPeriod($batch->company_id, $cutoverDate);

            $permanentNo = $this->generateNextPermanentNumber($cutoverDate);
            $warehouse = $batch->warehouse_id
                ? Warehouse::where('warehouse_id', $batch->warehouse_id)->first()
                : null;
            $effBranchId = $warehouse && $warehouse->branch_id !== null
                ? (int) $warehouse->branch_id
                : ($batch->branch_id !== null ? (int) $batch->branch_id : null);

            $offsetAccount = null;
            if ($batch->company_id !== null) {
                if (!empty($batch->offset_gl_account_id)) {
                    $offsetAccount = ChartOfAccount::where('company_id', (string) $batch->company_id)
                        ->where('account_id', (string) $batch->offset_gl_account_id)
                        ->where('is_active', true)
                        ->first();
                }
                if (!$offsetAccount) {
                    $offsetAccount = $this->ensureDefaultOffsetAccount($batch->company_id);
                }
            }

            $assetDebitsByAccountId = [];
            $totalPostedQty = 0.0;
            $totalPostedValue = 0.0;
            $now = now();

            foreach ($batch->lines as $line) {
                $item = InventoryItem::lockForUpdate()->find($line->inventory_item_id);
                if (!$item) {
                    throw new DomainException("Item [{$line->sku}] no longer exists.");
                }

                $invClass = strtoupper((string) ($item->inventory_class ?? 'RAW_MATERIAL'));
                if ($invClass === 'SERVICE') {
                    throw new DomainException("SKU [{$item->sku}] is Non-Stock/Service and cannot receive opening stock.");
                }
                $this->lifecycleService->assertOperationAllowed($item, 'MOVEMENT');

                $qty = round((float) $line->quantity, 4);
                $unitCost = round((float) $line->unit_cost, 4);
                $lineValue = round($qty * $unitCost, 2);

                $beforeQty = (float) $item->current_stock;
                $afterQty = round($beforeQty + $qty, 4);

                if ($unitCost > 0 && $afterQty > 0) {
                    $newAvg = ((max(0.0, $beforeQty) * (float) $item->cost_price) + ($qty * $unitCost)) / $afterQty;
                    $item->cost_price = round($newAvg, 2);
                }
                $item->current_stock = $afterQty;
                $item->save();

                $storageLocation = $line->location_code ?: ($batch->warehouse_name ?: 'Main Storage');

                StockLedger::create([
                    'transaction_uuid' => (string) Str::uuid(),
                    'branch_id' => $effBranchId,
                    'sku' => $item->sku,
                    'inventory_item_id' => $item->id,
                    'item_name' => $item->name,
                    'transaction_type' => 'OPENING_BALANCE',
                    'reference_type' => 'OPENING_BALANCE',
                    'reference_id' => $batch->id,
                    'reference_no' => $permanentNo,
                    'before_quantity' => $beforeQty,
                    'quantity_change' => $qty,
                    'after_quantity' => $afterQty,
                    'unit_cost' => round($unitCost, 2),
                    'total_value' => $lineValue,
                    'batch_lot_no' => $line->batch_lot_no,
                    'expiry_date' => $line->expiry_date ? $line->expiry_date->toDateString() : null,
                    'storage_location' => $storageLocation,
                    'performed_by' => $actor,
                    'notes' => trim(($line->notes ? $line->notes . ' | ' : '') . "Opening Stock Cutover {$permanentNo}"),
                    'created_at' => $now,
                ]);

                if (!empty($line->batch_lot_no)) {
                    $this->upsertLotRecord($item->id, $line->batch_lot_no, $line->expiry_date?->toDateString(), $actor);
                }

                if ($effBranchId !== null) {
                    $this->branchStockService->adjustBranchOnHand(
                        $effBranchId,
                        (int) $item->id,
                        $qty,
                        $unitCost,
                        $batch->company_id !== null ? (int) $batch->company_id : null
                    );
                }

                $glAndValuation = $this->lifecycleService->resolveEffectiveGlAccounts(
                    $item,
                    $batch->company_id !== null ? (int) $batch->company_id : null
                );

                $this->costingService->recordInboundLayer([
                    'item' => $item,
                    'qty' => $qty,
                    'unit_cost' => $unitCost,
                    'company_id' => $batch->company_id,
                    'branch_id' => $effBranchId,
                    'warehouse_id' => $line->warehouse_id ?? $batch->warehouse_id,
                    'location_id' => $line->location_id,
                    'source_doc_type' => 'OPENING_BALANCE',
                    'source_doc_id' => (string) $batch->id,
                    'source_doc_no' => $permanentNo,
                    'lot_number' => $line->batch_lot_no,
                    'received_at' => $cutoverDate,
                    'performed_by' => $actor,
                    'valuation_method' => $glAndValuation['valuation_method'] ?? 'WEIGHTED_AVERAGE',
                ]);

                if (!empty($glAndValuation['inventory_asset']) && $lineValue > 0) {
                    $acctId = (string) $glAndValuation['inventory_asset'];
                    $assetDebitsByAccountId[$acctId] = round(($assetDebitsByAccountId[$acctId] ?? 0.0) + $lineValue, 2);
                }

                $totalPostedQty = round($totalPostedQty + $qty, 4);
                $totalPostedValue = round($totalPostedValue + $lineValue, 2);
            }

            // Build balanced Opening Balance GL Offset Journal
            $glJournal = null;
            $debitTotal = round(array_sum($assetDebitsByAccountId), 2);
            if ($batch->company_id !== null && $offsetAccount && $debitTotal > 0 && !empty($assetDebitsByAccountId)) {
                $journalLines = [];
                foreach ($assetDebitsByAccountId as $assetAccountId => $amount) {
                    if ($amount <= 0) {
                        continue;
                    }
                    $journalLines[] = [
                        'account_id' => $assetAccountId,
                        'branch_id' => (string) ($effBranchId ?? $batch->branch_id ?? '1'),
                        'description' => "Opening Stock Inventory Asset ({$permanentNo})",
                        'debit' => $amount,
                        'credit' => 0.0,
                    ];
                }
                $journalLines[] = [
                    'account_id' => $offsetAccount->account_id,
                    'branch_id' => (string) ($effBranchId ?? $batch->branch_id ?? '1'),
                    'description' => "Opening Balance Equity/Migration Offset ({$permanentNo})",
                    'debit' => 0.0,
                    'credit' => $debitTotal,
                ];

                $glJournal = $this->documentEngine->postPerpetualGlJournal([
                    'company_id' => (int) $batch->company_id,
                    'branch_id' => (int) ($effBranchId ?? $batch->branch_id ?? 1),
                    'warehouse_id' => $batch->warehouse_id,
                    'journal_date' => $cutoverDate,
                    'journal_type' => 'OPENING_BALANCE',
                    'source_document_type' => 'OPENING_BALANCE',
                    'source_document_id' => (string) $batch->id,
                    'source_document_number' => $permanentNo,
                    'description' => "Go-Live Opening Stock Cutover {$permanentNo}",
                    'performed_by' => $actor,
                    'lines' => $journalLines,
                ]);
            }

            $batch->update([
                'batch_number' => $permanentNo,
                'branch_id' => $effBranchId,
                'status' => 'POSTED',
                'offset_gl_account_id' => $offsetAccount?->account_id ?? $batch->offset_gl_account_id,
                'offset_gl_account_code' => $offsetAccount?->account_code ?? $batch->offset_gl_account_code,
                'offset_gl_account_name' => $offsetAccount?->account_name ?? $batch->offset_gl_account_name,
                'gl_journal_id' => $glJournal?->journal_id,
                'gl_journal_number' => $glJournal?->journal_number,
                'total_quantity' => $totalPostedQty,
                'total_value' => $totalPostedValue,
                'posted_by' => $actor,
                'posted_at' => $now,
            ]);

            return [
                'batch' => $batch->fresh(['lines']),
                'gl_journal' => $glJournal,
            ];
        });
    }

    /**
     * Cancel/Void an unposted DRAFT Opening Stock batch.
     */
    public function cancelDraftBatch(int $batchId, string $actor): OpeningStockBatch
    {
        return DB::transaction(function () use ($batchId, $actor) {
            $batch = OpeningStockBatch::lockForUpdate()->findOrFail($batchId);
            $this->documentEngine->assertTransitionAllowed($batch->status, 'CANCELLED');

            $batch->update([
                'status' => 'CANCELLED',
                'notes' => trim(($batch->notes ? $batch->notes . ' | ' : '') . "Cancelled by {$actor}"),
            ]);

            return $batch->fresh(['lines']);
        });
    }

    /**
     * Atomically reverse a POSTED Opening Stock batch (REV-OB-* ledger, cost layers & GL journal).
     */
    public function reversePostedBatch(int $batchId, string $reason, ?string $reversalDate, string $actor): array
    {
        return DB::transaction(function () use ($batchId, $reason, $reversalDate, $actor) {
            $batch = OpeningStockBatch::lockForUpdate()->findOrFail($batchId);
            $this->documentEngine->assertTransitionAllowed($batch->status, 'REVERSED');

            $result = $this->documentEngine->reversePostedDocument([
                'company_id' => $batch->company_id !== null ? (int) $batch->company_id : null,
                'branch_id' => $batch->branch_id !== null ? (int) $batch->branch_id : null,
                'original_doc_type' => 'OPENING_BALANCE',
                'original_doc_id' => (string) $batch->id,
                'original_doc_no' => $batch->batch_number,
                'reversal_reason' => $reason ?: 'Opening Stock Cutover Reversal',
                'reversal_date' => $reversalDate ?: now()->toDateString(),
                'journal_id' => $batch->gl_journal_id,
                'performed_by' => $actor,
            ]);

            $batch->update([
                'status' => 'REVERSED',
                'reversal_doc_no' => $result['reversal']->reversal_doc_no,
                'reversed_by' => $actor,
                'reversed_at' => now(),
            ]);

            return [
                'batch' => $batch->fresh(['lines']),
                'reversal' => $result['reversal'],
                'reversal_journal' => $result['reversal_journal'],
            ];
        });
    }

    private function generateNextPermanentNumber(string $cutoverDate): string
    {
        $year = substr($cutoverDate, 0, 4) ?: now()->format('Y');
        $prefix = "OB-{$year}-";

        $lastNo = OpeningStockBatch::query()
            ->where('batch_number', 'like', $prefix . '%')
            ->lockForUpdate()
            ->orderByDesc('batch_number')
            ->value('batch_number');

        $seq = 1;
        if ($lastNo && preg_match('/^OB-\d{4}-(\d+)$/', (string) $lastNo, $m)) {
            $seq = ((int) $m[1]) + 1;
        }

        return sprintf('%s%05d', $prefix, $seq);
    }

    private function upsertLotRecord(int $itemId, string $lotNumber, ?string $expiryDate, string $actor): void
    {
        $existing = DB::table('lots')
            ->where('item_id', $itemId)
            ->where('lot_number', $lotNumber)
            ->first();

        $now = now();
        if ($existing) {
            if ($expiryDate && empty($existing->expiration_date)) {
                DB::table('lots')
                    ->where('lot_id', $existing->lot_id)
                    ->update([
                        'expiration_date' => $expiryDate,
                        'lot_updated_at' => $now,
                        'lot_updated_by' => $actor,
                    ]);
            }
            return;
        }

        DB::table('lots')->insert([
            'lot_id' => (string) Str::uuid(),
            'item_id' => $itemId,
            'lot_number' => $lotNumber,
            'expiration_date' => $expiryDate,
            'lot_status' => 'ACTIVE',
            'lot_created_at' => $now,
            'lot_created_by' => $actor,
            'lot_updated_at' => $now,
            'lot_updated_by' => $actor,
        ]);
    }
}

