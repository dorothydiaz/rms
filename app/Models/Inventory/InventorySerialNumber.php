<?php

declare(strict_types=1);

namespace App\Models\Inventory;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class InventorySerialNumber extends Model
{
    protected $table = 'inventory_serial_numbers';

    protected $fillable = [
        'serial_uuid',
        'serial_number',
        'company_id',
        'branch_id',
        'warehouse_id',
        'inventory_item_id',
        'sku',
        'item_name',
        'batch_lot_no',
        'expiry_date',
        'unit_cost',
        'status',
        'storage_location',
        'vendor_name',
        'source_po_number',
        'source_grn_number',
        'production_batch_no',
        'last_transfer_no',
        'last_stock_out_no',
        'customer_name',
        'recall_flag',
        'recall_reason',
        'recalled_at',
        'notes',
    ];

    protected $casts = [
        'expiry_date' => 'date',
        'unit_cost' => 'decimal:4',
        'recall_flag' => 'boolean',
        'recalled_at' => 'datetime',
    ];

    public function events(): HasMany
    {
        return $this->hasMany(InventorySerialEvent::class, 'serial_number_id');
    }

    public function inventoryItem(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class, 'inventory_item_id');
    }
}

