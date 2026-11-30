<?php

declare(strict_types=1);

namespace App\Models\Inventory;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StockAdjustmentLine extends Model
{
    protected $table = 'stock_adjustment_items';

    protected $fillable = [
        'stock_adjustment_id',
        'inventory_item_id',
        'sku',
        'item_name',
        'location_id',
        'location_code',
        'batch_lot_no',
        'uom',
        'system_qty_snapshot',
        'qty_delta',
        'unit_cost',
        'total_value',
        'line_reason_note',
    ];

    protected $casts = [
        'system_qty_snapshot' => 'decimal:4',
        'qty_delta' => 'decimal:4',
        'unit_cost' => 'decimal:4',
        'total_value' => 'decimal:2',
    ];

    public function adjustment(): BelongsTo
    {
        return $this->belongsTo(StockAdjustment::class, 'stock_adjustment_id');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class, 'inventory_item_id');
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(WarehouseLocation::class, 'location_id', 'location_id');
    }
}
