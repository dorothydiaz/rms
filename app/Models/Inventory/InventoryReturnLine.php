<?php

declare(strict_types=1);

namespace App\Models\Inventory;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InventoryReturnLine extends Model
{
    protected $table = 'inventory_return_lines';

    protected $fillable = [
        'inventory_return_id',
        'inventory_item_id',
        'sku',
        'item_name',
        'uom',
        'return_qty',
        'unit_cost',
        'unit_credit_price',
        'line_total',
        'batch_lot_no',
        'serial_number',
        'expiry_date',
        'disposition',
        'qc_notes',
        'destination_bin',
        'inspected_qty',
    ];

    protected $casts = [
        'return_qty' => 'decimal:4',
        'unit_cost' => 'decimal:4',
        'unit_credit_price' => 'decimal:4',
        'line_total' => 'decimal:2',
        'expiry_date' => 'date',
        'inspected_qty' => 'decimal:4',
    ];

    public function inventoryReturn(): BelongsTo
    {
        return $this->belongsTo(InventoryReturn::class, 'inventory_return_id');
    }

    public function inventoryItem(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class, 'inventory_item_id');
    }
}

