<?php

namespace App\Models\Inventory;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BillOfMaterialsOutput extends Model
{
    protected $table = 'bom_outputs';

    protected $fillable = [
        'bill_of_materials_id',
        'output_type',
        'output_item_id',
        'sku',
        'item_name',
        'uom',
        'expected_quantity',
        'cost_allocation_pct',
        'shares_same_recipe',
        'notes',
    ];

    protected $casts = [
        'expected_quantity' => 'decimal:4',
        'cost_allocation_pct' => 'decimal:2',
        'shares_same_recipe' => 'boolean',
    ];

    public function billOfMaterials(): BelongsTo
    {
        return $this->belongsTo(BillOfMaterials::class, 'bill_of_materials_id');
    }

    public function outputItem(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class, 'output_item_id');
    }
}

