<?php

declare(strict_types=1);

namespace App\Models\Inventory;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class ItemUomConversion extends Model
{
    protected $table = 'uom_conversions';
    protected $primaryKey = 'uom_conversion_id';
    public $incrementing = false;
    protected $keyType = 'string';

    public const CREATED_AT = 'uom_conversion_created_at';
    public const UPDATED_AT = 'uom_conversion_updated_at';

    protected $fillable = [
        'uom_conversion_id',
        'item_id',
        'from_uom_code',
        'to_uom_code',
        'conversion_rate',
        'uom_conversion_is_active',
        'uom_conversion_created_by',
        'uom_conversion_updated_by',
    ];

    protected $casts = [
        'conversion_rate' => 'decimal:6',
        'uom_conversion_is_active' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::creating(function (ItemUomConversion $model) {
            if (empty($model->uom_conversion_id)) {
                $model->uom_conversion_id = (string) Str::uuid();
            }
        });
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class, 'item_id');
    }
}

