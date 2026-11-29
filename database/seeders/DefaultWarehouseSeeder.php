<?php

namespace Database\Seeders;

use App\Models\Branch;
use App\Services\InventoryWarehouseService;
use Illuminate\Database\Seeder;

class DefaultWarehouseSeeder extends Seeder
{
    /**
     * Ensure every active Branch has its default Warehouse, Physical Stock,
     * Virtual Stock, and default Stock Movement Routes.
     */
    public function run(): void
    {
        /** @var InventoryWarehouseService $service */
        $service = app(InventoryWarehouseService::class);

        foreach (Branch::active()->get() as $branch) {
            $service->ensureDefaultWarehouseForBranch($branch);
        }
    }
}

