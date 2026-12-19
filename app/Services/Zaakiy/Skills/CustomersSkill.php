<?php

namespace App\Services\Zaakiy\Skills;

use App\Models\User;
use App\Services\Zaakiy\ZaakiySkill;
use App\Support\Branch\BranchContext;

class CustomersSkill implements ZaakiySkill
{
    public function __construct(private readonly CustomerCountsSkill $counts) {}

    public function matches(string $message): bool
    {
        return preg_match('/owner|owners|tenant|tenants|customer|customers/i', $message) === 1;
    }

    public function run(string $message, User $user, BranchContext $branch): array
    {
        if (! $user->hasPermission('customers.manage', $branch->id())) {
            return ['skill' => 'customers', 'data' => ['error' => 'Customer access requires customers.manage permission.']];
        }

        $branchId = $branch->branch()->id;
        $route = match (true) {
            preg_match('/tenant/i', $message) === 1 => ['label' => 'Open Tenants', 'url' => '/app/customers/tenants'],
            preg_match('/owner/i', $message) === 1 => ['label' => 'Open Owners', 'url' => '/app/customers/owners'],
            preg_match('/vendor/i', $message) === 1 => ['label' => 'Open Vendors', 'url' => '/app/customers/vendors'],
            default => ['label' => 'Open Customers', 'url' => '/app/customers'],
        };

        return ['skill' => 'customers', 'data' => $this->counts->metricsForBranch($branchId), 'navigation' => $route];
    }
}
