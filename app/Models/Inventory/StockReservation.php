<?php

declare(strict_types=1);

namespace App\Models\Inventory;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StockReservation extends Model
{
    protected $table = 'stock_reservations';

    protected $fillable = [
        'reservation_uuid',
        'reservation_number',
        'company_id',
        'branch_id',
        'warehouse_id',
        'inventory_item_id',
        'sku',
        'item_name',
        'reservation_type',
        'priority',
        'reference_type',
        'reference_id',
        'reference_no',
        'reserved_qty',
        'fulfilled_qty',
        'status',
        'expires_at',
        'reserved_by',
        'released_by',
        'released_at',
        'notes',
    ];

    protected $casts = [
        'company_id' => 'integer',
        'branch_id' => 'integer',
        'priority' => 'integer',
        'reserved_qty' => 'decimal:4',
        'fulfilled_qty' => 'decimal:4',
        'expires_at' => 'datetime',
        'released_at' => 'datetime',
    ];

    public function item(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class, 'inventory_item_id');
    }
}

