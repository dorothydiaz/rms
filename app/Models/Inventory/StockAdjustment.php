<?php

declare(strict_types=1);

namespace App\Models\Inventory;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class StockAdjustment extends Model
{
    protected $table = 'stock_adjustments';

    protected $fillable = [
        'adjustment_uuid',
        'adjustment_number',
        'company_id',
        'branch_id',
        'warehouse_id',
        'warehouse_name',
        'adjustment_date',
        'reason_id',
        'reason_code',
        'reason_name',
        'offset_gl_account_id',
        'offset_gl_account_code',
        'offset_gl_account_name',
        'source_cycle_count_id',
        'status',
        'requires_approval',
        'approval_threshold_snapshot',
        'total_lines',
        'total_abs_value',
        'net_value_impact',
        'gl_journal_id',
        'gl_journal_number',
        'reversal_doc_no',
        'notes',
        'created_by',
        'submitted_by',
        'submitted_at',
        'approved_by',
        'approved_at',
        'rejected_reason',
        'posted_by',
        'posted_at',
        'reversed_by',
        'reversed_at',
    ];

    protected $casts = [
        'company_id' => 'integer',
        'branch_id' => 'integer',
        'adjustment_date' => 'date',
        'requires_approval' => 'boolean',
        'approval_threshold_snapshot' => 'decimal:2',
        'total_lines' => 'integer',
        'total_abs_value' => 'decimal:2',
        'net_value_impact' => 'decimal:2',
        'submitted_at' => 'datetime',
        'approved_at' => 'datetime',
        'posted_at' => 'datetime',
        'reversed_at' => 'datetime',
    ];

    public function lines(): HasMany
    {
        return $this->hasMany(StockAdjustmentLine::class, 'stock_adjustment_id');
    }

    public function reason(): BelongsTo
    {
        return $this->belongsTo(StockAdjustmentReason::class, 'reason_id');
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'warehouse_id', 'warehouse_id');
    }
}

