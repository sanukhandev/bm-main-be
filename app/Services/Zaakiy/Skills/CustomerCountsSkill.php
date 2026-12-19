<?php

namespace App\Services\Zaakiy\Skills;

use App\Services\Zaakiy\DTOs\ZaakiySkillResult;
use App\Services\Zaakiy\IntentFrame;
use App\Services\Zaakiy\ZaakiyExecutionContext;
use App\Services\Zaakiy\ZaakiyReadSkill;
use Illuminate\Support\Facades\DB;

final class CustomerCountsSkill implements ZaakiyReadSkill
{
    public function supports(IntentFrame $intent): bool
    {
        return $intent->intent === 'customer_count';
    }

    public function execute(ZaakiyExecutionContext $context): ZaakiySkillResult
    {
        if (! $context->can('customers.manage')) {
            return new ZaakiySkillResult(
                intent: 'customer_count',
                warnings: [['code' => 'FORBIDDEN', 'message' => 'Customer access requires customers.manage permission.']],
            );
        }

        return new ZaakiySkillResult(
            intent: 'customer_count',
            subject: 'customers',
            summaryMetrics: $this->metricsForBranch($context->branchId()),
            navigation: [[
                'label' => 'Open Customers',
                'route' => '/app/customers',
            ]],
            meta: ['count_semantics' => 'Total is distinct, non-deleted customers in the active branch, regardless of status. Role counts include non-deleted customers assigned that role in the active branch.'],
        );
    }

    public function metricsForBranch(int $branchId): array
    {
        $customers = DB::table('customers')
            ->where('branch_id', $branchId)
            ->whereNull('deleted_at');

        $counts = $customers->selectRaw("COUNT(*) as total, COUNT(CASE WHEN status = 'active' THEN 1 END) as active")->first();
        $roles = DB::table('customer_role_assignments as roles')
            ->join('customers', function ($join) use ($branchId): void {
                $join->on('customers.id', '=', 'roles.customer_id')
                    ->where('customers.branch_id', '=', $branchId);
            })
            ->where('roles.branch_id', $branchId)
            ->whereNull('customers.deleted_at')
            ->select('roles.role')
            ->selectRaw('COUNT(DISTINCT customers.id) as total')
            ->selectRaw("COUNT(DISTINCT CASE WHEN customers.status = 'active' THEN customers.id END) as active")
            ->groupBy('roles.role')
            ->get()
            ->keyBy('role');

        $roleCounts = [];
        foreach (['owner', 'tenant', 'vendor'] as $role) {
            $roleCounts[$role.'s'] = (int) ($roles->get($role)->total ?? 0);
            $roleCounts['active_'.$role.'s'] = (int) ($roles->get($role)->active ?? 0);
        }

        return [
            'total_customers' => (int) $counts->total,
            'active_customers' => (int) $counts->active,
            ...$roleCounts,
        ];
    }
}
