<?php

declare(strict_types=1);

namespace App\Models\Inventory;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LandedCostAllocation extends Model
{
    protected $table = 'landed_cost_allocations';

    protected $fillable = [
        'landed_cost_voucher_id',
        'goods_receipt_item_id',
        'inventory_item_id',
        'sku',
        'item_name',
        'basis_value',
        'share_percentage',
        'allocated_amount',
        'inventory_portion',
        'cogs_portion',
        'accepted_base_qty',
        'unit_cost_before',
        'unit_cost_after',
        'cost_layer_id',
    ];

    protected $casts = [
        'basis_value' => 'decimal:4',
        'share_percentage' => 'decimal:4',
        'allocated_amount' => 'decimal:2',
        'inventory_portion' => 'decimal:2',
        'cogs_portion' => 'decimal:2',
        'accepted_base_qty' => 'decimal:4',
        'unit_cost_before' => 'decimal:4',
        'unit_cost_after' => 'decimal:4',
    ];

    public function voucher(): BelongsTo
    {
        return $this->belongsTo(LandedCostVoucher::class, 'landed_cost_voucher_id');
    }

    public function receiptItem(): BelongsTo
    {
        return $this->belongsTo(GoodsReceiptItem::class, 'goods_receipt_item_id');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class, 'inventory_item_id');
    }
}

