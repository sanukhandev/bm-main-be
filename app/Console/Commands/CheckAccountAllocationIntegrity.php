<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class CheckAccountAllocationIntegrity extends Command
{
    protected $signature = 'accounts:check-allocation-integrity';

    protected $description = 'Report financial allocation rows that block safe database constraints';

    public function handle(): int
    {
        $invalidTargets = DB::table('account_transaction_allocations')
            ->where(fn ($query) => $query->where(fn ($query) => $query->whereNull('owner_agreement_installment_id')->whereNull('tenant_agreement_installment_id'))
                ->orWhere(fn ($query) => $query->whereNotNull('owner_agreement_installment_id')->whereNotNull('tenant_agreement_installment_id')))
            ->count();

        $nonPositiveAmounts = DB::table('account_transaction_allocations')->where('amount', '<=', 0)->count();

        $invalidRelationships = DB::table('account_transaction_allocations as allocation')
            ->leftJoin('account_transactions as account_tx', 'account_tx.id', '=', 'allocation.account_transaction_id')
            ->leftJoin('owner_agreement_installments as owner_installment', 'owner_installment.id', '=', 'allocation.owner_agreement_installment_id')
            ->leftJoin('owner_agreements as owner_agreement', 'owner_agreement.id', '=', 'owner_installment.owner_agreement_id')
            ->leftJoin('tenant_agreement_installments as tenant_installment', 'tenant_installment.id', '=', 'allocation.tenant_agreement_installment_id')
            ->leftJoin('tenant_agreements as tenant_agreement', 'tenant_agreement.id', '=', 'tenant_installment.tenant_agreement_id')
            ->where(fn ($query) => $query->whereNull('account_tx.id')
                ->orWhereColumn('allocation.branch_id', '<>', 'account_tx.branch_id')
                ->orWhere(fn ($query) => $query->whereNotNull('allocation.owner_agreement_installment_id')
                    ->where(fn ($query) => $query->whereNull('owner_installment.id')
                        ->orWhereColumn('allocation.branch_id', '<>', 'owner_installment.branch_id')
                        ->orWhereNull('owner_agreement.id')
                        ->orWhereColumn('allocation.branch_id', '<>', 'owner_agreement.branch_id')
                        ->orWhere('account_tx.source_type', '<>', 'owner_agreement')
                        ->orWhereNull('account_tx.source_id')
                        ->orWhereColumn('account_tx.source_id', '<>', 'owner_installment.owner_agreement_id')))
                ->orWhere(fn ($query) => $query->whereNotNull('allocation.tenant_agreement_installment_id')
                    ->where(fn ($query) => $query->whereNull('tenant_installment.id')
                        ->orWhereColumn('allocation.branch_id', '<>', 'tenant_installment.branch_id')
                        ->orWhereNull('tenant_agreement.id')
                        ->orWhereColumn('allocation.branch_id', '<>', 'tenant_agreement.branch_id')
                        ->orWhere('account_tx.source_type', '<>', 'tenant_agreement')
                        ->orWhereNull('account_tx.source_id')
                        ->orWhereColumn('account_tx.source_id', '<>', 'tenant_installment.tenant_agreement_id'))))
            ->count();

        $allocationTotals = DB::table('account_transaction_allocations')
            ->select('account_transaction_id')
            ->selectRaw('SUM(amount) AS allocated_amount')
            ->groupBy('account_transaction_id');
        $unreconciledTransactions = DB::table('account_transactions as account_tx')
            ->joinSub($allocationTotals, 'allocation_totals', 'allocation_totals.account_transaction_id', '=', 'account_tx.id')
            ->whereIn('account_tx.source_type', ['owner_agreement', 'tenant_agreement'])
            ->whereIn('account_tx.status', ['posted', 'void'])
            ->whereColumn('account_tx.amount', '<>', 'allocation_totals.allocated_amount')
            ->count();

        $agreementPaymentsWithoutAllocations = DB::table('account_transactions as account_tx')
            ->whereIn('account_tx.source_type', ['owner_agreement', 'tenant_agreement'])
            ->where('account_tx.status', 'posted')
            ->whereNotExists(fn ($query) => $query->selectRaw('1')
                ->from('account_transaction_allocations as allocation')
                ->whereColumn('allocation.account_transaction_id', 'account_tx.id'))
            ->count();

        $checks = [
            'Allocation has exactly one installment target' => $invalidTargets,
            'Allocation amount is positive' => $nonPositiveAmounts,
            'Allocation relationships exist and match branch' => $invalidRelationships,
            'Agreement transaction total matches allocations' => $unreconciledTransactions,
            'Posted agreement transaction has allocations' => $agreementPaymentsWithoutAllocations,
        ];

        $this->table(['Integrity check', 'Invalid rows'], collect($checks)->map(fn (int $count, string $check) => [$check, $count])->values()->all());

        return array_sum($checks) > 0 ? self::FAILURE : self::SUCCESS;
    }
}
