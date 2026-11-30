<?php

declare(strict_types=1);

namespace App\Models\Inventory;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OpeningStockLine extends Model
{
    protected $table = 'opening_stock_lines';

    protected $fillable = [
        'opening_stock_batch_id',
        'inventory_item_id',
        'sku',
        'item_name',
        'warehouse_id',
        'location_id',
        'location_code',
        'batch_lot_no',
        'serial_no',
        'expiry_date',
        'uom',
        'quantity',
        'unit_cost',
        'total_value',
        'notes',
    ];

    protected $casts = [
        'expiry_date' => 'date',
        'quantity' => 'decimal:4',
        'unit_cost' => 'decimal:4',
        'total_value' => 'decimal:2',
    ];

    public function batch(): BelongsTo
    {
        return $this->belongsTo(OpeningStockBatch::class, 'opening_stock_batch_id');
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

