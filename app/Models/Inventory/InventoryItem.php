<?php

namespace App\Models\Inventory;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class InventoryItem extends Model
{
    protected $table = 'item_master';

    protected $fillable = [
        'sku',
        'barcode',
        'name',
        'category',
        'description',
        'uom',
        'cost_price',
        'selling_price',
        'current_stock',
        'min_stock',
        'max_stock',
        'storage_location',
        'metadata',
        'is_active',
        'inventory_class',
        'lifecycle_status',
        'block_purchasing',
        'block_sales',
        'block_movements',
        'gl_inventory_account_id',
        'gl_cogs_account_id',
        'gl_revenue_account_id',
        'gl_variance_account_id',
        'gl_scrap_account_id',
        'abc_class',
        'abc_last_computed_at',
    ];

    protected $casts = [
        'cost_price' => 'decimal:2',
        'selling_price' => 'decimal:2',
        'current_stock' => 'decimal:2',
        'min_stock' => 'decimal:2',
        'max_stock' => 'decimal:2',
        'metadata' => 'array',
        'is_active' => 'boolean',
        'block_purchasing' => 'boolean',
        'block_sales' => 'boolean',
        'block_movements' => 'boolean',
        'abc_last_computed_at' => 'datetime',
    ];

    public function ledgerEntries(): HasMany
    {
        return $this->hasMany(StockLedger::class, 'inventory_item_id');
    }

    public function latestLedger()
    {
        return $this->hasOne(StockLedger::class, 'inventory_item_id')->latestOfMany('id');
    }

    public function billOfMaterials()
    {
        return $this->hasOne(BillOfMaterials::class, 'finished_item_id');
    }

    public function productionOrders(): HasMany
    {
        return $this->hasMany(ProductionOrder::class, 'finished_item_id');
    }

    public function wasteItems(): HasMany
    {
        return $this->hasMany(WasteRecordItem::class, 'inventory_item_id');
    }

    public function barcodes(): HasMany
    {
        return $this->hasMany(ItemBarcode::class, 'inventory_item_id');
    }

    public function uomOverrides(): HasMany
    {
        return $this->hasMany(ItemUomConversion::class, 'item_id');
    }
}
