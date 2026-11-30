<?php

declare(strict_types=1);

namespace App\Models\Inventory;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OutboundPickWaveOrder extends Model
{
    protected $table = 'outbound_pick_wave_orders';

    protected $fillable = [
        'outbound_pick_wave_id',
        'stock_out_order_id',
        'order_number',
        'order_status',
    ];

    public function wave(): BelongsTo
    {
        return $this->belongsTo(OutboundPickWave::class, 'outbound_pick_wave_id');
    }

    public function stockOutOrder(): BelongsTo
    {
        return $this->belongsTo(StockOutOrder::class, 'stock_out_order_id');
    }
}

