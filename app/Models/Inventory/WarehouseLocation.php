<?php

namespace App\Models\Inventory;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WarehouseLocation extends Model
{
    protected $table = 'warehouse_locations';
    protected $primaryKey = 'location_id';
    public $incrementing = false;
    protected $keyType = 'string';

    const CREATED_AT = 'location_created_at';
    const UPDATED_AT = 'location_updated_at';

    protected $fillable = [
        'location_id',
        'warehouse_id',
        'parent_id',
        'location_code',
        'location_name',
        'zone',
        'aisle',
        'rack',
        'shelf',
        'bin',
        'location_type',
        'location_kind',
        'area_type',
        'behavior',
        'barcode',
        'is_pickable',
        'is_receipt_allowed',
        'is_quarantine',
        'is_default',
        'max_weight_capacity',
        'max_volume_capacity',
        'is_count_frozen',
        'frozen_by_cycle_count_id',
        'frozen_at',
        'location_is_active',
        'location_created_by',
        'location_updated_by',
    ];

    protected $casts = [
        'is_default' => 'boolean',
        'is_pickable' => 'boolean',
        'is_receipt_allowed' => 'boolean',
        'is_quarantine' => 'boolean',
        'is_count_frozen' => 'boolean',
        'frozen_at' => 'datetime',
        'location_is_active' => 'boolean',
    ];

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'warehouse_id', 'warehouse_id');
    }
}

