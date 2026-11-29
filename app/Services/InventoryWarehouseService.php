<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\Inventory\BranchStockBalance;
use App\Models\Inventory\Warehouse;
use App\Models\Inventory\WarehouseLocation;
use App\Models\Inventory\WarehouseMovementRoute;

class InventoryWarehouseService
{
    /**
     * Resolve branch IDs from the current Context Switcher scope (or explicit override).
     */
    public function resolveScopedBranchIds(?array $explicitBranchIds = null): array
    {
        if ($explicitBranchIds !== null) {
            return array_values(array_unique(array_map('intval', $explicitBranchIds)));
        }

        /** @var CompanyBranchContext $ctx */
        $ctx = app(CompanyBranchContext::class);

        if ($ctx->isConsolidatedView()) {
            $allowed = $ctx->getAllowedBranches()->pluck('branch_id')->map(fn ($id) => (int) $id)->all();
            if (!empty($allowed)) {
                return $allowed;
            }
        }

        $checked = $ctx->getCheckedBranchIds();
        if (!empty($checked)) {
            return array_values(array_unique(array_map('intval', $checked)));
        }

        $active = $ctx->getActiveBranch();
        if ($active) {
            return [(int) $active->branch_id];
        }

        return Branch::active()->pluck('branch_id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * Ensure a Branch has a default Warehouse, Physical Stock, Virtual Stock, and default Movement Routes.
     */
    public function ensureDefaultWarehouseForBranch(Branch $branch): Warehouse
    {
        $branchIdStr = (string) $branch->branch_id;

        $existing = Warehouse::where('branch_id', $branchIdStr)
            ->orderByDesc('is_default')
            ->orderBy('warehouse_created_at')
            ->first();

        if ($existing) {
            $this->ensureDefaultLocationsForWarehouse($existing);
            $this->ensureDefaultMovementRoutesForWarehouse($existing);
            return $existing;
        }

        $cleanCode = preg_replace('/[^A-Z0-9]/', '', strtoupper((string) ($branch->branch_code ?: 'BR' . $branch->branch_id)));
        if ($cleanCode === '') {
            $cleanCode = 'BR' . $branch->branch_id;
        }
        $baseCode = 'WH-' . $cleanCode;
        $code = $baseCode;
        $suffix = 2;
        while (Warehouse::where('warehouse_id', $code)->orWhere('warehouse_code', $code)->exists()) {
            $code = $baseCode . '-' . $suffix++;
        }

        $address = trim(implode(', ', array_filter([
            $branch->branch_address_line_1,
            $branch->branch_city,
        ])));

        $warehouse = Warehouse::create([
            'warehouse_id' => $code,
            'warehouse_code' => $code,
            'warehouse_name' => trim((string) $branch->branch_name) . ' Main Warehouse',
            'warehouse_type' => 'MAIN',
            'company_id' => $branch->company_id ? (string) $branch->company_id : null,
            'branch_id' => $branchIdStr,
            'warehouse_address_line_1' => $address ?: null,
            'warehouse_city' => $branch->branch_city,
            'warehouse_contact_person' => $branch->branch_contact_person,
            'warehouse_phone_number' => $branch->branch_phone_number,
            'warehouse_email_address' => $branch->branch_email_address,
            'is_default' => true,
            'warehouse_is_active' => (bool) $branch->branch_is_active,
        ]);

        $this->ensureDefaultLocationsForWarehouse($warehouse);
        $this->ensureDefaultMovementRoutesForWarehouse($warehouse);

        return $warehouse;
    }

    /**
     * Guarantee every warehouse has its default Physical Stock and Virtual Stock locations.
     */
    public function ensureDefaultLocationsForWarehouse(Warehouse $warehouse): void
    {
        $whId = $warehouse->warehouse_id;
        $whCode = $warehouse->warehouse_code ?: $whId;

        WarehouseLocation::firstOrCreate(
            ['location_id' => "AREA-{$whId}-STK"],
            [
                'warehouse_id' => $whId,
                'parent_id' => null,
                'location_code' => 'STOCK',
                'location_name' => 'Stock',
                'zone' => 'Stock',
                'location_type' => 'STORAGE',
                'location_kind' => 'Physical',
                'area_type' => 'Zone',
                'behavior' => 'Storage',
                'barcode' => "{$whCode}-STOCK",
                'is_pickable' => true,
                'is_receipt_allowed' => true,
                'is_quarantine' => false,
                'is_default' => true,
                'location_is_active' => true,
            ]
        );

        WarehouseLocation::firstOrCreate(
            ['location_id' => "AREA-{$whId}-VSTK"],
            [
                'warehouse_id' => $whId,
                'parent_id' => null,
                'location_code' => 'VRT-STOCK',
                'location_name' => 'Virtual Stock',
                'zone' => 'Virtual Stock',
                'location_type' => 'VIRTUAL',
                'location_kind' => 'Virtual',
                'area_type' => 'Virtual Location',
                'behavior' => 'Virtual',
                'barcode' => "{$whCode}-VRT-STOCK",
                'is_pickable' => false,
                'is_receipt_allowed' => true,
                'is_quarantine' => false,
                'is_default' => true,
                'location_is_active' => true,
            ]
        );
    }

    /**
     * Guarantee every warehouse has its 4 default Stock Movement Routes.
     */
    public function ensureDefaultMovementRoutesForWarehouse(Warehouse $warehouse): void
    {
        $whId = $warehouse->warehouse_id;
        $whCode = $warehouse->warehouse_code ?: $whId;
        $branchId = $warehouse->branch_id !== null ? (int) $warehouse->branch_id : null;
        $companyId = $warehouse->company_id !== null ? (int) $warehouse->company_id : null;

        $defaults = [
            [
                'id' => "MT-{$whId}-IN",
                'code' => "{$whCode}-IN",
                'name' => 'Inbound Receipt (Direct)',
                'operation_kind' => 'Inbound Receipt',
                'stock_effect' => 'Receipt',
                'route_preset' => '1-Step Direct',
                'steps' => [
                    [
                        'step_no' => 1,
                        'name' => 'Receive to Stock',
                        'from_area' => 'Supplier / Vendor Origin (Boundary)',
                        'to_area' => 'Stock',
                        'scan_source' => false,
                        'scan_product' => true,
                        'scan_destination' => true,
                        'auto_print_label' => false,
                    ],
                ],
            ],
            [
                'id' => "MT-{$whId}-OUT",
                'code' => "{$whCode}-OUT",
                'name' => 'Outbound Dispatch (Direct)',
                'operation_kind' => 'Outbound Dispatch',
                'stock_effect' => 'Dispatch',
                'route_preset' => '1-Step Direct',
                'steps' => [
                    [
                        'step_no' => 1,
                        'name' => 'Dispatch from Stock',
                        'from_area' => 'Stock',
                        'to_area' => 'Customer / Branch Destination (Boundary)',
                        'scan_source' => true,
                        'scan_product' => true,
                        'scan_destination' => false,
                        'auto_print_label' => false,
                    ],
                ],
            ],
            [
                'id' => "MT-{$whId}-TRF",
                'code' => "{$whCode}-TRF",
                'name' => 'Internal Stock Transfer',
                'operation_kind' => 'Internal Transfer',
                'stock_effect' => 'Transfer',
                'route_preset' => '1-Step Direct',
                'steps' => [
                    [
                        'step_no' => 1,
                        'name' => 'Transfer Between Locations',
                        'from_area' => 'Stock',
                        'to_area' => 'Virtual Stock',
                        'scan_source' => true,
                        'scan_product' => true,
                        'scan_destination' => true,
                        'auto_print_label' => false,
                    ],
                ],
            ],
            [
                'id' => "MT-{$whId}-ADJ",
                'code' => "{$whCode}-ADJ",
                'name' => 'Stock Adjustment & Scrap',
                'operation_kind' => 'Stock Adjustment',
                'stock_effect' => 'Adjustment',
                'route_preset' => '1-Step Direct',
                'steps' => [
                    [
                        'step_no' => 1,
                        'name' => 'Adjust / Write-Off to Scrap Sink',
                        'from_area' => 'Stock',
                        'to_area' => 'Scrap / Spoilage & Write-Off (Boundary)',
                        'scan_source' => true,
                        'scan_product' => true,
                        'scan_destination' => false,
                        'auto_print_label' => false,
                    ],
                ],
            ],
        ];

        foreach ($defaults as $route) {
            WarehouseMovementRoute::firstOrCreate(
                ['id' => $route['id']],
                [
                    'code' => $route['code'],
                    'name' => $route['name'],
                    'warehouse_id' => $whId,
                    'branch_id' => $branchId,
                    'company_id' => $companyId,
                    'operation_kind' => $route['operation_kind'],
                    'stock_effect' => $route['stock_effect'],
                    'route_preset' => $route['route_preset'],
                    'steps' => $route['steps'],
                    'categories' => [],
                    'is_default' => true,
                    'is_active' => true,
                ]
            );
        }
    }

    /**
     * Provision defaults for every branch in scope.
     */
    public function ensureScopedBranchesProvisioned(array $branchIds): void
    {
        if (empty($branchIds)) {
            return;
        }

        $branches = Branch::whereIn('branch_id', $branchIds)->get();
        foreach ($branches as $branch) {
            $this->ensureDefaultWarehouseForBranch($branch);
        }
    }

    /**
     * Get scoped Warehouses formatted for frontend & Blade config.
     */
    public function getScopedWarehousesPayload(?array $branchIds = null): array
    {
        $scopeIds = $this->resolveScopedBranchIds($branchIds);
        $this->ensureScopedBranchesProvisioned($scopeIds);

        $branchesById = Branch::whereIn('branch_id', $scopeIds)
            ->get(['branch_id', 'branch_name', 'branch_code'])
            ->keyBy(fn ($b) => (string) $b->branch_id);

        $query = Warehouse::query()
            ->orderByDesc('is_default')
            ->orderBy('warehouse_name');

        if (!empty($scopeIds)) {
            $query->whereIn('branch_id', array_map('strval', $scopeIds));
        }

        return $query->get()->map(function (Warehouse $wh) use ($branchesById) {
            $branch = $branchesById->get((string) $wh->branch_id);
            return [
                'id' => $wh->warehouse_id,
                'code' => $wh->warehouse_code,
                'name' => $wh->warehouse_name,
                'address' => $wh->warehouse_address_line_1 ?: '',
                'branch_id' => $wh->branch_id !== null ? (int) $wh->branch_id : null,
                'branch_name' => $branch?->branch_name ?? '',
                'branch_code' => $branch?->branch_code ?? '',
                'company_id' => $wh->company_id !== null ? (int) $wh->company_id : null,
                'manager' => $wh->warehouse_contact_person ?: '',
                'phone' => $wh->warehouse_phone_number ?: '',
                'notes' => $wh->notes ?: '',
                'is_default' => (bool) $wh->is_default,
                'is_active' => (bool) $wh->warehouse_is_active,
                'created_at' => $wh->warehouse_created_at ? $wh->warehouse_created_at->format('Y-m-d') : now()->format('Y-m-d'),
            ];
        })->values()->all();
    }

    /**
     * Get scoped Storage Locations (Physical + Virtual) for scoped warehouses.
     */
    public function getScopedStorageAreasPayload(?array $branchIds = null): array
    {
        $warehouses = $this->getScopedWarehousesPayload($branchIds);
        $whIds = array_column($warehouses, 'id');
        if (empty($whIds)) {
            return [];
        }

        $branchStockByBranch = [];
        $scopeIds = $this->resolveScopedBranchIds($branchIds);
        if (!empty($scopeIds)) {
            $branchStockByBranch = BranchStockBalance::whereIn('branch_id', $scopeIds)
                ->selectRaw('branch_id, SUM(on_hand_qty) as total_stock')
                ->groupBy('branch_id')
                ->pluck('total_stock', 'branch_id')
                ->all();
        }
        $whBranchMap = collect($warehouses)->pluck('branch_id', 'id')->all();

        return WarehouseLocation::whereIn('warehouse_id', $whIds)
            ->orderByDesc('is_default')
            ->orderBy('location_name')
            ->get()
            ->map(function (WarehouseLocation $loc) use ($branchStockByBranch, $whBranchMap) {
                $qty = 0.0;
                if ($loc->is_default && $loc->location_kind === 'Physical') {
                    $bId = $whBranchMap[$loc->warehouse_id] ?? null;
                    if ($bId !== null && isset($branchStockByBranch[$bId])) {
                        $qty = round((float) $branchStockByBranch[$bId], 2);
                    }
                }
                return [
                    'id' => $loc->location_id,
                    'warehouse_id' => $loc->warehouse_id,
                    'parent_id' => $loc->parent_id,
                    'location_kind' => $loc->location_kind ?: (($loc->behavior === 'Virtual') ? 'Virtual' : 'Physical'),
                    'name' => $loc->location_name ?: $loc->location_code,
                    'code' => $loc->location_code,
                    'area_type' => $loc->area_type ?: 'Zone',
                    'behavior' => $loc->behavior ?: 'Storage',
                    'barcode' => $loc->barcode ?: ($loc->warehouse_id . '-' . $loc->location_code),
                    'stock_qty' => $qty,
                    'is_active' => (bool) $loc->location_is_active,
                    'is_default' => (bool) $loc->is_default,
                ];
            })->values()->all();
    }

    /**
     * Get scoped Movement Routes for scoped warehouses.
     */
    public function getScopedMovementTypesPayload(?array $branchIds = null): array
    {
        $warehouses = $this->getScopedWarehousesPayload($branchIds);
        $whIds = array_column($warehouses, 'id');
        if (empty($whIds)) {
            return [];
        }

        return WarehouseMovementRoute::whereIn('warehouse_id', $whIds)
            ->orderByDesc('is_default')
            ->orderBy('name')
            ->get()
            ->map(function (WarehouseMovementRoute $route) {
                return [
                    'id' => $route->id,
                    'code' => $route->code,
                    'name' => $route->name,
                    'warehouse_id' => $route->warehouse_id,
                    'branch_id' => $route->branch_id !== null ? (int) $route->branch_id : null,
                    'operation_kind' => $route->operation_kind,
                    'stock_effect' => $route->stock_effect,
                    'route_preset' => $route->route_preset,
                    'is_default' => (bool) $route->is_default,
                    'is_active' => (bool) $route->is_active,
                    'steps' => is_array($route->steps) ? $route->steps : [],
                    'categories' => is_array($route->categories) ? $route->categories : [],
                ];
            })->values()->all();
    }

    /**
     * Build clean default Supply Flows derived from scoped warehouses (zero hardcoded demo IDs).
     */
    public function getScopedSupplyFlowsPayload(?array $branchIds = null): array
    {
        $warehouses = $this->getScopedWarehousesPayload($branchIds);
        $flows = [];

        foreach ($warehouses as $wh) {
            $whId = $wh['id'];
            $whCode = $wh['code'];

            $flows[] = [
                'id' => "FLOW-{$whId}-IN",
                'code' => "SF-{$whCode}-IN",
                'name' => "{$wh['name']} Inbound (Direct Receipt)",
                'warehouse_id' => $whId,
                'direction' => 'Inbound',
                'allocation_strategy' => 'FIFO (Oldest Receipt First)',
                'is_default' => true,
                'is_active' => true,
                'steps' => [
                    [
                        'step_no' => 1,
                        'movement_type_id' => "MT-{$whId}-IN",
                        'movement_name' => 'Receive to Stock',
                        'from_area' => 'Supplier / Vendor Origin (Boundary)',
                        'to_area' => 'Stock',
                        'release_when' => 'Immediately',
                        'qty_source' => 'Original Order Demand',
                        'shortage_policy' => 'Create Backorder',
                        'branching' => null,
                    ],
                ],
            ];

            $flows[] = [
                'id' => "FLOW-{$whId}-OUT",
                'code' => "SF-{$whCode}-OUT",
                'name' => "{$wh['name']} Outbound (Direct Dispatch)",
                'warehouse_id' => $whId,
                'direction' => 'Outbound',
                'allocation_strategy' => 'FEFO (Earliest Expiry First)',
                'is_default' => true,
                'is_active' => true,
                'steps' => [
                    [
                        'step_no' => 1,
                        'movement_type_id' => "MT-{$whId}-OUT",
                        'movement_name' => 'Dispatch from Stock',
                        'from_area' => 'Stock',
                        'to_area' => 'Customer / Branch Destination (Boundary)',
                        'release_when' => 'Immediately',
                        'qty_source' => 'Original Order Demand',
                        'shortage_policy' => 'Create Backorder',
                        'branching' => null,
                    ],
                ],
            ];
        }

        return $flows;
    }

    public function getScopedFlowRulesPayload(): array
    {
        return [];
    }
}

