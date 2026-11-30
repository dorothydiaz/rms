<?php

declare(strict_types=1);

namespace App\Models\Inventory;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class OutboundPickWave extends Model
{
    protected $table = 'outbound_pick_waves';

    protected $fillable = [
        'wave_uuid',
        'wave_number',
        'company_id',
        'branch_id',
        'warehouse_id',
        'wave_name',
        'pick_strategy',
        'assigned_picker',
        'status',
        'total_orders',
        'total_lines',
        'total_requested_qty',
        'total_picked_qty',
        'released_at',
        'completed_at',
        'created_by',
        'notes',
    ];

    protected $casts = [
        'company_id' => 'integer',
        'branch_id' => 'integer',
        'total_orders' => 'integer',
        'total_lines' => 'integer',
        'total_requested_qty' => 'decimal:4',
        'total_picked_qty' => 'decimal:4',
        'released_at' => 'datetime',
        'completed_at' => 'datetime',
    ];

    public function waveOrders(): HasMany
    {
        return $this->hasMany(OutboundPickWaveOrder::class, 'outbound_pick_wave_id');
    }

    public function tasks(): HasMany
    {
        return $this->hasMany(OutboundPickWaveTask::class, 'outbound_pick_wave_id');
    }
}

