<?php

namespace App\Models\Inventory;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class InventoryCategory extends Model
{
    protected $table = 'item_categories';

    protected $fillable = [
        'name',
        'parent_name',
        'level',
        'icon',
        'slug',
        'code',
        'description',
        'badge_color',
        'is_active',
        'default_valuation_method',
        'default_gl_inventory_account_id',
        'default_gl_cogs_account_id',
        'default_gl_revenue_account_id',
    ];

    protected $casts = [
        'level' => 'integer',
        'is_active' => 'boolean',
    ];

    public function items(): HasMany
    {
        return $this->hasMany(InventoryItem::class, 'category', 'name');
    }
}
