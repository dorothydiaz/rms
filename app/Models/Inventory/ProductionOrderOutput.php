<?php

namespace App\Models\Inventory;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductionOrderOutput extends Model
{
    protected $table = 'work_order_outputs';

    protected $primaryKey = 'work_order_output_id';

    public $incrementing = false;

    protected $keyType = 'string';

    const CREATED_AT = 'work_order_output_created_at';

    const UPDATED_AT = 'work_order_output_updated_at';

    protected $fillable = [
        'work_order_output_id',
        'work_order_id',
        'production_order_id',
        'output_item_id',
        'sku',
        'item_name',
        'output_type',
        'grade_label',
        'expected_quantity',
        'output_date',
        'output_quantity',
        'output_scrap_quantity',
        'base_uom_code',
        'produced_lot_number',
        'produced_serial_number',
        'destination_location_id',
        'cost_allocation_pct',
        'salvage_unit_value',
        'salvage_credit_total',
        'disposal_cost',
        'output_unit_cost',
        'allocated_total_cost',
        'disposition',
        'scrap_reason_code',
        'qc_status',
        'qc_metrics',
        'expiry_date',
        'catch_weight_kg',
        'regraded_from_output_id',
        'work_order_output_created_by',
        'work_order_output_updated_by',
    ];

    protected $casts = [
        'expected_quantity' => 'decimal:4',
        'output_quantity' => 'decimal:4',
        'output_scrap_quantity' => 'decimal:4',
        'cost_allocation_pct' => 'decimal:2',
        'salvage_unit_value' => 'decimal:4',
        'salvage_credit_total' => 'decimal:2',
        'disposal_cost' => 'decimal:2',
        'output_unit_cost' => 'decimal:4',
        'allocated_total_cost' => 'decimal:2',
        'catch_weight_kg' => 'decimal:4',
        'output_date' => 'date',
        'expiry_date' => 'date',
        'qc_metrics' => 'array',
    ];

    public function productionOrder(): BelongsTo
    {
        return $this->belongsTo(ProductionOrder::class, 'production_order_id');
    }

    public function outputItem(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class, 'output_item_id');
    }
}

