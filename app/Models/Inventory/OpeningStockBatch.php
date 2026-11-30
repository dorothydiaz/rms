<?php

declare(strict_types=1);

namespace App\Models\Inventory;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class OpeningStockBatch extends Model
{
    protected $table = 'opening_stock_batches';

    protected $fillable = [
        'batch_uuid',
        'batch_number',
        'company_id',
        'branch_id',
        'warehouse_id',
        'warehouse_name',
        'cutover_date',
        'status',
        'offset_gl_account_id',
        'offset_gl_account_code',
        'offset_gl_account_name',
        'gl_journal_id',
        'gl_journal_number',
        'reversal_doc_no',
        'total_lines',
        'total_quantity',
        'total_value',
        'notes',
        'created_by',
        'posted_by',
        'posted_at',
        'reversed_by',
        'reversed_at',
    ];

    protected $casts = [
        'cutover_date' => 'date',
        'posted_at' => 'datetime',
        'reversed_at' => 'datetime',
        'total_lines' => 'integer',
        'total_quantity' => 'decimal:4',
        'total_value' => 'decimal:2',
    ];

    public function lines(): HasMany
    {
        return $this->hasMany(OpeningStockLine::class, 'opening_stock_batch_id');
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'warehouse_id', 'warehouse_id');
    }
}

