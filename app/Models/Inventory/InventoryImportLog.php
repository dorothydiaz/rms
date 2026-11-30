<?php

declare(strict_types=1);

namespace App\Models\Inventory;

use Illuminate\Database\Eloquent\Model;

class InventoryImportLog extends Model
{
    protected $table = 'inventory_import_logs';

    protected $fillable = [
        'import_uuid',
        'company_id',
        'branch_id',
        'entity_type',
        'file_name',
        'mode',
        'status',
        'total_rows',
        'created_count',
        'updated_count',
        'skipped_count',
        'error_count',
        'error_summary',
        'imported_by',
    ];

    protected $casts = [
        'total_rows' => 'integer',
        'created_count' => 'integer',
        'updated_count' => 'integer',
        'skipped_count' => 'integer',
        'error_count' => 'integer',
        'error_summary' => 'array',
    ];
}

