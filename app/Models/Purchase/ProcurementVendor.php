<?php

namespace App\Models\Purchase;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ProcurementVendor extends Model
{
    protected $table = 'vendor_master';

    protected $fillable = [
        'vendor_code',
        'legal_name',
        'trade_name',
        'category',
        'contact_person',
        'email',
        'phone',
        'address',
        'tax_id',
        'payment_terms',
        'sourcing_channel',
        'profile_meta',
        'is_active',
    ];

    protected $casts = [
        'profile_meta' => 'array',
        'is_active' => 'boolean',
    ];

    public function purchaseOrders(): HasMany
    {
        return $this->hasMany(PurchaseOrder::class, 'vendor_id', 'vendor_code');
    }
}
