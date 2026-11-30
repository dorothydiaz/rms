<?php

declare(strict_types=1);

namespace App\Services\Inventory;

use App\Models\Accounting\ChartOfAccount;
use App\Models\Accounting\GlJournalHeader;
use App\Models\Inventory\InventoryDocumentReversal;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\StockLedger;
use App\Services\Accounting\AccountingPostingService;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class InventoryDocumentEngine
{
    public const STATES = ['DRAFT', 'POSTED', 'REVERSED', 'CANCELLED'];

    public function __construct(
        protected InventoryPolicyService $policyService,
        protected InventoryCostingService $costingService,
        protected AccountingPostingService $postingService,
        protected BranchStockService $branchStockService
    ) {
    }

    /**
     * Strict Document State Machine Guard:
     * DRAFT -> POSTED | CANCELLED
     * POSTED -> REVERSED (Posted documents are immutable and can only be reversed via REV-*)
     */
    public function assertTransitionAllowed(string $from, string $to): void
    {
        $fromUpper = strtoupper(trim($from));
        $toUpper = strtoupper(trim($to));

        $allowed = match ($fromUpper) {
            'DRAFT' => in_array($toUpper, ['POSTED', 'CANCELLED'], true),
            'POSTED' => $toUpper === 'REVERSED',
            default => false,
        };

        if (!$allowed) {
            throw new DomainException(
                "Invalid inventory document state transition [{$fromUpper} -> {$toUpper}]. Posted documents are immutable and require formal Reversal."
            );
        }
    }

    /**
     * Post a balanced perpetual inventory journal using the company's InventoryPolicy gl_posting_mode.
     */
    public function postPerpetualGlJournal(array $params): ?GlJournalHeader
    {
        $companyId = isset($params['company_id']) ? (int) $params['company_id'] : null;
        if ($companyId === null) {
            return null;
        }

        $policy = $this->policyService->resolvePolicy($companyId, $params['warehouse_id'] ?? null, $params['location_id'] ?? null, $params['category'] ?? null);
        if ($policy['gl_posting_mode'] === 'DISABLED') {
            return null;
        }

        $journalDate = (string) ($params['journal_date'] ?? now()->toDateString());
        $this->policyService->assertOpenAccountingPeriod($companyId, $journalDate);

        $lines = $params['lines'] ?? [];
        if (count($lines) < 2) {
            return null;
        }

        // Verify required system_roles exist for this company before delegating (prevents breaking non-GL setups)
        $rolesNeeded = array_values(array_unique(array_filter(array_column($lines, 'system_role'))));
        if (!empty($rolesNeeded)) {
            $foundCount = ChartOfAccount::where('company_id', (string) $companyId)
                ->whereIn('system_role', array_map('strtoupper', $rolesNeeded))
                ->where('is_active', true)
                ->count();
            if ($foundCount < count($rolesNeeded)) {
                return null;
            }
        }

        $targetStatus = $policy['gl_posting_mode'] === 'AUTO_POST' ? 'POSTED' : 'DRAFT';

        return $this->postingService->saveDraftOrPostJournal([
            'company_id' => (string) $companyId,
            'branch_id' => (string) ($params['branch_id'] ?? '1'),
            'journal_date' => $journalDate,
            'journal_type' => (string) ($params['journal_type'] ?? 'SYSTEM_INVENTORY'),
            'source_module' => 'INVENTORY',
            'source_document_type' => (string) ($params['source_document_type'] ?? 'INVENTORY_DOC'),
            'source_document_id' => (string) ($params['source_document_id'] ?? ''),
            'source_document_number' => (string) ($params['source_document_number'] ?? ''),
            'description' => (string) ($params['description'] ?? 'Perpetual inventory posting'),
            'acted_by' => (string) ($params['performed_by'] ?? 'System'),
        ], $lines, $targetStatus);
    }

    /**
     * Reverse any POSTED inventory document atomically:
     * 1. Enforces open fiscal period
     * 2. Generates permanent REV-<DOC-NO> reversal record (prevents duplicate reversal)
     * 3. Restores FIFO/WAVG stock_cost_layers or closes unconsumed inbound layers
     * 4. Appends exact negated StockLedger rows & restores InventoryItem / BranchStock balances
     * 5. Mirrors and reverses linked GlJournalHeader (if POSTED)
     */
    public function reversePostedDocument(array $params): array
    {
        $companyId = isset($params['company_id']) ? (int) $params['company_id'] : null;
        $branchId = isset($params['branch_id']) ? (int) $params['branch_id'] : null;
        $docType = strtoupper(trim((string) $params['original_doc_type']));
        $docId = (string) $params['original_doc_id'];
        $docNo = trim((string) $params['original_doc_no']);
        $reason = trim((string) ($params['reversal_reason'] ?? 'Inventory document reversal'));
        $reversalDate = (string) ($params['reversal_date'] ?? now()->toDateString());
        $journalId = !empty($params['journal_id']) ? (string) $params['journal_id'] : null;
        $performedBy = (string) ($params['performed_by'] ?? 'System Admin');

        $this->policyService->assertOpenAccountingPeriod($companyId, $reversalDate);

        return DB::transaction(function () use (
            $companyId, $branchId, $docType, $docId, $docNo, $reason, $reversalDate, $journalId, $performedBy
        ) {
            $existing = InventoryDocumentReversal::query()
                ->where('original_doc_type', $docType)
                ->where('original_doc_id', $docId)
                ->lockForUpdate()
                ->first();

            if ($existing) {
                throw new DomainException("Document [{$docNo}] was already reversed under [{$existing->reversal_doc_no}].");
            }

            $reversalDocNo = 'REV-' . $docNo;

            // 1. Restore/reverse cost layers & consumptions
            $layerSummary = $this->costingService->reverseDocumentLayers($docType, $docId, $reversalDocNo);

            // 2. Append negated immutable StockLedger entries & update stock balances
            $originalLedgerRows = StockLedger::query()
                ->where('reference_no', $docNo)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $totalQtyReversed = 0.0;
            $totalValueReversed = 0.0;

            foreach ($originalLedgerRows as $orig) {
                $qtyDelta = round(-(float) $orig->quantity_change, 4);
                if (abs($qtyDelta) <= 0.0001) {
                    continue;
                }

                $item = InventoryItem::where('id', $orig->inventory_item_id)->lockForUpdate()->first();
                if ($item) {
                    $before = (float) $item->current_stock;
                    $after = round($before + $qtyDelta, 4);
                    $item->current_stock = $after;
                    $item->save();
                } else {
                    $before = (float) $orig->after_quantity;
                    $after = round($before + $qtyDelta, 4);
                }

                $effBranchId = $orig->branch_id !== null ? (int) $orig->branch_id : $branchId;
                if ($effBranchId !== null && $item) {
                    $this->branchStockService->adjustBranchOnHand(
                        $effBranchId,
                        (int) $item->id,
                        $qtyDelta,
                        (float) $orig->unit_cost,
                        $companyId
                    );
                }

                StockLedger::create([
                    'transaction_uuid' => (string) Str::uuid(),
                    'branch_id' => $effBranchId,
                    'sku' => $orig->sku,
                    'inventory_item_id' => $orig->inventory_item_id,
                    'item_name' => $orig->item_name,
                    'transaction_type' => 'DOC_REVERSAL',
                    'reference_type' => $docType,
                    'reference_id' => is_numeric($docId) ? (int) $docId : null,
                    'reference_no' => $reversalDocNo,
                    'before_quantity' => $before,
                    'quantity_change' => $qtyDelta,
                    'after_quantity' => $after,
                    'unit_cost' => (float) $orig->unit_cost,
                    'total_value' => round(abs($qtyDelta) * (float) $orig->unit_cost, 2),
                    'batch_lot_no' => $orig->batch_lot_no,
                    'expiry_date' => $orig->expiry_date,
                    'storage_location' => $orig->storage_location,
                    'performed_by' => $performedBy,
                    'notes' => "Reversal of {$docNo} ({$reason})",
                ]);

                $totalQtyReversed += abs($qtyDelta);
                $totalValueReversed += round(abs($qtyDelta) * (float) $orig->unit_cost, 2);
            }

            // 3. Mirror GL Journal reversal if linked & POSTED
            $reversalJournal = null;
            if ($journalId !== null) {
                $gl = GlJournalHeader::where('journal_id', $journalId)->first();
                if ($gl && strtoupper((string) $gl->status) === 'POSTED') {
                    $reversalJournal = $this->postingService->reverseJournal(
                        $journalId,
                        "{$reversalDocNo}: {$reason}",
                        $reversalDate,
                        $performedBy
                    );
                }
            }

            $reversal = InventoryDocumentReversal::create([
                'company_id' => $companyId,
                'branch_id' => $branchId,
                'original_doc_type' => $docType,
                'original_doc_id' => $docId,
                'original_doc_no' => $docNo,
                'reversal_doc_no' => $reversalDocNo,
                'reversal_date' => $reversalDate,
                'reversal_reason' => $reason,
                'total_qty_reversed' => round($totalQtyReversed, 4),
                'total_value_reversed' => round($totalValueReversed, 2),
                'journal_id' => $reversalJournal?->journal_id,
                'reversed_by' => $performedBy,
                'reversed_at' => now(),
            ]);

            return [
                'reversal' => $reversal,
                'layer_summary' => $layerSummary,
                'reversal_journal' => $reversalJournal,
            ];
        });
    }
}

