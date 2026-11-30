<?php

declare(strict_types=1);

namespace App\Services\Inventory;

use App\Models\Inventory\BranchStockBalance;
use App\Models\Inventory\CycleCountLine;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\InventoryLabelTemplate;
use App\Models\Inventory\InventorySerialNumber;
use App\Models\Inventory\ItemBarcode;
use App\Models\Inventory\StockLedger;
use App\Models\Inventory\Warehouse;
use App\Models\Inventory\WarehouseLocation;
use App\Models\User;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class ZplLabelAndMobileWmsService
{
    public function __construct(
        protected InventoryPolicyService $policyService,
        protected InventoryGovernanceService $governanceService,
        protected BranchStockService $branchStockService,
        protected TraceabilityAndExpiryService $traceService
    ) {
    }

    /**
     * Seed built-in ZPL II templates (ITEM, LOT, BIN) when table is empty.
     */
    public function ensureDefaultTemplates(): Collection
    {
        if (!Schema::hasTable('inventory_label_templates')) {
            return collect();
        }

        if (InventoryLabelTemplate::count() === 0) {
            $defaults = [
                [
                    'template_code' => 'ZPL-ITEM-2X1',
                    'template_name' => 'Standard Item Barcode Sticker (2x1 in)',
                    'label_type' => 'ITEM',
                    'printer_dpi' => 203,
                    'width_mm' => 50.80,
                    'height_mm' => 25.40,
                    'is_default' => true,
                    'is_active' => true,
                    'created_by' => 'System Seed',
                    'zpl_body' => "^XA\n^PW406\n^LL203\n^FO20,16^A0N,26,26^FD{{ITEM_NAME}}^FS\n^FO20,46^A0N,20,20^FDSKU: {{SKU}} | {{UOM}}^FS\n^FO20,76^BY2,2,65^BCN,65,Y,N,N^FD{{BARCODE}}^FS\n^PQ{{COPIES}}\n^XZ",
                ],
                [
                    'template_code' => 'ZPL-LOT-4X2',
                    'template_name' => 'Traceable Batch / Lot & Expiry Sticker (4x2 in)',
                    'label_type' => 'LOT',
                    'printer_dpi' => 203,
                    'width_mm' => 101.60,
                    'height_mm' => 50.80,
                    'is_default' => true,
                    'is_active' => true,
                    'created_by' => 'System Seed',
                    'zpl_body' => "^XA\n^PW812\n^LL406\n^FO24,20^A0N,32,32^FD{{ITEM_NAME}}^FS\n^FO24,62^A0N,24,24^FDSKU: {{SKU}}  QTY: {{QTY}} {{UOM}}^FS\n^FO24,96^A0N,24,24^FDLOT: {{LOT_NUMBER}}  EXP: {{EXPIRY_DATE}}^FS\n^FO24,140^BY2,2,90^BCN,90,Y,N,N^FD{{BARCODE}}^FS\n^FO610,20^BQN,2,5^FDLA,{{LOT_NUMBER}}^FS\n^PQ{{COPIES}}\n^XZ",
                ],
                [
                    'template_code' => 'ZPL-BIN-4X2',
                    'template_name' => 'Warehouse Storage Bin Location Sticker (4x2 in)',
                    'label_type' => 'BIN',
                    'printer_dpi' => 203,
                    'width_mm' => 101.60,
                    'height_mm' => 50.80,
                    'is_default' => true,
                    'is_active' => true,
                    'created_by' => 'System Seed',
                    'zpl_body' => "^XA\n^PW812\n^LL406\n^FO30,24^A0N,26,26^FDWAREHOUSE: {{WAREHOUSE_CODE}}^FS\n^FO30,66^A0N,58,58^FDBIN: {{BIN_CODE}}^FS\n^FO30,148^BY3,2,110^BCN,110,Y,N,N^FD{{BARCODE}}^FS\n^PQ{{COPIES}}\n^XZ",
                ],
            ];

            foreach ($defaults as $tpl) {
                InventoryLabelTemplate::create($tpl);
            }
        }

        return InventoryLabelTemplate::orderBy('label_type')->orderBy('id')->get();
    }

    public function saveLabelTemplate(array $payload, string $actor): InventoryLabelTemplate
    {
        $type = strtoupper(trim((string) ($payload['label_type'] ?? 'ITEM')));
        $code = strtoupper(trim((string) ($payload['template_code'] ?? ('ZPL-' . $type . '-' . rand(100, 999)))));

        $attrs = [
            'template_code' => $code,
            'template_name' => trim((string) ($payload['template_name'] ?? $code)),
            'label_type' => $type,
            'printer_dpi' => max(150, (int) ($payload['printer_dpi'] ?? 203)),
            'width_mm' => round(max(10.0, (float) ($payload['width_mm'] ?? 50.8)), 2),
            'height_mm' => round(max(10.0, (float) ($payload['height_mm'] ?? 25.4)), 2),
            'zpl_body' => trim((string) $payload['zpl_body']),
            'is_default' => (bool) ($payload['is_default'] ?? false),
            'is_active' => array_key_exists('is_active', $payload) ? (bool) $payload['is_active'] : true,
            'created_by' => $actor,
        ];

        if (!empty($payload['id'])) {
            $row = InventoryLabelTemplate::findOrFail((int) $payload['id']);
            $row->update($attrs);
            return $row->fresh();
        }

        return InventoryLabelTemplate::updateOrCreate(['template_code' => $code], $attrs);
    }

    /**
     * Render clean Zebra ZPL II output by substituting label placeholders.
     */
    public function renderZplLabel(string $labelType, array $data, ?int $templateId = null): array
    {
        $this->ensureDefaultTemplates();
        $type = strtoupper(trim($labelType));

        $tpl = $templateId
            ? InventoryLabelTemplate::findOrFail($templateId)
            : InventoryLabelTemplate::where('label_type', $type)
                ->where('is_active', true)
                ->orderByDesc('is_default')
                ->orderBy('id')
                ->firstOrFail();

        $copies = max(1, min(500, (int) ($data['copies'] ?? 1)));
        $sanitize = fn ($v) => str_replace(['^', '~'], '', trim((string) ($v ?? '')));

        $replacements = [
            '{{SKU}}' => $sanitize($data['sku'] ?? ''),
            '{{ITEM_NAME}}' => $sanitize($data['item_name'] ?? ''),
            '{{BARCODE}}' => $sanitize($data['barcode'] ?? ($data['sku'] ?? ($data['bin_code'] ?? ''))),
            '{{LOT_NUMBER}}' => $sanitize($data['lot_number'] ?? ($data['batch_lot_no'] ?? '')),
            '{{EXPIRY_DATE}}' => $sanitize($data['expiry_date'] ?? 'N/A'),
            '{{BIN_CODE}}' => $sanitize($data['bin_code'] ?? ($data['storage_location'] ?? '')),
            '{{WAREHOUSE_CODE}}' => $sanitize($data['warehouse_code'] ?? 'MAIN-WH'),
            '{{QTY}}' => $sanitize($data['qty'] ?? '1'),
            '{{UOM}}' => $sanitize($data['uom'] ?? 'PCS'),
            '{{PRINT_DATE}}' => now()->toDateString(),
            '{{COPIES}}' => (string) $copies,
        ];

        $zpl = str_replace(array_keys($replacements), array_values($replacements), (string) $tpl->zpl_body);
        if (!str_contains($zpl, '^PQ')) {
            $zpl = preg_replace('/\^XZ\s*$/', "^PQ{$copies}\n^XZ", $zpl) ?? $zpl;
        }

        return [
            'template_id' => $tpl->id,
            'template_code' => $tpl->template_code,
            'label_type' => $tpl->label_type,
            'copies' => $copies,
            'zpl' => $zpl,
        ];
    }

    /**
     * Resolve a scanned handheld barcode against Bins, Serials, Item Aliases, or SKUs.
     */
    public function resolveHandheldScan(string $code, ?int $branchId = null): array
    {
        $q = trim($code);
        if ($q === '') {
            throw new DomainException('Scan code cannot be empty.');
        }

        $bin = WarehouseLocation::whereRaw('LOWER(barcode) = ?', [strtolower($q)])
            ->orWhereRaw('LOWER(location_code) = ?', [strtolower($q)])
            ->first();

        if ($bin) {
            return [
                'match_type' => 'BIN',
                'code' => $bin->location_code,
                'location' => [
                    'location_id' => $bin->location_id,
                    'warehouse_id' => $bin->warehouse_id,
                    'location_code' => $bin->location_code,
                    'location_name' => $bin->location_name,
                    'barcode' => $bin->barcode,
                    'is_count_frozen' => (bool) ($bin->is_count_frozen ?? false),
                ],
                'item' => null,
                'serial' => null,
            ];
        }

        $serial = InventorySerialNumber::whereRaw('LOWER(serial_number) = ?', [strtolower($q)])->first();
        if ($serial) {
            $item = InventoryItem::find($serial->inventory_item_id);
            return [
                'match_type' => 'SERIAL',
                'code' => $serial->serial_number,
                'serial' => $serial,
                'item' => $item ? $this->formatItemScan($item, $branchId) : null,
                'location' => null,
            ];
        }

        $alias = ItemBarcode::whereRaw('LOWER(barcode_value) = ?', [strtolower($q)])->first();
        if ($alias) {
            $item = InventoryItem::find($alias->inventory_item_id);
            if ($item) {
                return [
                    'match_type' => 'ITEM_BARCODE',
                    'code' => $q,
                    'barcode_type' => $alias->barcode_type,
                    'item' => $this->formatItemScan($item, $branchId),
                    'serial' => null,
                    'location' => null,
                ];
            }
        }

        $item = InventoryItem::whereRaw('LOWER(barcode) = ?', [strtolower($q)])
            ->orWhereRaw('LOWER(sku) = ?', [strtolower($q)])
            ->first();

        if ($item) {
            return [
                'match_type' => 'ITEM',
                'code' => $q,
                'item' => $this->formatItemScan($item, $branchId),
                'serial' => null,
                'location' => null,
            ];
        }

        throw new DomainException("No Item, Serial, or Bin Location matched scanned barcode [{$q}].");
    }

    /**
     * Execute high-contrast Mobile WMS floor operations:
     * PUTAWAY, QUICK_RECEIVE (+ auto ZPL sticker), QUICK_PICK (expiry & negative guarded), CYCLE_COUNT_SCAN.
     */
    public function executeHandheldAction(array $payload, ?int $companyId, ?int $branchId, ?User $user): array
    {
        $actor = $user?->name ?: 'Mobile Scanner Operator';
        $action = strtoupper(trim((string) ($payload['action'] ?? '')));
        $warehouseId = !empty($payload['warehouse_id']) ? (string) $payload['warehouse_id'] : null;

        $this->governanceService->assertBranchWarehouseAccess($user, $companyId, $branchId, $warehouseId, 'transact');

        if (!in_array($action, ['PUTAWAY', 'QUICK_RECEIVE', 'QUICK_PICK', 'CYCLE_COUNT_SCAN'], true)) {
            throw new DomainException("Unsupported handheld WMS action [{$action}].");
        }

        return DB::transaction(function () use ($action, $payload, $companyId, $branchId, $warehouseId, $actor) {
            $item = !empty($payload['inventory_item_id'])
                ? InventoryItem::lockForUpdate()->findOrFail((int) $payload['inventory_item_id'])
                : InventoryItem::whereRaw('LOWER(sku) = ?', [strtolower(trim((string) ($payload['sku'] ?? '')))])->lockForUpdate()->firstOrFail();

            $now = now();
            $qty = round((float) ($payload['qty'] ?? 0), 4);
            $binCode = !empty($payload['bin_code']) ? trim((string) $payload['bin_code']) : null;
            $lotNo = !empty($payload['batch_lot_no']) ? trim((string) $payload['batch_lot_no']) : null;
            $expiryDate = !empty($payload['expiry_date']) ? $payload['expiry_date'] : null;

            if ($action === 'PUTAWAY') {
                if (!$binCode) {
                    throw new DomainException('Scan or enter a target Bin Location for Putaway.');
                }
                $item->update(['storage_location' => $binCode]);

                StockLedger::create([
                    'transaction_uuid' => (string) Str::uuid(),
                    'branch_id' => $branchId,
                    'sku' => $item->sku,
                    'inventory_item_id' => $item->id,
                    'item_name' => $item->name,
                    'transaction_type' => 'BIN_PUTAWAY',
                    'reference_type' => 'mobile_wms',
                    'reference_no' => 'WMS-PUT-' . $now->format('His'),
                    'before_quantity' => (float) $item->current_stock,
                    'quantity_change' => 0,
                    'after_quantity' => (float) $item->current_stock,
                    'unit_cost' => (float) $item->cost_price,
                    'total_value' => 0,
                    'batch_lot_no' => $lotNo,
                    'storage_location' => $binCode,
                    'performed_by' => $actor,
                    'notes' => "Handheld bin putaway assigned to [{$binCode}].",
                    'created_at' => $now,
                ]);

                return [
                    'action' => 'PUTAWAY',
                    'message' => "{$item->sku} placed in bin [{$binCode}].",
                    'item' => $this->formatItemScan($item->fresh(), $branchId),
                ];
            }

            if ($action === 'CYCLE_COUNT_SCAN') {
                if ($qty < 0) {
                    throw new DomainException('Counted quantity cannot be negative.');
                }
                $sessionId = (int) ($payload['cycle_count_session_id'] ?? 0);
                $line = CycleCountLine::query()
                    ->when($sessionId > 0, fn ($q) => $q->where('cycle_count_session_id', $sessionId))
                    ->where('inventory_item_id', $item->id)
                    ->orderByDesc('id')
                    ->lockForUpdate()
                    ->first();

                if (!$line) {
                    throw new DomainException("No open cycle count line matched SKU [{$item->sku}].");
                }

                $varQty = round($qty - (float) $line->system_qty, 4);
                $line->update([
                    'counted_qty' => $qty,
                    'variance_qty' => $varQty,
                    'variance_value' => round($varQty * (float) $line->unit_cost, 2),
                    'counted_by' => $actor,
                    'counted_at' => $now,
                ]);

                return [
                    'action' => 'CYCLE_COUNT_SCAN',
                    'message' => "Recorded blind count {$qty} {$item->uom} for {$item->sku} (Variance: {$varQty}).",
                    'cycle_count_line' => $line->fresh(),
                ];
            }

            if ($qty <= 0) {
                throw new DomainException('Quantity must be greater than zero.');
            }

            $this->policyService->assertOpenAccountingPeriod($companyId, $now->toDateString());
            $before = (float) $item->current_stock;

            if ($action === 'QUICK_RECEIVE') {
                $after = round($before + $qty, 4);
                $item->current_stock = $after;
                if ($binCode) {
                    $item->storage_location = $binCode;
                }
                $item->save();

                if ($branchId !== null) {
                    $bals = $this->branchStockService->ensureAndLockBalances($branchId, [$item->id], $companyId);
                    /** @var BranchStockBalance $bal */
                    $bal = $bals->get($item->id);
                    if ($bal->wasRecentlyCreated && $before > 0) {
                        $bal->on_hand_qty = $before;
                    }
                    $bal->on_hand_qty = round((float) $bal->on_hand_qty + $qty, 4);
                    $bal->last_movement_at = $now;
                    $bal->save();
                }

                $refNo = 'WMS-RCV-' . $now->format('YmdHis');
                StockLedger::create([
                    'transaction_uuid' => (string) Str::uuid(),
                    'branch_id' => $branchId,
                    'sku' => $item->sku,
                    'inventory_item_id' => $item->id,
                    'item_name' => $item->name,
                    'transaction_type' => 'WMS_HANDHELD_IN',
                    'reference_type' => 'mobile_wms',
                    'reference_no' => $refNo,
                    'before_quantity' => $before,
                    'quantity_change' => $qty,
                    'after_quantity' => $after,
                    'unit_cost' => (float) $item->cost_price,
                    'total_value' => round($qty * (float) $item->cost_price, 2),
                    'batch_lot_no' => $lotNo,
                    'expiry_date' => $expiryDate,
                    'storage_location' => $binCode ?: $item->storage_location,
                    'performed_by' => $actor,
                    'notes' => 'Mobile Handheld Quick Receive.',
                    'created_at' => $now,
                ]);

                $labelType = $lotNo ? 'LOT' : 'ITEM';
                $zpl = $this->renderZplLabel($labelType, [
                    'sku' => $item->sku,
                    'item_name' => $item->name,
                    'barcode' => $item->barcode ?: $item->sku,
                    'lot_number' => $lotNo ?: '',
                    'expiry_date' => $expiryDate ?: 'N/A',
                    'bin_code' => $binCode ?: ($item->storage_location ?: ''),
                    'qty' => $qty,
                    'uom' => $item->uom ?: 'PCS',
                    'copies' => 1,
                ]);

                return [
                    'action' => 'QUICK_RECEIVE',
                    'reference_no' => $refNo,
                    'message' => "Received +{$qty} {$item->uom} of {$item->sku}.",
                    'item' => $this->formatItemScan($item->fresh(), $branchId),
                    'zpl_label' => $zpl,
                ];
            }

            // QUICK_PICK
            if ($lotNo) {
                $this->traceService->assertLotNotExpired($item->sku, $lotNo);
            }

            $bal = null;
            $available = $before;
            if ($branchId !== null) {
                $bals = $this->branchStockService->ensureAndLockBalances($branchId, [$item->id], $companyId);
                $bal = $bals->get($item->id);
                if ($bal->wasRecentlyCreated && $before > 0) {
                    $bal->on_hand_qty = $before;
                    $bal->save();
                }
                $available = max(0.0, round((float) $bal->on_hand_qty - (float) $bal->quarantined_qty - (float) $bal->reserved_qty, 4));
            }

            $this->policyService->assertStockDeductionAllowed($item, $available, $qty, [
                'company_id' => $companyId,
                'warehouse_id' => $warehouseId,
                'lot_number' => $lotNo,
            ]);

            $after = round($before - $qty, 4);
            $item->current_stock = $after;
            $item->save();

            if ($bal) {
                $bal->on_hand_qty = round((float) $bal->on_hand_qty - $qty, 4);
                $bal->last_movement_at = $now;
                $bal->save();
            }

            $refNo = 'WMS-PCK-' . $now->format('YmdHis');
            StockLedger::create([
                'transaction_uuid' => (string) Str::uuid(),
                'branch_id' => $branchId,
                'sku' => $item->sku,
                'inventory_item_id' => $item->id,
                'item_name' => $item->name,
                'transaction_type' => 'WMS_HANDHELD_PICK',
                'reference_type' => 'mobile_wms',
                'reference_no' => $refNo,
                'before_quantity' => $before,
                'quantity_change' => -$qty,
                'after_quantity' => $after,
                'unit_cost' => (float) $item->cost_price,
                'total_value' => round($qty * (float) $item->cost_price, 2),
                'batch_lot_no' => $lotNo,
                'storage_location' => $binCode ?: $item->storage_location,
                'performed_by' => $actor,
                'notes' => 'Mobile Handheld Quick Pick.',
                'created_at' => $now,
            ]);

            return [
                'action' => 'QUICK_PICK',
                'reference_no' => $refNo,
                'message' => "Picked -{$qty} {$item->uom} of {$item->sku}.",
                'item' => $this->formatItemScan($item->fresh(), $branchId),
            ];
        });
    }

    private function formatItemScan(InventoryItem $item, ?int $branchId): array
    {
        $bal = $branchId !== null
            ? BranchStockBalance::where('branch_id', $branchId)->where('inventory_item_id', $item->id)->first()
            : null;
        $onHand = $bal ? (float) $bal->on_hand_qty : (float) $item->current_stock;
        $quar = $bal ? (float) $bal->quarantined_qty : 0.0;
        $resv = $bal ? (float) $bal->reserved_qty : 0.0;

        return [
            'id' => $item->id,
            'sku' => $item->sku,
            'barcode' => $item->barcode,
            'name' => $item->name,
            'uom' => $item->uom ?: 'PCS',
            'storage_location' => $item->storage_location ?: 'Unassigned',
            'on_hand_qty' => $onHand,
            'available_qty' => max(0.0, round($onHand - $quar - $resv, 4)),
        ];
    }
}

