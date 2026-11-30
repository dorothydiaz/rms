<?php

declare(strict_types=1);

namespace App\Models\Inventory;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class InventoryReturn extends Model
{
    protected $table = 'inventory_returns';

    protected $fillable = [
        'return_uuid',
        'return_number',
        'return_type',
        'status',
        'company_id',
        'branch_id',
        'warehouse_id',
        'customer_id',
        'customer_name',
        'sales_order_id',
        'sales_invoice_id',
        'invoice_number',
        'vendor_id',
        'vendor_code',
        'vendor_name',
        'purchase_order_id',
        'goods_receipt_id',
        'grn_number',
        'total_qty',
        'total_cost_value',
        'total_credit_debit_amount',
        'accounting_memo_id',
        'accounting_memo_number',
        'journal_id',
        'reason_summary',
        'notes',
        'created_by',
        'inspected_by',
        'inspected_at',
        'posted_by',
        'posted_at',
    ];

    protected $casts = [
        'total_qty' => 'decimal:4',
        'total_cost_value' => 'decimal:2',
        'total_credit_debit_amount' => 'decimal:2',
        'inspected_at' => 'datetime',
        'posted_at' => 'datetime',
    ];

    public function lines(): HasMany
    {
        return $this->hasMany(InventoryReturnLine::class, 'inventory_return_id');
    }
}

