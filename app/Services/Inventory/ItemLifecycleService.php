<?php

declare(strict_types=1);

namespace App\Services\Inventory;

use App\Models\Accounting\ChartOfAccount;
use App\Models\Inventory\BillOfMaterialsItem;
use App\Models\Inventory\GoodsReceiptItem;
use App\Models\Inventory\InventoryCategory;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\ItemBarcode;
use App\Models\Inventory\ProductionOrderItem;
use App\Models\Inventory\StockLedger;
use App\Models\Inventory\StockOutOrderItem;
use DomainException;

class ItemLifecycleService
{
    public const CLASSES = [
        'RAW_MATERIAL',
        'WIP',
        'FINISHED_GOOD',
        'CONSUMABLE',
        'SERVICE',
    ];

    public const STATUSES = [
        'ACTIVE',
        'BLOCKED',
        'DISCONTINUED',
        'OBSOLETE',
    ];

    /**
     * Never hard-delete an item with transaction, receipt, dispatch, BOM, or production history.
     */
    public function assertDeletable(InventoryItem $item): void
    {
        $hasHistory = StockLedger::where('inventory_item_id', $item->id)->exists()
            || ProductionOrderItem::where('raw_item_id', $item->id)->exists()
            || BillOfMaterialsItem::where('raw_item_id', $item->id)->exists()
            || GoodsReceiptItem::where('sku', $item->sku)->exists()
            || StockOutOrderItem::where('inventory_item_id', $item->id)->exists();

        if ($hasHistory) {
            throw new DomainException(
                "Item [{$item->sku}] has ledger or operational transaction history and cannot be deleted. Set its lifecycle status to DISCONTINUED or OBSOLETE instead."
            );
        }
    }

    /**
     * Transition an item between lifecycle states with strict stock/flag invariants.
     */
    public function transitionStatus(InventoryItem $item, string $targetStatus, array $flags = []): InventoryItem
    {
        $status = strtoupper(trim($targetStatus));
        if (!in_array($status, self::STATUSES, true)) {
            throw new \InvalidArgumentException("Unsupported item lifecycle status [{$targetStatus}].");
        }

        if ($status === 'OBSOLETE') {
            if (abs((float) $item->current_stock) > 0.0001) {
                throw new DomainException(
                    "Cannot mark SKU [{$item->sku}] as OBSOLETE while {$item->current_stock} {$item->uom} stock remains on hand. Sell off, consume, or write off remaining stock first."
                );
            }
            $item->update([
                'lifecycle_status' => 'OBSOLETE',
                'is_active' => false,
                'block_purchasing' => true,
                'block_sales' => true,
                'block_movements' => true,
            ]);
            return $item->fresh();
        }

        if ($status === 'DISCONTINUED') {
            $item->update([
                'lifecycle_status' => 'DISCONTINUED',
                'is_active' => true,
                'block_purchasing' => true,
                'block_sales' => false,
                'block_movements' => false,
            ]);
            return $item->fresh();
        }

        if ($status === 'BLOCKED') {
            $item->update([
                'lifecycle_status' => 'BLOCKED',
                'is_active' => true,
                'block_purchasing' => array_key_exists('block_purchasing', $flags) ? (bool) $flags['block_purchasing'] : true,
                'block_sales' => array_key_exists('block_sales', $flags) ? (bool) $flags['block_sales'] : true,
                'block_movements' => array_key_exists('block_movements', $flags) ? (bool) $flags['block_movements'] : true,
            ]);
            return $item->fresh();
        }

        $item->update([
            'lifecycle_status' => 'ACTIVE',
            'is_active' => true,
            'block_purchasing' => false,
            'block_sales' => false,
            'block_movements' => false,
        ]);

        return $item->fresh();
    }

    /**
     * Enforce operational guards for PURCHASING, MANUFACTURING, SALES, or MOVEMENT.
     */
    public function assertOperationAllowed(InventoryItem $item, string $operation): void
    {
        $op = strtoupper(trim($operation));
        $status = strtoupper((string) ($item->lifecycle_status ?? 'ACTIVE'));

        if ($status === 'OBSOLETE') {
            throw new DomainException("Item [{$item->sku}] is OBSOLETE / Archived and cannot be used in {$op}.");
        }

        if ($status === 'DISCONTINUED' && in_array($op, ['PURCHASING', 'MANUFACTURING'], true)) {
            throw new DomainException("Item [{$item->sku}] is DISCONTINUED / Phase-Out: {$op} is blocked (Sales sell-off only).");
        }

        if ($op === 'PURCHASING' && $item->block_purchasing) {
            throw new DomainException("Purchasing is currently BLOCKED for item [{$item->sku}].");
        }
        if ($op === 'SALES' && $item->block_sales) {
            throw new DomainException("Sales dispatch is currently BLOCKED for item [{$item->sku}].");
        }
        if (in_array($op, ['MOVEMENT', 'MANUFACTURING'], true) && $item->block_movements) {
            throw new DomainException("Inventory movements are currently BLOCKED for item [{$item->sku}].");
        }
    }

    /**
     * Resolve effective GL account IDs using: Item Override -> Category Default -> Company COA System Role.
     */
    public function resolveEffectiveGlAccounts(InventoryItem $item, ?int $companyId = null): array
    {
        $category = InventoryCategory::where('name', $item->category)->first();

        $systemByRole = [];
        if ($companyId !== null) {
            $systemByRole = ChartOfAccount::where('company_id', (string) $companyId)
                ->whereIn('system_role', ['INVENTORY_ASSET', 'COGS', 'SALES_REVENUE', 'PURCHASE_PRICE_VARIANCE', 'GAIN_LOSS_DISPOSAL'])
                ->where('is_active', true)
                ->get()
                ->keyBy(fn ($a) => strtoupper((string) $a->system_role));
        }

        return [
            'inventory_asset' => $item->gl_inventory_account_id
                ?: ($category?->default_gl_inventory_account_id ?: ($systemByRole['INVENTORY_ASSET']->account_id ?? null)),
            'cogs' => $item->gl_cogs_account_id
                ?: ($category?->default_gl_cogs_account_id ?: ($systemByRole['COGS']->account_id ?? null)),
            'sales_revenue' => $item->gl_revenue_account_id
                ?: ($category?->default_gl_revenue_account_id ?: ($systemByRole['SALES_REVENUE']->account_id ?? null)),
            'price_variance' => $item->gl_variance_account_id
                ?: ($systemByRole['PURCHASE_PRICE_VARIANCE']->account_id ?? null),
            'scrap_expense' => $item->gl_scrap_account_id
                ?: ($systemByRole['GAIN_LOSS_DISPOSAL']->account_id ?? null),
            'valuation_method' => strtoupper((string) ($category?->default_valuation_method ?: 'WEIGHTED_AVERAGE')),
        ];
    }

    /**
     * Lookup an item by secondary barcode/RFID in item_barcodes, falling back to primary barcode or SKU.
     */
    public function lookupByBarcode(string $code): ?array
    {
        $clean = trim($code);
        if ($clean === '') {
            return null;
        }

        $mapped = ItemBarcode::with('item')
            ->where('barcode_value', $clean)
            ->first();

        if ($mapped && $mapped->item) {
            return [
                'item' => $mapped->item,
                'matched_by' => 'ITEM_BARCODE',
                'barcode_type' => $mapped->barcode_type,
                'uom_code' => $mapped->uom_code ?: $mapped->item->uom,
            ];
        }

        $direct = InventoryItem::where('barcode', $clean)
            ->orWhere('sku', $clean)
            ->first();

        if ($direct) {
            return [
                'item' => $direct,
                'matched_by' => $direct->barcode === $clean ? 'PRIMARY_BARCODE' : 'SKU',
                'barcode_type' => 'INTERNAL',
                'uom_code' => $direct->uom,
            ];
        }

        return null;
    }
}

