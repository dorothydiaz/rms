<?php

declare(strict_types=1);

namespace App\Services\Inventory;

use App\Models\Accounting\AcctFiscalPeriod;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\InventoryPolicy;
use App\Models\Inventory\StockLedger;
use Carbon\Carbon;
use DomainException;

class InventoryPolicyService
{
    public const DEFAULTS = [
        'allow_negative_stock' => false,
        'block_lot_serial_negative' => true,
        'negative_fallback_cost_mode' => 'WEIGHTED_AVG',
        'default_valuation_method' => 'WEIGHTED_AVERAGE',
        'gl_posting_mode' => 'AUTO_POST',
        'enforce_period_lock' => true,
        'enforce_segregation_of_duties' => false,
        'enforce_branch_warehouse_acl' => false,
        'adjustment_approval_threshold' => 5000.00,
    ];

    /**
     * Resolve effective inventory policy using precedence:
     * BIN > WAREHOUSE > CATEGORY > GLOBAL > DEFAULTS
     */
    public function resolvePolicy(
        ?int $companyId = null,
        ?string $warehouseId = null,
        ?string $binId = null,
        ?string $category = null
    ): array {
        $rows = InventoryPolicy::query()
            ->where('is_active', true)
            ->where(function ($q) use ($companyId) {
                $q->whereNull('company_id');
                if ($companyId !== null) {
                    $q->orWhere('company_id', $companyId);
                }
            })
            ->orderByRaw('CASE WHEN company_id IS NULL THEN 0 ELSE 1 END ASC')
            ->get();

        $effective = self::DEFAULTS;
        $appliedScope = 'SYSTEM_DEFAULT';

        // Lowest to highest precedence
        $layers = [
            ['type' => 'GLOBAL', 'id' => null],
            ['type' => 'CATEGORY', 'id' => $category ? strtoupper(trim($category)) : '__NONE__'],
            ['type' => 'WAREHOUSE', 'id' => $warehouseId ? trim($warehouseId) : '__NONE__'],
            ['type' => 'BIN', 'id' => $binId ? trim($binId) : '__NONE__'],
        ];

        foreach ($layers as $layer) {
            $match = $rows->filter(function (InventoryPolicy $p) use ($layer) {
                if (strtoupper((string) $p->scope_type) !== $layer['type']) {
                    return false;
                }
                if ($layer['type'] === 'GLOBAL') {
                    return true;
                }
                return strcasecmp((string) ($p->scope_id ?? ''), (string) $layer['id']) === 0;
            })->sortByDesc(fn (InventoryPolicy $p) => $p->company_id !== null ? 1 : 0)->first();

            if ($match) {
                $effective = [
                    'allow_negative_stock' => (bool) $match->allow_negative_stock,
                    'block_lot_serial_negative' => (bool) $match->block_lot_serial_negative,
                    'negative_fallback_cost_mode' => strtoupper((string) $match->negative_fallback_cost_mode),
                    'default_valuation_method' => strtoupper((string) $match->default_valuation_method),
                    'gl_posting_mode' => strtoupper((string) $match->gl_posting_mode),
                    'enforce_period_lock' => (bool) $match->enforce_period_lock,
                    'enforce_segregation_of_duties' => (bool) ($match->enforce_segregation_of_duties ?? false),
                    'enforce_branch_warehouse_acl' => (bool) ($match->enforce_branch_warehouse_acl ?? false),
                    'adjustment_approval_threshold' => (float) $match->adjustment_approval_threshold,
                ];
                $appliedScope = $match->scope_type . ($match->scope_id ? ":{$match->scope_id}" : '');
            }
        }

        $effective['applied_scope'] = $appliedScope;
        return $effective;
    }

    /**
     * Assert the given posting date does not fall inside a LOCKED / CLOSED fiscal period.
     */
    public function assertOpenAccountingPeriod(?int $companyId, string $postingDate): ?AcctFiscalPeriod
    {
        $policy = $this->resolvePolicy($companyId);
        if (!$policy['enforce_period_lock']) {
            return null;
        }

        $date = Carbon::parse($postingDate)->toDateString();
        $query = AcctFiscalPeriod::query()
            ->whereDate('start_date', '<=', $date)
            ->whereDate('end_date', '>=', $date);

        if ($companyId !== null) {
            $query->where('company_id', (string) $companyId);
        }

        $period = $query->first();
        if ($period && strtoupper((string) $period->status) !== 'OPEN') {
            throw new DomainException(
                "Accounting Period Lock: Fiscal period [{$period->period_name}] is {$period->status}; cannot post inventory transaction dated {$date}."
            );
        }

        return $period;
    }

    /**
     * Evaluate whether deducting $deductQty against $availableQty is allowed under policy,
     * enforce strict lot/serial negative block, and resolve fallback cost for negative deficit.
     */
    public function assertStockDeductionAllowed(
        InventoryItem $item,
        float $availableQty,
        float $deductQty,
        array $context = []
    ): array {
        $companyId = isset($context['company_id']) ? (int) $context['company_id'] : null;
        $policy = $this->resolvePolicy(
            $companyId,
            $context['warehouse_id'] ?? null,
            $context['location_id'] ?? null,
            (string) ($item->category ?? '')
        );

        $deficit = round($deductQty - $availableQty, 4);
        if ($deficit <= 0.0001) {
            return [
                'allowed' => true,
                'is_negative' => false,
                'deficit_qty' => 0.0,
                'fallback_unit_cost' => (float) ($item->cost_price ?? 0),
                'policy' => $policy,
            ];
        }

        $tracking = strtolower((string) ($item->metadata['tracking_by'] ?? ''));
        $hasLotOrSerial = array_key_exists('has_lot_or_serial', $context)
            ? (bool) $context['has_lot_or_serial']
            : (!empty($context['lot_number']) || in_array($tracking, ['lots', 'lot', 'serial', 'serials'], true));

        if ($hasLotOrSerial && $policy['block_lot_serial_negative']) {
            throw new DomainException(
                "Negative stock is strictly blocked for Lot/Serial tracked SKU [{$item->sku}]."
            );
        }

        if (!$policy['allow_negative_stock']) {
            throw new DomainException(
                "Insufficient stock for SKU [{$item->sku}] (Available: {$availableQty}, Requested: {$deductQty}). Negative stock policy is set to BLOCK."
            );
        }

        $fallbackCost = (float) ($item->cost_price ?? 0);
        if ($policy['negative_fallback_cost_mode'] === 'LAST_PURCHASE') {
            $latestIn = StockLedger::query()
                ->where('inventory_item_id', $item->id)
                ->where('quantity_change', '>', 0)
                ->where('unit_cost', '>', 0)
                ->orderByDesc('id')
                ->value('unit_cost');
            if ($latestIn !== null && (float) $latestIn > 0) {
                $fallbackCost = (float) $latestIn;
            }
        }

        return [
            'allowed' => true,
            'is_negative' => true,
            'deficit_qty' => $deficit,
            'fallback_unit_cost' => round($fallbackCost, 4),
            'policy' => $policy,
        ];
    }

    public function listPolicies(?int $companyId = null): array
    {
        return InventoryPolicy::query()
            ->when($companyId !== null, function ($q) use ($companyId) {
                $q->where(function ($sub) use ($companyId) {
                    $sub->whereNull('company_id')->orWhere('company_id', $companyId);
                });
            })
            ->orderByRaw("CASE scope_type WHEN 'GLOBAL' THEN 1 WHEN 'CATEGORY' THEN 2 WHEN 'WAREHOUSE' THEN 3 ELSE 4 END")
            ->orderBy('scope_label')
            ->get()
            ->all();
    }

    public function listFiscalPeriods(?int $companyId = null): array
    {
        return AcctFiscalPeriod::query()
            ->when($companyId !== null, fn ($q) => $q->where('company_id', (string) $companyId))
            ->orderByDesc('start_date')
            ->get()
            ->all();
    }

    public function savePolicy(array $data, string $actor): InventoryPolicy
    {
        $scopeType = strtoupper(trim((string) ($data['scope_type'] ?? 'GLOBAL')));
        $scopeId = $scopeType === 'GLOBAL'
            ? null
            : trim((string) ($data['scope_id'] ?? ''));

        if ($scopeType !== 'GLOBAL' && $scopeId === '') {
            throw new \InvalidArgumentException("Scope identifier is required for {$scopeType} policy overrides.");
        }

        $companyId = isset($data['company_id']) && $data['company_id'] !== '' ? (int) $data['company_id'] : null;

        return InventoryPolicy::updateOrCreate(
            [
                'company_id' => $companyId,
                'scope_type' => $scopeType,
                'scope_id' => $scopeId,
            ],
            [
                'scope_label' => trim((string) ($data['scope_label'] ?? ($scopeType === 'GLOBAL' ? 'Global Company Default' : $scopeId))),
                'allow_negative_stock' => (bool) ($data['allow_negative_stock'] ?? false),
                'block_lot_serial_negative' => (bool) ($data['block_lot_serial_negative'] ?? true),
                'negative_fallback_cost_mode' => strtoupper((string) ($data['negative_fallback_cost_mode'] ?? 'WEIGHTED_AVG')),
                'default_valuation_method' => strtoupper((string) ($data['default_valuation_method'] ?? 'WEIGHTED_AVERAGE')),
                'gl_posting_mode' => strtoupper((string) ($data['gl_posting_mode'] ?? 'AUTO_POST')),
                'enforce_period_lock' => (bool) ($data['enforce_period_lock'] ?? true),
                'enforce_segregation_of_duties' => (bool) ($data['enforce_segregation_of_duties'] ?? false),
                'enforce_branch_warehouse_acl' => (bool) ($data['enforce_branch_warehouse_acl'] ?? false),
                'adjustment_approval_threshold' => round((float) ($data['adjustment_approval_threshold'] ?? 5000.00), 2),
                'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : true,
                'updated_by' => $actor,
            ]
        );
    }

    public function deleteOverride(int $id): void
    {
        $policy = InventoryPolicy::findOrFail($id);
        if (strtoupper((string) $policy->scope_type) === 'GLOBAL') {
            throw new DomainException('The Global inventory policy cannot be deleted.');
        }
        $policy->delete();
    }
}

