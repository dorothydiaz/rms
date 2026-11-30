<?php

declare(strict_types=1);

namespace App\Models\Inventory;

use Illuminate\Database\Eloquent\Model;

class InventoryDocumentReversal extends Model
{
    protected $table = 'inventory_document_reversals';

    protected $fillable = [
        'company_id',
        'branch_id',
        'original_doc_type',
        'original_doc_id',
        'original_doc_no',
        'reversal_doc_no',
        'reversal_date',
        'reversal_reason',
        'total_qty_reversed',
        'total_value_reversed',
        'journal_id',
        'reversed_by',
        'reversed_at',
    ];

    protected $casts = [
        'company_id' => 'integer',
        'branch_id' => 'integer',
        'reversal_date' => 'date:Y-m-d',
        'total_qty_reversed' => 'decimal:4',
        'total_value_reversed' => 'decimal:2',
        'reversed_at' => 'datetime',
    ];
}

