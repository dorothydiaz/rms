<?php

declare(strict_types=1);

namespace App\Models\Inventory;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class StockCostLayer extends Model
{
    protected $table = 'stock_cost_layers';

    protected $fillable = [
        'company_id',
        'branch_id',
        'warehouse_id',
        'location_id',
        'inventory_item_id',
        'sku',
        'valuation_method',
        'source_doc_type',
        'source_doc_id',
        'source_doc_no',
        'lot_number',
        'received_at',
        'initial_qty',
        'remaining_qty',
        'unit_cost',
        'total_initial_value',
        'is_negative_deficit',
        'is_closed',
        'notes',
    ];

    protected $casts = [
        'company_id' => 'integer',
        'branch_id' => 'integer',
        'inventory_item_id' => 'integer',
        'received_at' => 'datetime',
        'initial_qty' => 'decimal:4',
        'remaining_qty' => 'decimal:4',
        'unit_cost' => 'decimal:4',
        'total_initial_value' => 'decimal:2',
        'is_negative_deficit' => 'boolean',
        'is_closed' => 'boolean',
    ];

    public function item(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class, 'inventory_item_id');
    }

    public function consumptions(): HasMany
    {
        return $this->hasMany(StockCostLayerConsumption::class, 'cost_layer_id');
    }
}

