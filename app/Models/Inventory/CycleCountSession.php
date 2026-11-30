<?php

declare(strict_types=1);

namespace App\Models\Inventory;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CycleCountSession extends Model
{
    protected $table = 'cycle_count_sessions';

    protected $fillable = [
        'session_uuid',
        'count_number',
        'company_id',
        'branch_id',
        'warehouse_id',
        'warehouse_name',
        'count_date',
        'count_type',
        'abc_filter',
        'is_blind_count',
        'freeze_inventory',
        'status',
        'frozen_location_ids',
        'generated_adjustment_id',
        'generated_adjustment_no',
        'total_items',
        'counted_items',
        'variance_items',
        'total_variance_value',
        'notes',
        'created_by',
        'started_by',
        'started_at',
        'submitted_by',
        'submitted_at',
        'approved_by',
        'approved_at',
    ];

    protected $casts = [
        'company_id' => 'integer',
        'branch_id' => 'integer',
        'count_date' => 'date',
        'is_blind_count' => 'boolean',
        'freeze_inventory' => 'boolean',
        'frozen_location_ids' => 'array',
        'total_items' => 'integer',
        'counted_items' => 'integer',
        'variance_items' => 'integer',
        'total_variance_value' => 'decimal:2',
        'started_at' => 'datetime',
        'submitted_at' => 'datetime',
        'approved_at' => 'datetime',
    ];

    public function lines(): HasMany
    {
        return $this->hasMany(CycleCountLine::class, 'cycle_count_session_id');
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'warehouse_id', 'warehouse_id');
    }

    public function generatedAdjustment(): BelongsTo
    {
        return $this->belongsTo(StockAdjustment::class, 'generated_adjustment_id');
    }
}

