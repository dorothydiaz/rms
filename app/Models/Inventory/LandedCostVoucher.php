<?php

declare(strict_types=1);

namespace App\Models\Inventory;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LandedCostVoucher extends Model
{
    protected $table = 'landed_cost_vouchers';

    protected $fillable = [
        'voucher_uuid',
        'voucher_number',
        'company_id',
        'branch_id',
        'goods_receipt_id',
        'grn_number',
        'vendor_bill_ref',
        'allocation_date',
        'allocation_method',
        'freight_cost',
        'customs_cost',
        'insurance_cost',
        'handling_cost',
        'other_cost',
        'total_landed_cost',
        'allocated_to_inventory',
        'allocated_to_cogs',
        'status',
        'gl_journal_id',
        'gl_journal_number',
        'reversal_doc_no',
        'notes',
        'created_by',
        'reversed_by',
        'reversed_at',
    ];

    protected $casts = [
        'company_id' => 'integer',
        'branch_id' => 'integer',
        'allocation_date' => 'date',
        'freight_cost' => 'decimal:2',
        'customs_cost' => 'decimal:2',
        'insurance_cost' => 'decimal:2',
        'handling_cost' => 'decimal:2',
        'other_cost' => 'decimal:2',
        'total_landed_cost' => 'decimal:2',
        'allocated_to_inventory' => 'decimal:2',
        'allocated_to_cogs' => 'decimal:2',
        'reversed_at' => 'datetime',
    ];

    public function receipt(): BelongsTo
    {
        return $this->belongsTo(GoodsReceipt::class, 'goods_receipt_id');
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(LandedCostAllocation::class, 'landed_cost_voucher_id');
    }
}

