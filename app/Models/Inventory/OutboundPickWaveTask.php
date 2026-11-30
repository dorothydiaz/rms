<?php

declare(strict_types=1);

namespace App\Models\Inventory;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OutboundPickWaveTask extends Model
{
    protected $table = 'outbound_pick_wave_tasks';

    protected $fillable = [
        'outbound_pick_wave_id',
        'inventory_item_id',
        'sku',
        'item_name',
        'uom',
        'storage_location',
        'requested_qty',
        'picked_qty',
        'status',
        'source_order_ids',
        'picked_by',
        'picked_at',
    ];

    protected $casts = [
        'requested_qty' => 'decimal:4',
        'picked_qty' => 'decimal:4',
        'source_order_ids' => 'array',
        'picked_at' => 'datetime',
    ];

    public function wave(): BelongsTo
    {
        return $this->belongsTo(OutboundPickWave::class, 'outbound_pick_wave_id');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class, 'inventory_item_id');
    }
}

