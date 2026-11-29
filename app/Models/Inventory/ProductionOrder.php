<?php

namespace App\Models\Inventory;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ProductionOrder extends Model
{
    protected $table = 'work_order_header';

    protected $fillable = [
        'company_id',
        'branch_id',
        'production_number',
        'batch_lot_number',
        'finished_item_id',
        'bill_of_materials_id',
        'sku',
        'item_name',
        'uom',
        'status',
        'allocation_method',
        'execution_mode',
        'kitchen_station',
        'work_center',
        'destination_location_id',
        'subcontractor_vendor_id',
        'planned_quantity',
        'actual_quantity',
        'scrap_quantity',
        'scrap_reason',
        'yield_efficiency_percent',
        'total_raw_cost',
        'labor_cost',
        'overhead_cost',
        'byproduct_credit_total',
        'disposal_cost_total',
        'total_production_cost',
        'net_production_cost',
        'unit_production_cost',
        'production_date',
        'expiry_date',
        'produced_by',
        'verified_by',
        'proceed_with_shortage',
        'shortage_notes',
        'quality_notes',
        'qc_hold_required',
        'qc_status',
        'qc_released_at',
        'qc_released_by',
        'qc_metrics',
        'downtime_minutes',
        'downtime_reason',
        'variance_summary',
    ];

    protected $casts = [
        'planned_quantity' => 'decimal:2',
        'actual_quantity' => 'decimal:2',
        'scrap_quantity' => 'decimal:4',
        'yield_efficiency_percent' => 'decimal:2',
        'total_raw_cost' => 'decimal:2',
        'labor_cost' => 'decimal:2',
        'overhead_cost' => 'decimal:2',
        'byproduct_credit_total' => 'decimal:2',
        'disposal_cost_total' => 'decimal:2',
        'total_production_cost' => 'decimal:2',
        'net_production_cost' => 'decimal:2',
        'unit_production_cost' => 'decimal:4',
        'production_date' => 'date',
        'expiry_date' => 'date',
        'proceed_with_shortage' => 'boolean',
        'qc_hold_required' => 'boolean',
        'qc_released_at' => 'datetime',
        'qc_metrics' => 'array',
        'downtime_minutes' => 'integer',
        'variance_summary' => 'array',
    ];

    public function finishedItem(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class, 'finished_item_id');
    }

    public function billOfMaterials(): BelongsTo
    {
        return $this->belongsTo(BillOfMaterials::class, 'bill_of_materials_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(ProductionOrderItem::class, 'production_order_id');
    }

    public function outputs(): HasMany
    {
        return $this->hasMany(ProductionOrderOutput::class, 'production_order_id');
    }
}
