<?php

declare(strict_types=1);

namespace App\Services\Inventory;

use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\PutawayRule;
use App\Models\Inventory\WarehouseLocation;
use DomainException;
use Illuminate\Support\Collection;

class PutawayRuleService
{
    public function listRules(?int $companyId = null): Collection
    {
        return PutawayRule::with(['warehouse', 'targetLocation', 'item'])
            ->when($companyId !== null, fn ($q) => $q->where(fn ($w) => $w->whereNull('company_id')->orWhere('company_id', $companyId)))
            ->orderBy('priority')
            ->orderBy('id')
            ->get();
    }

    public function saveRule(array $payload, ?int $companyId = null): PutawayRule
    {
        $target = WarehouseLocation::where('location_id', (string) ($payload['target_location_id'] ?? ''))->first();
        if (!$target) {
            throw new DomainException('A valid target storage bin/location is required.');
        }

        if ($target->is_quarantine) {
            throw new DomainException("Target bin [{$target->location_code}] is a Quarantine zone and cannot be used for standard Putaway.");
        }

        $attrs = [
            'company_id' => $companyId,
            'warehouse_id' => !empty($payload['warehouse_id']) ? (string) $payload['warehouse_id'] : $target->warehouse_id,
            'rule_name' => trim((string) ($payload['rule_name'] ?? ('Putaway -> ' . $target->location_code))),
            'priority' => max(1, (int) ($payload['priority'] ?? 10)),
            'match_category' => !empty($payload['match_category']) ? trim((string) $payload['match_category']) : null,
            'match_inventory_class' => !empty($payload['match_inventory_class']) ? strtoupper(trim((string) $payload['match_inventory_class'])) : null,
            'match_item_id' => !empty($payload['match_item_id']) ? (int) $payload['match_item_id'] : null,
            'requires_cold_chain' => (bool) ($payload['requires_cold_chain'] ?? false),
            'hazard_class' => !empty($payload['hazard_class']) ? strtoupper(trim((string) $payload['hazard_class'])) : null,
            'target_location_id' => $target->location_id,
            'target_location_code' => $target->location_code,
            'target_location_name' => $target->location_name ?: $target->location_code,
            'is_active' => array_key_exists('is_active', $payload) ? (bool) $payload['is_active'] : true,
            'notes' => !empty($payload['notes']) ? trim((string) $payload['notes']) : null,
        ];

        if (!empty($payload['id'])) {
            $rule = PutawayRule::findOrFail((int) $payload['id']);
            $rule->update($attrs);
            return $rule->fresh(['warehouse', 'targetLocation', 'item']);
        }

        return PutawayRule::create($attrs)->fresh(['warehouse', 'targetLocation', 'item']);
    }

    public function deleteRule(int $id): void
    {
        PutawayRule::findOrFail($id)->delete();
    }

    /**
     * Evaluate putaway rules by priority and return target bin + rule metadata.
     */
    public function resolvePutawayLocation(
        InventoryItem $item,
        ?string $warehouseId = null,
        ?float $incomingWeight = null,
        ?float $incomingVolume = null,
        ?int $companyId = null
    ): ?array {
        $rules = PutawayRule::with('targetLocation.warehouse')
            ->where('is_active', true)
            ->when($companyId !== null, fn ($q) => $q->where(fn ($w) => $w->whereNull('company_id')->orWhere('company_id', $companyId)))
            ->when($warehouseId !== null, fn ($q) => $q->where(fn ($w) => $w->whereNull('warehouse_id')->orWhere('warehouse_id', $warehouseId)))
            ->orderBy('priority')
            ->orderBy('id')
            ->get();

        $itemMeta = is_array($item->metadata) ? $item->metadata : [];
        $itemColdChain = (bool) ($itemMeta['requires_cold_chain'] ?? false)
            || str_contains(strtolower((string) $item->category), 'frozen')
            || str_contains(strtolower((string) $item->category), 'chilled')
            || str_contains(strtolower((string) $item->category), 'dairy')
            || str_contains(strtolower((string) $item->category), 'cold');
        $itemHazard = strtoupper((string) ($itemMeta['hazard_class'] ?? ''));

        foreach ($rules as $rule) {
            if ($rule->match_item_id !== null && (int) $rule->match_item_id !== (int) $item->id) {
                continue;
            }
            if (!empty($rule->match_category) && strcasecmp((string) $rule->match_category, (string) $item->category) !== 0) {
                continue;
            }
            if (!empty($rule->match_inventory_class) && strcasecmp((string) $rule->match_inventory_class, (string) ($item->inventory_class ?? 'RAW_MATERIAL')) !== 0) {
                continue;
            }
            if ($rule->requires_cold_chain && !$itemColdChain) {
                continue;
            }
            if (!empty($rule->hazard_class) && strcasecmp((string) $rule->hazard_class, $itemHazard) !== 0) {
                continue;
            }

            $loc = $rule->targetLocation;
            if (!$this->isBinEligible($loc, $incomingWeight, $incomingVolume)) {
                continue;
            }

            return [
                'location_id' => $loc->location_id,
                'location_code' => $loc->location_code,
                'location_name' => $loc->location_name ?: $loc->location_code,
                'rule_id' => $rule->id,
                'rule_name' => $rule->rule_name,
            ];
        }

        // Fallback to default eligible storage bin inside warehouse
        if ($warehouseId) {
            $fallback = WarehouseLocation::where('warehouse_id', $warehouseId)
                ->where('location_is_active', true)
                ->where('is_receipt_allowed', true)
                ->where('is_quarantine', false)
                ->orderByDesc('is_default')
                ->orderBy('location_code')
                ->first();

            if ($fallback && $this->isBinEligible($fallback, $incomingWeight, $incomingVolume)) {
                return [
                    'location_id' => $fallback->location_id,
                    'location_code' => $fallback->location_code,
                    'location_name' => $fallback->location_name ?: $fallback->location_code,
                    'rule_id' => null,
                    'rule_name' => 'Warehouse Default Bin',
                ];
            }
        }

        return null;
    }

    private function isBinEligible(?WarehouseLocation $loc, ?float $incomingWeight, ?float $incomingVolume): bool
    {
        if (!$loc || !$loc->location_is_active || !$loc->is_receipt_allowed || $loc->is_quarantine || $loc->is_count_frozen) {
            return false;
        }
        if ($incomingWeight !== null && $loc->max_weight_capacity !== null && (float) $loc->max_weight_capacity > 0) {
            if ($incomingWeight > (float) $loc->max_weight_capacity) {
                return false;
            }
        }
        if ($incomingVolume !== null && $loc->max_volume_capacity !== null && (float) $loc->max_volume_capacity > 0) {
            if ($incomingVolume > (float) $loc->max_volume_capacity) {
                return false;
            }
        }
        return true;
    }
}

