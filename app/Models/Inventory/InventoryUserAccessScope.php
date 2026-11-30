<?php

declare(strict_types=1);

namespace App\Models\Inventory;

use App\Models\Branch;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InventoryUserAccessScope extends Model
{
    protected $table = 'inventory_user_access_scopes';

    protected $fillable = [
        'company_id',
        'user_id',
        'branch_id',
        'warehouse_id',
        'can_view',
        'can_transact',
        'can_approve',
        'can_post_adjustment',
        'is_active',
        'granted_by',
    ];

    protected $casts = [
        'company_id' => 'integer',
        'user_id' => 'integer',
        'branch_id' => 'integer',
        'can_view' => 'boolean',
        'can_transact' => 'boolean',
        'can_approve' => 'boolean',
        'can_post_adjustment' => 'boolean',
        'is_active' => 'boolean',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'branch_id', 'branch_id');
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'warehouse_id', 'warehouse_id');
    }
}

