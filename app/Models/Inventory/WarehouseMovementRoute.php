<?php

namespace App\Models\Inventory;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WarehouseMovementRoute extends Model
{
    protected $table = 'warehouse_movement_routes';
    protected $primaryKey = 'id';
    public $incrementing = false;
    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'code',
        'name',
        'warehouse_id',
        'branch_id',
        'company_id',
        'operation_kind',
        'stock_effect',
        'route_preset',
        'steps',
        'categories',
        'is_default',
        'is_active',
    ];

    protected $casts = [
        'steps' => 'array',
        'categories' => 'array',
        'is_default' => 'boolean',
        'is_active' => 'boolean',
    ];

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'warehouse_id', 'warehouse_id');
    }
}

