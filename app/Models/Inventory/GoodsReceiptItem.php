<?php

namespace App\Models\Inventory;

use App\Models\Purchase\PurchaseOrderItem;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GoodsReceiptItem extends Model
{
    protected $table = 'stock_in_lines';

    protected $fillable = [
        'goods_receipt_id',
        'purchase_order_item_id',
        'sku',
        'item_name',
        'uom',
        'purchasing_uom',
        'uom_multiplier',
        'received_qty',
        'accepted_qty',
        'rejected_qty',
        'rejection_reason',
        'quarantine_location',
        'base_qty',
        'unit_cost',
        'total_cost',
        'lot_number',
        'expiry_date',
        'notes',
        'putaway_location_id',
        'putaway_location_code',
        'putaway_rule_id',
        'allocated_landed_cost',
        'effective_landed_unit_cost',
        'weight_kg',
        'volume_cbm',
    ];

    protected $casts = [
        'uom_multiplier' => 'decimal:4',
        'received_qty' => 'decimal:4',
        'accepted_qty' => 'decimal:4',
        'rejected_qty' => 'decimal:4',
        'base_qty' => 'decimal:4',
        'unit_cost' => 'decimal:2',
        'total_cost' => 'decimal:2',
        'allocated_landed_cost' => 'decimal:2',
        'effective_landed_unit_cost' => 'decimal:4',
        'weight_kg' => 'decimal:4',
        'volume_cbm' => 'decimal:4',
        'expiry_date' => 'date',
    ];

    public function receipt(): BelongsTo
    {
        return $this->belongsTo(GoodsReceipt::class, 'goods_receipt_id');
    }

    public function poItem(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrderItem::class, 'purchase_order_item_id');
    }

    public function putawayRule(): BelongsTo
    {
        return $this->belongsTo(PutawayRule::class, 'putaway_rule_id');
    }
}
