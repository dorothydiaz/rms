<?php

declare(strict_types=1);

namespace App\Models\Inventory;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ItemBarcode extends Model
{
    protected $table = 'item_barcodes';

    protected $fillable = [
        'inventory_item_id',
        'barcode_value',
        'barcode_type',
        'uom_code',
        'is_primary',
        'notes',
    ];

    protected $casts = [
        'inventory_item_id' => 'integer',
        'is_primary' => 'boolean',
    ];

    public function item(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class, 'inventory_item_id');
    }
}

