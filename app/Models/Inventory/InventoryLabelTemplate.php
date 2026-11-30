<?php

declare(strict_types=1);

namespace App\Models\Inventory;

use Illuminate\Database\Eloquent\Model;

class InventoryLabelTemplate extends Model
{
    protected $table = 'inventory_label_templates';

    protected $fillable = [
        'template_code',
        'template_name',
        'label_type',
        'printer_dpi',
        'width_mm',
        'height_mm',
        'zpl_body',
        'is_default',
        'is_active',
        'created_by',
    ];

    protected $casts = [
        'printer_dpi' => 'integer',
        'width_mm' => 'decimal:2',
        'height_mm' => 'decimal:2',
        'is_default' => 'boolean',
        'is_active' => 'boolean',
    ];
}

