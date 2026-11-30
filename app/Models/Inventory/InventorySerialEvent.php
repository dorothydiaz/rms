<?php

declare(strict_types=1);

namespace App\Models\Inventory;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InventorySerialEvent extends Model
{
    protected $table = 'inventory_serial_events';

    public $timestamps = false;

    protected $fillable = [
        'serial_number_id',
        'serial_number',
        'event_type',
        'reference_type',
        'reference_no',
        'branch_id',
        'counterparty',
        'location',
        'performed_by',
        'notes',
        'created_at',
    ];

    protected $casts = [
        'created_at' => 'datetime',
    ];

    public function serialNumber(): BelongsTo
    {
        return $this->belongsTo(InventorySerialNumber::class, 'serial_number_id');
    }
}

