<?php

namespace App\Models\Inventory;

use App\Models\Branch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Warehouse extends Model
{
    protected $table = 'warehouses';
    protected $primaryKey = 'warehouse_id';
    public $incrementing = false;
    protected $keyType = 'string';

    const CREATED_AT = 'warehouse_created_at';
    const UPDATED_AT = 'warehouse_updated_at';

    protected $fillable = [
        'warehouse_id',
        'warehouse_code',
        'warehouse_name',
        'warehouse_type',
        'company_id',
        'branch_id',
        'warehouse_address_line_1',
        'warehouse_address_line_2',
        'warehouse_city',
        'warehouse_state_province_code',
        'warehouse_postal_code',
        'warehouse_country_code',
        'warehouse_contact_person',
        'warehouse_phone_number',
        'warehouse_email_address',
        'is_temperature_controlled',
        'is_transit_warehouse',
        'is_default',
        'notes',
        'warehouse_is_active',
        'warehouse_created_by',
        'warehouse_updated_by',
    ];

    protected $casts = [
        'is_default' => 'boolean',
        'warehouse_is_active' => 'boolean',
        'is_temperature_controlled' => 'boolean',
        'is_transit_warehouse' => 'boolean',
    ];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'branch_id', 'branch_id');
    }

    public function locations(): HasMany
    {
        return $this->hasMany(WarehouseLocation::class, 'warehouse_id', 'warehouse_id');
    }

    public function movementRoutes(): HasMany
    {
        return $this->hasMany(WarehouseMovementRoute::class, 'warehouse_id', 'warehouse_id');
    }
}

