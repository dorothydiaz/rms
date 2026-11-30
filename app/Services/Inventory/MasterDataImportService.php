<?php

declare(strict_types=1);

namespace App\Services\Inventory;

use App\Models\Inventory\BillOfMaterials;
use App\Models\Inventory\BillOfMaterialsItem;
use App\Models\Inventory\InventoryCategory;
use App\Models\Inventory\InventoryImportLog;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\ItemBarcode;
use App\Models\Inventory\UnitOfMeasure;
use App\Models\Inventory\UomCategory;
use App\Models\Inventory\VendorPriceList;
use App\Models\Inventory\Warehouse;
use App\Models\Inventory\WarehouseLocation;
use App\Models\Purchase\ProcurementVendor;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class MasterDataImportService
{
    public function __construct(
        protected OpeningStockService $openingStockService
    ) {
    }

    public function getEntityDefinitions(): array
    {
        return [
            'items' => [
                'key' => 'items',
                'label' => 'Item Master',
                'description' => 'Bulk create or update SKUs, categories, UoMs, inventory classes, pricing, and barcodes.',
                'columns' => ['sku', 'name', 'category', 'subcategory', 'uom', 'inventory_class', 'cost_price', 'selling_price', 'barcode', 'supplier', 'lifecycle_status'],
                'sample' => ['FLOUR-AP-001', 'All-Purpose Flour 25kg', 'Dry Goods', 'Baking Flours', 'BAG', 'RAW_MATERIAL', '1150.00', '1450.00', '4800012345001', 'Metro Milling Corp', 'ACTIVE'],
            ],
            'categories' => [
                'key' => 'categories',
                'label' => 'Categories & Valuation',
                'description' => 'Import parent/child categories with default accounting valuation methods (FIFO / WEIGHTED_AVERAGE / STANDARD_COST).',
                'columns' => ['name', 'parent_name', 'default_valuation_method', 'description'],
                'sample' => ['Premium Sauces', 'Pantry & Condiments', 'FIFO', 'Cold-chain sauces and glazes'],
            ],
            'uoms' => [
                'key' => 'uoms',
                'label' => 'Units of Measure (UoM)',
                'description' => 'Create UoM categories and conversion ratios (base_ratio relative to category base unit).',
                'columns' => ['uom_code', 'uom_name', 'uom_category', 'uom_type', 'base_ratio', 'is_base_unit'],
                'sample' => ['CASE12', 'Case of 12', 'COUNT', 'LARGER', '12', '0'],
            ],
            'warehouses_bins' => [
                'key' => 'warehouses_bins',
                'label' => 'Warehouses & Bins',
                'description' => 'Import facilities and granular Aisle -> Rack -> Shelf -> Bin storage locations.',
                'columns' => ['warehouse_code', 'warehouse_name', 'warehouse_type', 'location_code', 'location_name', 'zone', 'aisle', 'rack', 'shelf', 'bin', 'is_quarantine'],
                'sample' => ['WH-CENTRAL', 'Central Commissary Depot', 'CENTRAL', 'A1-R01-S1-B01', 'Dry Storage Rack 1 Bin 1', 'ZONE-A', 'A1', 'R01', 'S1', 'B01', '0'],
            ],
            'boms' => [
                'key' => 'boms',
                'label' => 'Bill of Materials (BoM)',
                'description' => 'Multi-row recipe import grouped by bom_code linking finished SKU to raw ingredient lines.',
                'columns' => ['bom_code', 'finished_sku', 'yield_quantity', 'labor_cost', 'overhead_cost', 'component_sku', 'component_qty', 'component_uom', 'waste_percentage'],
                'sample' => ['BOM-WAFFLE-01', 'WAFFLE-PREM', '10', '120.00', '45.00', 'FLOUR-AP-001', '1.5', 'KG', '2.5'],
            ],
            'vendor_price_lists' => [
                'key' => 'vendor_price_lists',
                'label' => 'Vendor Price Lists',
                'description' => 'Assign ranked suppliers, MOQs, lead times, and contract unit pricing per SKU.',
                'columns' => ['vendor_code', 'vendor_name', 'sku', 'unit_price', 'uom', 'moq', 'lead_time_days', 'rank_priority', 'currency_code', 'effective_from', 'effective_to'],
                'sample' => ['VND-METRO', 'Metro Milling Corp', 'FLOUR-AP-001', '1125.00', 'BAG', '5', '2', '1', 'PHP', '2026-01-01', '2026-12-31'],
            ],
            'opening_stock' => [
                'key' => 'opening_stock',
                'label' => 'Opening Stock Cutover',
                'description' => 'Validate initial balances (Item + Warehouse + Bin + Lot + Expiry + Qty + Unit Cost) and stage a Draft Cutover Batch.',
                'columns' => ['sku', 'warehouse_code', 'location_code', 'lot_number', 'serial_no', 'expiry_date', 'quantity', 'uom', 'unit_cost', 'notes'],
                'sample' => ['FLOUR-AP-001', 'WH-CENTRAL', 'A1-R01-S1-B01', 'LOT-OPEN-01', '', '2027-06-30', '25', 'BAG', '1150.00', 'Go-live physical cutover count'],
            ],
        ];
    }

    public function buildTemplateCsv(string $entity): string
    {
        $defs = $this->getEntityDefinitions();
        if (!isset($defs[$entity])) {
            throw new \InvalidArgumentException("Unsupported import entity [{$entity}].");
        }

        $fp = fopen('php://temp', 'r+');
        fputcsv($fp, $defs[$entity]['columns']);
        fputcsv($fp, $defs[$entity]['sample']);
        rewind($fp);
        $csv = stream_get_contents($fp);
        fclose($fp);

        return (string) $csv;
    }

    /**
     * Parse raw CSV string with UTF-8 BOM stripping and normalized column headers.
     *
     * @return array<int, array<string, mixed>>
     */
    public function parseCsvText(string $csvText): array
    {
        $clean = preg_replace('/^\xEF\xBB\xBF/', '', $csvText) ?? $csvText;
        $clean = str_replace(["\r\n", "\r"], "\n", trim($clean));
        if ($clean === '') {
            return [];
        }

        $fp = fopen('php://temp', 'r+');
        fwrite($fp, $clean);
        rewind($fp);

        $headers = fgetcsv($fp);
        if (!$headers || !is_array($headers)) {
            fclose($fp);
            return [];
        }

        $normalizedHeaders = array_map(function ($h) {
            $key = strtolower(trim((string) $h));
            $key = preg_replace('/[\s\-]+/', '_', $key) ?? $key;
            return trim($key, '_');
        }, $headers);

        $rows = [];
        $csvLine = 1;
        while (($raw = fgetcsv($fp)) !== false) {
            $csvLine++;
            if ($raw === [null] || $raw === false) {
                continue;
            }
            $nonEmpty = array_filter($raw, fn ($v) => trim((string) $v) !== '');
            if (empty($nonEmpty)) {
                continue;
            }

            $assoc = ['_row_number' => $csvLine];
            foreach ($normalizedHeaders as $idx => $col) {
                if ($col === '') {
                    continue;
                }
                $assoc[$col] = isset($raw[$idx]) ? trim((string) $raw[$idx]) : '';
            }
            $rows[] = $assoc;
        }

        fclose($fp);
        return $rows;
    }

    /**
     * Dry-run validate or commit multi-entity CSV rows with full InventoryImportLog audit trail.
     */
    public function validateAndImport(
        string $entity,
        array $rows,
        bool $commit,
        ?int $companyId,
        ?int $branchId,
        string $actor,
        ?string $fileName = null,
        bool $skipErrors = false,
        array $options = []
    ): array {
        $defs = $this->getEntityDefinitions();
        if (!isset($defs[$entity])) {
            throw new \InvalidArgumentException("Unsupported import entity [{$entity}].");
        }

        if (empty($rows)) {
            throw new DomainException('No data rows detected in the uploaded CSV.');
        }

        $validation = $this->validateRows($entity, $rows);
        $errors = $validation['errors'];
        $validRows = $validation['valid_rows'];

        $summary = [
            'entity' => $entity,
            'entity_label' => $defs[$entity]['label'],
            'mode' => $commit ? 'COMMIT' : 'DRY_RUN',
            'total_rows' => count($rows),
            'valid_count' => count($validRows),
            'error_count' => count($errors),
            'will_create' => $validation['will_create'],
            'will_update' => $validation['will_update'],
            'created_count' => 0,
            'updated_count' => 0,
            'skipped_count' => count($rows) - count($validRows),
            'errors' => $errors,
            'preview_rows' => array_slice($validation['preview_rows'], 0, 50),
            'staged_batch' => null,
            'log' => null,
        ];

        if (!$commit) {
            return $summary;
        }

        if (!empty($errors) && !$skipErrors) {
            throw new DomainException(
                count($errors) . ' validation error(s) found during import. Fix highlighted rows or enable Skip Invalid Rows.'
            );
        }

        if (empty($validRows)) {
            throw new DomainException('Zero valid rows remain to import.');
        }

        $result = DB::transaction(function () use ($entity, $validRows, $companyId, $branchId, $actor, $options) {
            return match ($entity) {
                'items' => $this->commitItems($validRows),
                'categories' => $this->commitCategories($validRows),
                'uoms' => $this->commitUoms($validRows, $actor),
                'warehouses_bins' => $this->commitWarehousesAndBins($validRows, $companyId, $branchId, $actor),
                'boms' => $this->commitBoms($validRows, $actor),
                'vendor_price_lists' => $this->commitVendorPriceLists($validRows),
                'opening_stock' => $this->commitOpeningStock($validRows, $companyId, $branchId, $actor, $options),
            };
        });

        $summary['created_count'] = $result['created'];
        $summary['updated_count'] = $result['updated'];
        $summary['staged_batch'] = $result['staged_batch'] ?? null;

        $log = InventoryImportLog::create([
            'import_uuid' => (string) Str::uuid(),
            'company_id' => $companyId,
            'branch_id' => $branchId,
            'entity_type' => $entity,
            'file_name' => $fileName ?: ($entity . '_import.csv'),
            'mode' => 'COMMIT',
            'status' => empty($errors) ? 'COMPLETED' : 'COMPLETED_WITH_SKIPS',
            'total_rows' => count($rows),
            'created_count' => $result['created'],
            'updated_count' => $result['updated'],
            'skipped_count' => $summary['skipped_count'],
            'error_count' => count($errors),
            'error_summary' => array_slice($errors, 0, 25),
            'imported_by' => $actor,
        ]);

        $summary['log'] = $log;
        return $summary;
    }

    private function validateRows(string $entity, array $rows): array
    {
        $errors = [];
        $validRows = [];
        $previewRows = [];
        $willCreate = 0;
        $willUpdate = 0;

        $existingSkus = InventoryItem::query()
            ->get(['id', 'sku', 'name', 'uom', 'cost_price', 'lifecycle_status', 'inventory_class'])
            ->keyBy(fn ($i) => strtolower((string) $i->sku));

        $existingCategories = InventoryCategory::pluck('id', 'name')
            ->mapWithKeys(fn ($id, $name) => [strtolower((string) $name) => $id])
            ->all();

        $existingUoms = UnitOfMeasure::pluck('uom_id', 'uom_code')
            ->mapWithKeys(fn ($id, $code) => [strtolower((string) $code) => $id])
            ->all();

        $existingWarehouses = Warehouse::pluck('warehouse_id', 'warehouse_code')
            ->mapWithKeys(fn ($id, $code) => [strtolower((string) $code) => $id])
            ->all();

        $existingBoms = BillOfMaterials::pluck('id', 'bom_code')
            ->mapWithKeys(fn ($id, $code) => [strtolower((string) $code) => $id])
            ->all();

        $existingVpl = VendorPriceList::get(['vendor_code', 'sku', 'uom'])
            ->mapWithKeys(fn ($v) => [strtolower("{$v->vendor_code}|{$v->sku}|{$v->uom}") => true])
            ->all();

        foreach ($rows as $idx => $row) {
            $rowNo = (int) ($row['_row_number'] ?? ($idx + 2));
            $rowErrs = [];
            $action = 'CREATE';

            if ($entity === 'items') {
                $sku = trim((string) ($row['sku'] ?? ''));
                $name = trim((string) ($row['name'] ?? ''));
                $invClass = $this->normalizeInventoryClass((string) ($row['inventory_class'] ?? 'RAW_MATERIAL'));
                $lifecycle = strtoupper(trim((string) ($row['lifecycle_status'] ?? 'ACTIVE'))) ?: 'ACTIVE';

                if ($sku === '') {
                    $rowErrs[] = ['row' => $rowNo, 'field' => 'sku', 'message' => 'SKU is required.'];
                }
                if ($name === '') {
                    $rowErrs[] = ['row' => $rowNo, 'field' => 'name', 'message' => 'Item name is required.'];
                }
                if ($invClass === null) {
                    $rowErrs[] = ['row' => $rowNo, 'field' => 'inventory_class', 'message' => 'Invalid inventory_class (use RAW_MATERIAL, WIP, FINISHED_GOOD, CONSUMABLE, or SERVICE).'];
                }
                if (!in_array($lifecycle, ItemLifecycleService::STATUSES, true)) {
                    $rowErrs[] = ['row' => $rowNo, 'field' => 'lifecycle_status', 'message' => 'Invalid lifecycle_status (ACTIVE, BLOCKED, DISCONTINUED, OBSOLETE).'];
                }
                if (isset($row['cost_price']) && $row['cost_price'] !== '' && (!is_numeric($row['cost_price']) || (float) $row['cost_price'] < 0)) {
                    $rowErrs[] = ['row' => $rowNo, 'field' => 'cost_price', 'message' => 'cost_price must be a non-negative number.'];
                }
                if (empty($rowErrs)) {
                    $action = $existingSkus->has(strtolower($sku)) ? 'UPDATE' : 'CREATE';
                    $row['inventory_class'] = $invClass;
                    $row['lifecycle_status'] = $lifecycle;
                }
            } elseif ($entity === 'categories') {
                $name = trim((string) ($row['name'] ?? ''));
                $valMethod = strtoupper(trim((string) ($row['default_valuation_method'] ?? 'WEIGHTED_AVERAGE'))) ?: 'WEIGHTED_AVERAGE';
                if ($name === '') {
                    $rowErrs[] = ['row' => $rowNo, 'field' => 'name', 'message' => 'Category name is required.'];
                }
                if (!in_array($valMethod, ['FIFO', 'WEIGHTED_AVERAGE', 'STANDARD_COST'], true)) {
                    $rowErrs[] = ['row' => $rowNo, 'field' => 'default_valuation_method', 'message' => 'Use FIFO, WEIGHTED_AVERAGE, or STANDARD_COST.'];
                }
                if (empty($rowErrs)) {
                    $action = isset($existingCategories[strtolower($name)]) ? 'UPDATE' : 'CREATE';
                    $row['default_valuation_method'] = $valMethod;
                }
            } elseif ($entity === 'uoms') {
                $code = strtoupper(trim((string) ($row['uom_code'] ?? '')));
                $name = trim((string) ($row['uom_name'] ?? ''));
                $cat = strtoupper(trim((string) ($row['uom_category'] ?? 'COUNT'))) ?: 'COUNT';
                $ratio = $row['base_ratio'] ?? '1';
                if ($code === '') {
                    $rowErrs[] = ['row' => $rowNo, 'field' => 'uom_code', 'message' => 'uom_code is required.'];
                }
                if ($name === '') {
                    $rowErrs[] = ['row' => $rowNo, 'field' => 'uom_name', 'message' => 'uom_name is required.'];
                }
                if (!is_numeric($ratio) || (float) $ratio <= 0) {
                    $rowErrs[] = ['row' => $rowNo, 'field' => 'base_ratio', 'message' => 'base_ratio must be > 0.'];
                }
                if (empty($rowErrs)) {
                    $action = isset($existingUoms[strtolower($code)]) ? 'UPDATE' : 'CREATE';
                    $row['uom_code'] = $code;
                    $row['uom_category'] = $cat;
                }
            } elseif ($entity === 'warehouses_bins') {
                $whCode = strtoupper(trim((string) ($row['warehouse_code'] ?? '')));
                $whName = trim((string) ($row['warehouse_name'] ?? ''));
                if ($whCode === '') {
                    $rowErrs[] = ['row' => $rowNo, 'field' => 'warehouse_code', 'message' => 'warehouse_code is required.'];
                }
                if ($whName === '' && !isset($existingWarehouses[strtolower($whCode)])) {
                    $rowErrs[] = ['row' => $rowNo, 'field' => 'warehouse_name', 'message' => 'warehouse_name is required for new warehouses.'];
                }
                if (empty($rowErrs)) {
                    $action = isset($existingWarehouses[strtolower($whCode)]) ? 'UPDATE' : 'CREATE';
                    $row['warehouse_code'] = $whCode;
                }
            } elseif ($entity === 'boms') {
                $bomCode = strtoupper(trim((string) ($row['bom_code'] ?? '')));
                $finSku = strtolower(trim((string) ($row['finished_sku'] ?? '')));
                $compSku = strtolower(trim((string) ($row['component_sku'] ?? '')));
                $qty = $row['component_qty'] ?? '';

                if ($bomCode === '') {
                    $rowErrs[] = ['row' => $rowNo, 'field' => 'bom_code', 'message' => 'bom_code is required.'];
                }
                if (!$existingSkus->has($finSku)) {
                    $rowErrs[] = ['row' => $rowNo, 'field' => 'finished_sku', 'message' => "finished_sku [{$row['finished_sku']}] not found in Item Master."];
                }
                if (!$existingSkus->has($compSku)) {
                    $rowErrs[] = ['row' => $rowNo, 'field' => 'component_sku', 'message' => "component_sku [{$row['component_sku']}] not found in Item Master."];
                }
                if (!is_numeric($qty) || (float) $qty <= 0) {
                    $rowErrs[] = ['row' => $rowNo, 'field' => 'component_qty', 'message' => 'component_qty must be > 0.'];
                }
                if (empty($rowErrs)) {
                    $action = isset($existingBoms[strtolower($bomCode)]) ? 'UPDATE' : 'CREATE';
                    $row['bom_code'] = $bomCode;
                }
            } elseif ($entity === 'vendor_price_lists') {
                $vCode = strtoupper(trim((string) ($row['vendor_code'] ?? '')));
                $sku = trim((string) ($row['sku'] ?? ''));
                $uom = strtoupper(trim((string) ($row['uom'] ?? 'PCS'))) ?: 'PCS';
                $price = $row['unit_price'] ?? '';

                if ($vCode === '') {
                    $rowErrs[] = ['row' => $rowNo, 'field' => 'vendor_code', 'message' => 'vendor_code is required.'];
                }
                if (!$existingSkus->has(strtolower($sku))) {
                    $rowErrs[] = ['row' => $rowNo, 'field' => 'sku', 'message' => "SKU [{$sku}] not found in Item Master."];
                }
                if (!is_numeric($price) || (float) $price < 0) {
                    $rowErrs[] = ['row' => $rowNo, 'field' => 'unit_price', 'message' => 'unit_price must be >= 0.'];
                }
                if (empty($rowErrs)) {
                    $action = isset($existingVpl[strtolower("{$vCode}|{$sku}|{$uom}")]) ? 'UPDATE' : 'CREATE';
                    $row['vendor_code'] = $vCode;
                    $row['uom'] = $uom;
                }
            } elseif ($entity === 'opening_stock') {
                $sku = trim((string) ($row['sku'] ?? ''));
                $item = $existingSkus->get(strtolower($sku));
                $qty = $row['quantity'] ?? '';
                $cost = $row['unit_cost'] ?? '';

                if (!$item) {
                    $rowErrs[] = ['row' => $rowNo, 'field' => 'sku', 'message' => "SKU [{$sku}] does not exist in Item Master."];
                } else {
                    if (strtoupper((string) ($item->lifecycle_status ?? 'ACTIVE')) === 'OBSOLETE') {
                        $rowErrs[] = ['row' => $rowNo, 'field' => 'sku', 'message' => "SKU [{$sku}] is OBSOLETE and cannot receive opening stock."];
                    }
                    if (strtoupper((string) ($item->inventory_class ?? 'RAW_MATERIAL')) === 'SERVICE') {
                        $rowErrs[] = ['row' => $rowNo, 'field' => 'sku', 'message' => "SKU [{$sku}] is Non-Stock/Service and cannot hold physical inventory."];
                    }
                }
                if (!is_numeric($qty) || (float) $qty <= 0) {
                    $rowErrs[] = ['row' => $rowNo, 'field' => 'quantity', 'message' => 'quantity must be > 0.'];
                }
                if ($cost !== '' && (!is_numeric($cost) || (float) $cost < 0)) {
                    $rowErrs[] = ['row' => $rowNo, 'field' => 'unit_cost', 'message' => 'unit_cost must be >= 0.'];
                }
                if (!empty($row['expiry_date']) && strtotime((string) $row['expiry_date']) === false) {
                    $rowErrs[] = ['row' => $rowNo, 'field' => 'expiry_date', 'message' => 'Invalid expiry_date (use YYYY-MM-DD).'];
                }
                if (empty($rowErrs)) {
                    $action = 'STAGE_DRAFT';
                }
            }

            if (!empty($rowErrs)) {
                array_push($errors, ...$rowErrs);
                $previewRows[] = [
                    'row_number' => $rowNo,
                    'status' => 'ERROR',
                    'action' => 'SKIP',
                    'message' => implode('; ', array_column($rowErrs, 'message')),
                    'data' => $row,
                ];
            } else {
                if ($action === 'UPDATE') {
                    $willUpdate++;
                } else {
                    $willCreate++;
                }
                $validRows[] = $row;
                $previewRows[] = [
                    'row_number' => $rowNo,
                    'status' => 'VALID',
                    'action' => $action,
                    'message' => 'Ready to import',
                    'data' => $row,
                ];
            }
        }

        return [
            'errors' => $errors,
            'valid_rows' => $validRows,
            'preview_rows' => $previewRows,
            'will_create' => $willCreate,
            'will_update' => $willUpdate,
        ];
    }

    private function commitItems(array $rows): array
    {
        $created = 0;
        $updated = 0;

        foreach ($rows as $row) {
            $sku = trim((string) $row['sku']);
            $category = trim((string) ($row['category'] ?? 'Uncategorized')) ?: 'Uncategorized';
            $sub = trim((string) ($row['subcategory'] ?? 'Standard')) ?: 'Standard';
            $this->ensureCategoryHierarchy($category, $sub !== 'Standard' ? $sub : null);

            $existing = InventoryItem::whereRaw('LOWER(sku) = ?', [strtolower($sku)])->first();
            $attrs = [
                'sku' => $sku,
                'name' => trim((string) $row['name']),
                'category' => $category,
                'uom' => strtoupper(trim((string) ($row['uom'] ?? 'PCS'))) ?: 'PCS',
                'inventory_class' => $row['inventory_class'],
                'lifecycle_status' => $row['lifecycle_status'],
                'cost_price' => isset($row['cost_price']) && $row['cost_price'] !== '' ? round((float) $row['cost_price'], 2) : ($existing?->cost_price ?? 0),
                'selling_price' => isset($row['selling_price']) && $row['selling_price'] !== '' ? round((float) $row['selling_price'], 2) : ($existing?->selling_price ?? 0),
                'barcode' => !empty($row['barcode']) ? trim((string) $row['barcode']) : $existing?->barcode,
                'is_active' => $row['lifecycle_status'] !== 'OBSOLETE',
                'metadata' => array_merge($existing && is_array($existing->metadata) ? $existing->metadata : [], [
                    'subcategory' => $sub,
                    'supplier' => trim((string) ($row['supplier'] ?? '')),
                ]),
            ];

            if ($existing) {
                $existing->update($attrs);
                $item = $existing->fresh();
                $updated++;
            } else {
                $attrs['current_stock'] = 0;
                $item = InventoryItem::create($attrs);
                $created++;
            }

            if (!empty($row['barcode'])) {
                $barcodeVal = trim((string) $row['barcode']);
                ItemBarcode::updateOrCreate(
                    ['barcode_value' => $barcodeVal],
                    [
                        'inventory_item_id' => $item->id,
                        'barcode_type' => 'UPC',
                        'uom_code' => $item->uom,
                        'is_primary' => true,
                    ]
                );
            }
        }

        return ['created' => $created, 'updated' => $updated];
    }

    private function commitCategories(array $rows): array
    {
        $created = 0;
        $updated = 0;

        foreach ($rows as $row) {
            $name = trim((string) $row['name']);
            $parent = trim((string) ($row['parent_name'] ?? ''));

            if ($parent !== '') {
                $this->ensureCategoryHierarchy($parent, null);
            }

            $existing = InventoryCategory::whereRaw('LOWER(name) = ?', [strtolower($name)])->first();
            $attrs = [
                'name' => $name,
                'slug' => Str::slug($name),
                'parent_name' => $parent !== '' ? $parent : null,
                'level' => $parent !== '' ? 1 : 0,
                'default_valuation_method' => $row['default_valuation_method'],
                'description' => !empty($row['description']) ? trim((string) $row['description']) : null,
                'is_active' => true,
            ];

            if ($existing) {
                $existing->update($attrs);
                $updated++;
            } else {
                InventoryCategory::create($attrs);
                $created++;
            }
        }

        return ['created' => $created, 'updated' => $updated];
    }

    private function commitUoms(array $rows, string $actor): array
    {
        $created = 0;
        $updated = 0;

        foreach ($rows as $row) {
            $catCode = strtoupper(trim((string) $row['uom_category']));
            $uomCode = strtoupper(trim((string) $row['uom_code']));

            $cat = UomCategory::where('category_code', $catCode)->first();
            if (!$cat) {
                UomCategory::create([
                    'category_code' => $catCode,
                    'category_name' => ucwords(strtolower(str_replace('_', ' ', $catCode))),
                    'base_uom_code' => $uomCode,
                    'category_is_active' => true,
                    'category_created_by' => $actor,
                    'category_updated_by' => $actor,
                ]);
            }

            $existing = UnitOfMeasure::whereRaw('LOWER(uom_code) = ?', [strtolower($uomCode)])->first();
            $attrs = [
                'uom_code' => $uomCode,
                'uom_name' => trim((string) $row['uom_name']),
                'uom_category' => $catCode,
                'uom_type' => strtoupper(trim((string) ($row['uom_type'] ?? 'LARGER'))) ?: 'LARGER',
                'base_ratio' => round((float) $row['base_ratio'], 6),
                'is_base_unit' => in_array(strtolower((string) ($row['is_base_unit'] ?? '0')), ['1', 'true', 'yes'], true),
                'rounding_precision' => 0.0001,
                'uom_is_active' => true,
                'uom_updated_by' => $actor,
            ];

            if ($existing) {
                $existing->update($attrs);
                $updated++;
            } else {
                $attrs['uom_created_by'] = $actor;
                UnitOfMeasure::create($attrs);
                $created++;
            }
        }

        return ['created' => $created, 'updated' => $updated];
    }

    private function commitWarehousesAndBins(array $rows, ?int $companyId, ?int $branchId, string $actor): array
    {
        $created = 0;
        $updated = 0;

        foreach ($rows as $row) {
            $whCode = strtoupper(trim((string) $row['warehouse_code']));
            $warehouse = Warehouse::whereRaw('LOWER(warehouse_code) = ?', [strtolower($whCode)])->first();

            if ($warehouse) {
                if (!empty($row['warehouse_name'])) {
                    $warehouse->update([
                        'warehouse_name' => trim((string) $row['warehouse_name']),
                        'warehouse_type' => strtoupper(trim((string) ($row['warehouse_type'] ?? $warehouse->warehouse_type))),
                        'warehouse_updated_by' => $actor,
                    ]);
                }
                $updated++;
            } else {
                $warehouse = Warehouse::create([
                    'warehouse_id' => (string) Str::uuid(),
                    'warehouse_code' => $whCode,
                    'warehouse_name' => trim((string) $row['warehouse_name']),
                    'warehouse_type' => strtoupper(trim((string) ($row['warehouse_type'] ?? 'CENTRAL'))) ?: 'CENTRAL',
                    'company_id' => $companyId,
                    'branch_id' => $branchId,
                    'warehouse_country_code' => 'PH',
                    'is_temperature_controlled' => false,
                    'is_transit_warehouse' => strtoupper((string) ($row['warehouse_type'] ?? '')) === 'TRANSIT',
                    'is_default' => false,
                    'warehouse_is_active' => true,
                    'warehouse_created_by' => $actor,
                    'warehouse_updated_by' => $actor,
                ]);
                $created++;
            }

            $locCode = trim((string) ($row['location_code'] ?? ''));
            if ($locCode !== '') {
                $isQuarantine = in_array(strtolower((string) ($row['is_quarantine'] ?? '0')), ['1', 'true', 'yes'], true);
                $loc = WarehouseLocation::where('warehouse_id', $warehouse->warehouse_id)
                    ->whereRaw('LOWER(location_code) = ?', [strtolower($locCode)])
                    ->first();

                $locAttrs = [
                    'warehouse_id' => $warehouse->warehouse_id,
                    'location_code' => $locCode,
                    'location_name' => trim((string) ($row['location_name'] ?? $locCode)),
                    'zone' => trim((string) ($row['zone'] ?? '')),
                    'aisle' => trim((string) ($row['aisle'] ?? '')),
                    'rack' => trim((string) ($row['rack'] ?? '')),
                    'shelf' => trim((string) ($row['shelf'] ?? '')),
                    'bin' => trim((string) ($row['bin'] ?? '')),
                    'location_type' => $isQuarantine ? 'QUARANTINE' : 'INTERNAL',
                    'location_kind' => 'BIN',
                    'area_type' => $isQuarantine ? 'QC_HOLD' : 'STORAGE',
                    'behavior' => $isQuarantine ? 'QUARANTINE' : 'STORAGE',
                    'is_pickable' => !$isQuarantine,
                    'is_receipt_allowed' => true,
                    'is_quarantine' => $isQuarantine,
                    'is_default' => false,
                    'location_is_active' => true,
                    'location_updated_by' => $actor,
                ];

                if ($loc) {
                    $loc->update($locAttrs);
                } else {
                    $locAttrs['location_id'] = (string) Str::uuid();
                    $locAttrs['location_created_by'] = $actor;
                    WarehouseLocation::create($locAttrs);
                }
            }
        }

        return ['created' => $created, 'updated' => $updated];
    }

    private function commitBoms(array $rows, string $actor): array
    {
        $created = 0;
        $updated = 0;
        $grouped = [];

        foreach ($rows as $row) {
            $grouped[strtoupper(trim((string) $row['bom_code']))][] = $row;
        }

        foreach ($grouped as $bomCode => $lines) {
            $first = $lines[0];
            $finItem = InventoryItem::whereRaw('LOWER(sku) = ?', [strtolower(trim((string) $first['finished_sku']))])->firstOrFail();

            $yieldQty = max(0.01, (float) ($first['yield_quantity'] ?: 1));
            $labor = max(0.0, (float) ($first['labor_cost'] ?: 0));
            $overhead = max(0.0, (float) ($first['overhead_cost'] ?: 0));

            $rawTotal = 0.0;
            $preparedLines = [];

            foreach ($lines as $l) {
                $compItem = InventoryItem::whereRaw('LOWER(sku) = ?', [strtolower(trim((string) $l['component_sku']))])->firstOrFail();
                $compQty = round((float) $l['component_qty'], 4);
                $wastePct = max(0.0, (float) ($l['waste_percentage'] ?: 0));
                $unitCost = (float) $compItem->cost_price;
                $lineTotal = round($compQty * (1 + ($wastePct / 100)) * $unitCost, 2);
                $rawTotal = round($rawTotal + $lineTotal, 2);

                $preparedLines[] = [
                    'raw_item_id' => $compItem->id,
                    'sku' => $compItem->sku,
                    'raw_item_name' => $compItem->name,
                    'uom' => strtoupper(trim((string) ($l['component_uom'] ?: $compItem->uom))),
                    'quantity' => $compQty,
                    'unit_cost' => round($unitCost, 2),
                    'total_cost' => $lineTotal,
                    'waste_percentage' => round($wastePct, 2),
                ];
            }

            $totalCost = round($rawTotal + $labor + $overhead, 2);
            $unitCost = round($totalCost / $yieldQty, 2);
            $sellPrice = (float) $finItem->selling_price;
            $marginPct = $sellPrice > 0 ? round((($sellPrice - $unitCost) / $sellPrice) * 100, 2) : 0.0;

            $existing = BillOfMaterials::where('bom_code', $bomCode)->first();
            $attrs = [
                'bom_code' => $bomCode,
                'finished_item_id' => $finItem->id,
                'sku' => $finItem->sku,
                'item_name' => $finItem->name,
                'category' => $finItem->category ?? 'Uncategorized',
                'uom' => $finItem->uom ?? 'PCS',
                'yield_quantity' => $yieldQty,
                'labor_cost' => $labor,
                'overhead_cost' => $overhead,
                'total_raw_cost' => $rawTotal,
                'total_cost' => $totalCost,
                'unit_cost' => $unitCost,
                'selling_price' => $sellPrice,
                'margin_percentage' => $marginPct,
                'prep_time_minutes' => 0,
                'shelf_life_days' => 0,
                'is_active' => true,
                'explode_on_sale' => false,
                'has_uom_warning' => false,
                'created_by' => $actor,
            ];

            if ($existing) {
                $existing->update($attrs);
                $existing->items()->delete();
                $bom = $existing;
                $updated++;
            } else {
                $bom = BillOfMaterials::create($attrs);
                $created++;
            }

            foreach ($preparedLines as $lineData) {
                $lineData['bill_of_materials_id'] = $bom->id;
                BillOfMaterialsItem::create($lineData);
            }
        }

        return ['created' => $created, 'updated' => $updated];
    }

    private function commitVendorPriceLists(array $rows): array
    {
        $created = 0;
        $updated = 0;

        foreach ($rows as $row) {
            $vCode = strtoupper(trim((string) $row['vendor_code']));
            $vName = trim((string) ($row['vendor_name'] ?? '')) ?: $vCode;

            $vendor = ProcurementVendor::whereRaw('LOWER(vendor_code) = ?', [strtolower($vCode)])->first();
            if (!$vendor) {
                $vendor = ProcurementVendor::create([
                    'vendor_code' => $vCode,
                    'legal_name' => $vName,
                    'trade_name' => $vName,
                    'category' => 'General Supplier',
                    'payment_terms' => 'Net 30',
                    'sourcing_channel' => 'Direct',
                    'is_active' => true,
                ]);
            }

            $item = InventoryItem::whereRaw('LOWER(sku) = ?', [strtolower(trim((string) $row['sku']))])->firstOrFail();
            $uom = strtoupper(trim((string) ($row['uom'] ?? $item->uom ?? 'PCS'))) ?: 'PCS';

            $existing = VendorPriceList::where('vendor_code', $vCode)
                ->where('sku', $item->sku)
                ->where('uom', $uom)
                ->first();

            $attrs = [
                'vendor_id' => $vendor->id,
                'vendor_code' => $vendor->vendor_code,
                'vendor_name' => $vendor->legal_name,
                'inventory_item_id' => $item->id,
                'sku' => $item->sku,
                'uom' => $uom,
                'unit_price' => round((float) $row['unit_price'], 4),
                'currency_code' => strtoupper(trim((string) ($row['currency_code'] ?? 'PHP'))) ?: 'PHP',
                'moq' => isset($row['moq']) && $row['moq'] !== '' ? max(0.0001, (float) $row['moq']) : 1,
                'lead_time_days' => isset($row['lead_time_days']) && $row['lead_time_days'] !== '' ? max(0, (int) $row['lead_time_days']) : 3,
                'rank_priority' => isset($row['rank_priority']) && $row['rank_priority'] !== '' ? max(1, (int) $row['rank_priority']) : 1,
                'effective_from' => !empty($row['effective_from']) ? (string) $row['effective_from'] : null,
                'effective_to' => !empty($row['effective_to']) ? (string) $row['effective_to'] : null,
                'is_active' => true,
            ];

            if ($existing) {
                $existing->update($attrs);
                $updated++;
            } else {
                VendorPriceList::create($attrs);
                $created++;
            }
        }

        return ['created' => $created, 'updated' => $updated];
    }

    private function commitOpeningStock(array $rows, ?int $companyId, ?int $branchId, string $actor, array $options): array
    {
        $warehouseId = $options['warehouse_id'] ?? null;
        if (empty($warehouseId) && !empty($rows[0]['warehouse_code'])) {
            $wh = Warehouse::whereRaw('LOWER(warehouse_code) = ?', [strtolower(trim((string) $rows[0]['warehouse_code']))])->first();
            $warehouseId = $wh?->warehouse_id;
        }

        $stagedLines = [];
        foreach ($rows as $row) {
            $item = InventoryItem::whereRaw('LOWER(sku) = ?', [strtolower(trim((string) $row['sku']))])->firstOrFail();
            $lineWarehouse = null;
            if (!empty($row['warehouse_code'])) {
                $lineWarehouse = Warehouse::whereRaw('LOWER(warehouse_code) = ?', [strtolower(trim((string) $row['warehouse_code']))])->first();
            }

            $stagedLines[] = [
                'inventory_item_id' => $item->id,
                'sku' => $item->sku,
                'warehouse_id' => $lineWarehouse?->warehouse_id ?? $warehouseId,
                'location_code' => !empty($row['location_code']) ? trim((string) $row['location_code']) : null,
                'batch_lot_no' => !empty($row['lot_number']) ? trim((string) $row['lot_number']) : null,
                'serial_no' => !empty($row['serial_no']) ? trim((string) $row['serial_no']) : null,
                'expiry_date' => !empty($row['expiry_date']) ? trim((string) $row['expiry_date']) : null,
                'uom' => !empty($row['uom']) ? strtoupper(trim((string) $row['uom'])) : $item->uom,
                'quantity' => (float) $row['quantity'],
                'unit_cost' => isset($row['unit_cost']) && $row['unit_cost'] !== '' ? (float) $row['unit_cost'] : (float) $item->cost_price,
                'notes' => !empty($row['notes']) ? trim((string) $row['notes']) : null,
            ];
        }

        $batch = $this->openingStockService->saveDraftBatch([
            'warehouse_id' => $warehouseId,
            'cutover_date' => $options['cutover_date'] ?? now()->toDateString(),
            'offset_gl_account_id' => $options['offset_gl_account_id'] ?? null,
            'notes' => $options['notes'] ?? 'CSV Opening Stock Cutover Import',
            'lines' => $stagedLines,
        ], $companyId, $branchId, $actor);

        return [
            'created' => count($stagedLines),
            'updated' => 0,
            'staged_batch' => $batch,
        ];
    }

    private function normalizeInventoryClass(string $raw): ?string
    {
        $val = strtoupper(trim($raw));
        if ($val === '' || $val === 'RAW') {
            return 'RAW_MATERIAL';
        }
        if (in_array($val, ['NON_STOCK', 'NON_STOCK_SERVICE', 'SERVICE'], true)) {
            return 'SERVICE';
        }
        return in_array($val, ItemLifecycleService::CLASSES, true) ? $val : null;
    }

    private function ensureCategoryHierarchy(string $parentName, ?string $childName): void
    {
        $parent = InventoryCategory::whereRaw('LOWER(name) = ?', [strtolower($parentName)])->first();
        if (!$parent) {
            InventoryCategory::create([
                'name' => $parentName,
                'slug' => Str::slug($parentName),
                'parent_name' => null,
                'level' => 0,
                'default_valuation_method' => 'WEIGHTED_AVERAGE',
                'is_active' => true,
            ]);
        }

        if ($childName !== null && $childName !== '' && strcasecmp($parentName, $childName) !== 0) {
            $child = InventoryCategory::whereRaw('LOWER(name) = ?', [strtolower($childName)])->first();
            if (!$child) {
                InventoryCategory::create([
                    'name' => $childName,
                    'slug' => Str::slug($childName),
                    'parent_name' => $parentName,
                    'level' => 1,
                    'default_valuation_method' => 'WEIGHTED_AVERAGE',
                    'is_active' => true,
                ]);
            }
        }
    }
}

