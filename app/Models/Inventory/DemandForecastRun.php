<?php

declare(strict_types=1);

namespace App\Models\Inventory;

use Illuminate\Database\Eloquent\Model;

class DemandForecastRun extends Model
{
    protected $table = 'demand_forecast_runs';

    protected $fillable = [
        'run_uuid',
        'run_number',
        'company_id',
        'branch_id',
        'lookback_days',
        'horizon_days',
        'service_level_z',
        'seasonality_factor',
        'total_skus_analyzed',
        'total_suggested_purchase_value',
        'bom_raw_materials_count',
        'summary_json',
        'created_by',
    ];

    protected $casts = [
        'lookback_days' => 'integer',
        'horizon_days' => 'integer',
        'service_level_z' => 'decimal:3',
        'seasonality_factor' => 'decimal:3',
        'total_skus_analyzed' => 'integer',
        'total_suggested_purchase_value' => 'decimal:2',
        'bom_raw_materials_count' => 'integer',
        'summary_json' => 'array',
    ];
}

