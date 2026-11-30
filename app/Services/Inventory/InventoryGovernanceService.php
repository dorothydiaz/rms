<?php

declare(strict_types=1);

namespace App\Services\Inventory;

use App\Models\Inventory\InventoryUserAccessScope;
use App\Models\User;
use DomainException;

class InventoryGovernanceService
{
    public function __construct(
        protected InventoryPolicyService $policyService
    ) {
    }

    /**
     * Enforce Segregation of Duties (SoD):
     * Creator / requestor of an Inventory document cannot approve or post their own document
     * when `enforce_segregation_of_duties` is active in company Inventory Policies.
     */
    public function assertSegregationOfDuties(
        ?int $companyId,
        string $docType,
        string $docNo,
        ?string $creatorActor,
        string $approverActor
    ): void {
        $policy = $this->policyService->resolvePolicy($companyId);
        if (empty($policy['enforce_segregation_of_duties'])) {
            return;
        }

        $creator = strtolower(trim((string) $creatorActor));
        $approver = strtolower(trim($approverActor));

        if ($creator !== '' && $approver !== '' && $creator === $approver) {
            throw new DomainException(
                "Segregation of Duties Violation: [{$approverActor}] created {$docType} [{$docNo}] and cannot approve or post their own document."
            );
        }
    }

    /**
     * Enforce Branch & Warehouse Access Control (ACL):
     * Restricts users to only view, transact, approve, or post adjustments in granted branches/warehouses.
     */
    public function assertBranchWarehouseAccess(
        ?User $user,
        ?int $companyId,
        ?int $branchId,
        ?string $warehouseId = null,
        string $requiredAction = 'transact'
    ): void {
        $policy = $this->policyService->resolvePolicy($companyId, $warehouseId);
        if (empty($policy['enforce_branch_warehouse_acl'])) {
            return;
        }

        if ($user === null || $user->isSuperAdmin()) {
            return;
        }

        $actionCol = match (strtolower(trim($requiredAction))) {
            'view' => 'can_view',
            'approve' => 'can_approve',
            'post_adjustment' => 'can_post_adjustment',
            default => 'can_transact',
        };

        $scopes = InventoryUserAccessScope::query()
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->when($companyId !== null, function ($q) use ($companyId) {
                $q->where(fn ($sub) => $sub->whereNull('company_id')->orWhere('company_id', $companyId));
            })
            ->get();

        if ($scopes->isNotEmpty()) {
            $matched = $scopes->first(function (InventoryUserAccessScope $s) use ($branchId, $warehouseId, $actionCol) {
                $branchOk = $s->branch_id === null || $branchId === null || (int) $s->branch_id === (int) $branchId;
                $whOk = $s->warehouse_id === null || $warehouseId === null || strcasecmp((string) $s->warehouse_id, (string) $warehouseId) === 0;
                return $branchOk && $whOk && (bool) $s->{$actionCol};
            });

            if (!$matched) {
                $targetDesc = $branchId !== null ? "Branch #{$branchId}" : 'Target Scope';
                if ($warehouseId) {
                    $targetDesc .= " / Warehouse {$warehouseId}";
                }
                throw new DomainException(
                    "Branch / Warehouse ACL Violation: User [{$user->name}] is not authorized to [{$requiredAction}] in {$targetDesc}."
                );
            }
            return;
        }

        // Legacy fallback only for view/transact when no granular InventoryUserAccessScope rows exist yet
        if (in_array($actionCol, ['can_view', 'can_transact'], true) && $warehouseId === null && $branchId !== null) {
            $belongs = ((int) ($user->default_branch_id ?? 0) === (int) $branchId)
                || $user->branches()->where('branches.branch_id', $branchId)->exists();
            if ($belongs) {
                return;
            }
        }

        throw new DomainException(
            "Branch / Warehouse ACL Violation: User [{$user->name}] lacks [{$requiredAction}] permission for Branch #{$branchId}."
        );
    }

    public function saveAccessScope(array $payload, ?int $companyId, string $actor): InventoryUserAccessScope
    {
        $userId = (int) $payload['user_id'];
        $branchId = isset($payload['branch_id']) && $payload['branch_id'] !== '' ? (int) $payload['branch_id'] : null;
        $warehouseId = !empty($payload['warehouse_id']) ? trim((string) $payload['warehouse_id']) : null;

        $attrs = [
            'company_id' => $companyId,
            'user_id' => $userId,
            'branch_id' => $branchId,
            'warehouse_id' => $warehouseId,
            'can_view' => array_key_exists('can_view', $payload) ? (bool) $payload['can_view'] : true,
            'can_transact' => array_key_exists('can_transact', $payload) ? (bool) $payload['can_transact'] : true,
            'can_approve' => array_key_exists('can_approve', $payload) ? (bool) $payload['can_approve'] : false,
            'can_post_adjustment' => array_key_exists('can_post_adjustment', $payload) ? (bool) $payload['can_post_adjustment'] : false,
            'is_active' => array_key_exists('is_active', $payload) ? (bool) $payload['is_active'] : true,
            'granted_by' => $actor,
        ];

        if (!empty($payload['id'])) {
            $scope = InventoryUserAccessScope::findOrFail((int) $payload['id']);
            $scope->update($attrs);
            return $scope->fresh(['user', 'branch', 'warehouse']);
        }

        $existing = InventoryUserAccessScope::query()
            ->where('user_id', $userId)
            ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId), fn ($q) => $q->whereNull('branch_id'))
            ->when($warehouseId !== null, fn ($q) => $q->where('warehouse_id', $warehouseId), fn ($q) => $q->whereNull('warehouse_id'))
            ->first();

        if ($existing) {
            $existing->update($attrs);
            return $existing->fresh(['user', 'branch', 'warehouse']);
        }

        return InventoryUserAccessScope::create($attrs)->fresh(['user', 'branch', 'warehouse']);
    }
}

