<?php

declare(strict_types=1);

namespace App\Models\Inventory;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CycleCountLine extends Model
{
    protected $table = 'cycle_count_lines';

    protected $fillable = [
        'cycle_count_session_id',
        'inventory_item_id',
        'sku',
        'item_name',
        'abc_class',
        'location_id',
        'location_code',
        'batch_lot_no',
        'uom',
        'system_qty',
        'counted_qty',
        'variance_qty',
        'unit_cost',
        'variance_value',
        'counted_by',
        'counted_at',
        'notes',
    ];

    protected $casts = [
        'system_qty' => 'decimal:4',
        'counted_qty' => 'decimal:4',
        'variance_qty' => 'decimal:4',
        'unit_cost' => 'decimal:4',
        'variance_value' => 'decimal:2',
        'counted_at' => 'datetime',
    ];

    public function session(): BelongsTo
    {
        return $this->belongsTo(CycleCountSession::class, 'cycle_count_session_id');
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

