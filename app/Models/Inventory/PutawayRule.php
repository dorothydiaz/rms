<?php

declare(strict_types=1);

namespace App\Models\Inventory;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PutawayRule extends Model
{
    protected $table = 'putaway_rules';

    protected $fillable = [
        'company_id',
        'warehouse_id',
        'rule_name',
        'priority',
        'match_category',
        'match_inventory_class',
        'match_item_id',
        'requires_cold_chain',
        'hazard_class',
        'target_location_id',
        'target_location_code',
        'target_location_name',
        'is_active',
        'notes',
    ];

    protected $casts = [
        'company_id' => 'integer',
        'priority' => 'integer',
        'match_item_id' => 'integer',
        'requires_cold_chain' => 'boolean',
        'is_active' => 'boolean',
    ];

    public function targetLocation(): BelongsTo
    {
        return $this->belongsTo(WarehouseLocation::class, 'target_location_id', 'location_id');
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'warehouse_id', 'warehouse_id');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class, 'match_item_id');
    }
}

