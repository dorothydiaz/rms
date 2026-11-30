<?php

declare(strict_types=1);

namespace App\Services\Inventory;

use App\Models\Inventory\BillOfMaterials;
use App\Models\Inventory\InventoryItem;

class KitExplosionService
{
    /**
     * Resolve actual stock deduction targets when shipping a Stock Out line.
     * If the item has an active BOM with `explode_on_sale = true`, returns component deductions
     * instead of deducting the virtual bundle parent.
     *
     * @return array<int, array{
     *     item: InventoryItem,
     *     qty: float,
     *     unit_cost: float,
     *     transaction_type: string,
     *     note_prefix: ?string,
     *     is_kit_component: bool,
     *     bom_code: ?string
     * }>
     */
    public function resolveDispatchDeductions(InventoryItem $item, float $packedQty): array
    {
        $bom = BillOfMaterials::with('items.rawItem')
            ->where('finished_item_id', $item->id)
            ->where('is_active', true)
            ->where('explode_on_sale', true)
            ->first();

        if (!$bom || $bom->items->isEmpty()) {
            return [[
                'item' => $item,
                'qty' => round($packedQty, 4),
                'unit_cost' => (float) ($item->cost_price ?? 0),
                'transaction_type' => 'STOCK_OUT',
                'note_prefix' => null,
                'is_kit_component' => false,
                'bom_code' => null,
            ]];
        }

        $yield = max(0.0001, (float) $bom->yield_quantity);
        $scale = $packedQty / $yield;
        $deductions = [];

        foreach ($bom->items as $bomLine) {
            $compItem = $bomLine->rawItem;
            if (!$compItem) {
                continue;
            }
            $wasteFactor = 1.0 + (max(0.0, (float) $bomLine->waste_percentage) / 100.0);
            $compQty = round($scale * (float) $bomLine->quantity * $wasteFactor, 4);
            if ($compQty <= 0) {
                continue;
            }

            $deductions[] = [
                'item' => $compItem,
                'qty' => $compQty,
                'unit_cost' => (float) ($compItem->cost_price ?? $bomLine->unit_cost ?? 0),
                'transaction_type' => 'KIT_EXPLOSION_OUT',
                'note_prefix' => "Kit Explosion for {$item->sku} ({$bom->bom_code} x {$packedQty})",
                'is_kit_component' => true,
                'bom_code' => $bom->bom_code,
            ];
        }

        if (empty($deductions)) {
            return [[
                'item' => $item,
                'qty' => round($packedQty, 4),
                'unit_cost' => (float) ($item->cost_price ?? 0),
                'transaction_type' => 'STOCK_OUT',
                'note_prefix' => null,
                'is_kit_component' => false,
                'bom_code' => null,
            ]];
        }

        return $deductions;
    }

    public function previewKitExplosion(int $itemId, float $qty = 1.0): array
    {
        $item = InventoryItem::findOrFail($itemId);
        $bom = BillOfMaterials::with('items.rawItem')
            ->where('finished_item_id', $item->id)
            ->where('is_active', true)
            ->where('explode_on_sale', true)
            ->first();

        if (!$bom) {
            return [
                'is_kit' => false,
                'sku' => $item->sku,
                'item_name' => $item->name,
                'components' => [],
            ];
        }

        $rows = $this->resolveDispatchDeductions($item, max(0.01, $qty));

        return [
            'is_kit' => true,
            'sku' => $item->sku,
            'item_name' => $item->name,
            'bom_code' => $bom->bom_code,
            'qty_requested' => $qty,
            'components' => array_map(fn ($r) => [
                'inventory_item_id' => $r['item']->id,
                'sku' => $r['item']->sku,
                'item_name' => $r['item']->name,
                'uom' => $r['item']->uom,
                'deduct_qty' => $r['qty'],
                'available_stock' => (float) $r['item']->current_stock,
                'unit_cost' => $r['unit_cost'],
            ], $rows),
        ];
    }
}

