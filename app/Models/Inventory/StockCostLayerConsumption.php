<?php

declare(strict_types=1);

namespace App\Models\Inventory;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StockCostLayerConsumption extends Model
{
    protected $table = 'stock_cost_layer_consumptions';

    protected $fillable = [
        'cost_layer_id',
        'inventory_item_id',
        'consuming_doc_type',
        'consuming_doc_id',
        'consuming_doc_no',
        'consumed_qty',
        'unit_cost',
        'total_cost',
        'is_reversed',
        'reversal_doc_no',
    ];

    protected $casts = [
        'cost_layer_id' => 'integer',
        'inventory_item_id' => 'integer',
        'consumed_qty' => 'decimal:4',
        'unit_cost' => 'decimal:4',
        'total_cost' => 'decimal:2',
        'is_reversed' => 'boolean',
    ];

    public function costLayer(): BelongsTo
    {
        return $this->belongsTo(StockCostLayer::class, 'cost_layer_id');
    }
}

