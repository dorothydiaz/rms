<?php

declare(strict_types=1);

namespace App\Models\Inventory;

use Illuminate\Database\Eloquent\Model;

class InventoryPolicy extends Model
{
    protected $table = 'inventory_policies';

    protected $fillable = [
        'company_id',
        'scope_type',
        'scope_id',
        'scope_label',
        'allow_negative_stock',
        'block_lot_serial_negative',
        'negative_fallback_cost_mode',
        'default_valuation_method',
        'gl_posting_mode',
        'enforce_period_lock',
        'enforce_segregation_of_duties',
        'enforce_branch_warehouse_acl',
        'adjustment_approval_threshold',
        'is_active',
        'updated_by',
    ];

    protected $casts = [
        'company_id' => 'integer',
        'allow_negative_stock' => 'boolean',
        'block_lot_serial_negative' => 'boolean',
        'enforce_period_lock' => 'boolean',
        'enforce_segregation_of_duties' => 'boolean',
        'enforce_branch_warehouse_acl' => 'boolean',
        'adjustment_approval_threshold' => 'decimal:2',
        'is_active' => 'boolean',
    ];
}

