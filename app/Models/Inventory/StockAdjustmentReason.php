<?php

declare(strict_types=1);

namespace App\Models\Inventory;

use Illuminate\Database\Eloquent\Model;

class StockAdjustmentReason extends Model
{
    protected $table = 'stock_adjustment_reasons';

    protected $fillable = [
        'company_id',
        'reason_code',
        'reason_name',
        'direction_mode',
        'gl_account_id',
        'gl_account_code',
        'gl_account_name',
        'requires_notes',
        'is_system',
        'is_active',
    ];

    protected $casts = [
        'company_id' => 'integer',
        'requires_notes' => 'boolean',
        'is_system' => 'boolean',
        'is_active' => 'boolean',
    ];
}

