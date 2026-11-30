<?php

declare(strict_types=1);

namespace App\Models\Inventory;

use App\Models\Purchase\ProcurementVendor;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VendorPriceList extends Model
{
    protected $table = 'vendor_price_lists';

    protected $fillable = [
        'vendor_id',
        'vendor_code',
        'vendor_name',
        'inventory_item_id',
        'sku',
        'uom',
        'unit_price',
        'price_tiers',
        'currency_code',
        'moq',
        'lead_time_days',
        'lead_time_std_days',
        'rank_priority',
        'effective_from',
        'effective_to',
        'is_active',
        'notes',
    ];

    protected $casts = [
        'unit_price' => 'decimal:4',
        'price_tiers' => 'array',
        'moq' => 'decimal:4',
        'lead_time_days' => 'integer',
        'lead_time_std_days' => 'decimal:2',
        'rank_priority' => 'integer',
        'effective_from' => 'date',
        'effective_to' => 'date',
        'is_active' => 'boolean',
    ];

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(ProcurementVendor::class, 'vendor_id');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class, 'inventory_item_id');
    }
}

