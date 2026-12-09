<?php

namespace App\Services\Zaakiy;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class AgreementPaymentQuery
{
    public function forAgreements(int $branchId, string $type, array $agreementIds): Builder
    {
        $owner = $type === 'owner' || $type === 'owner_agreement';
        $kind = $owner ? 'owner' : 'tenant';
        $agreementForeign = $kind.'_agreement_id';
        $allocationForeign = $kind.'_agreement_installment_id';
        $sourceType = $kind.'_agreement_additional_payment';
        $direction = $owner ? 'outward' : 'inward';

        return DB::table('account_transactions as transactions')
            ->leftJoin('account_transaction_allocations as allocations', function ($join) use ($branchId): void {
                $join->on('allocations.account_transaction_id', '=', 'transactions.id')->where('allocations.branch_id', $branchId);
            })
            ->leftJoin($kind.'_agreement_installments as installments', function ($join) use ($branchId, $allocationForeign): void {
                $join->on('installments.id', '=', 'allocations.'.$allocationForeign)->where('installments.branch_id', $branchId);
            })
            ->leftJoin('agreement_additional_payments as additional', function ($join) use ($branchId, $sourceType): void {
                $join->on('additional.id', '=', 'transactions.source_id')->where('transactions.source_type', $sourceType)->where('additional.branch_id', $branchId);
            })
            ->where('transactions.branch_id', $branchId)
            ->where('transactions.direction', $direction)
            ->where('transactions.status', 'posted')
            ->where(function ($query) use ($agreementIds, $agreementForeign, $sourceType): void {
                $query->whereIn('installments.'.$agreementForeign, $agreementIds)
                    ->orWhere(fn ($query) => $query->where('transactions.source_type', $sourceType)->whereIn('additional.'.$agreementForeign, $agreementIds));
            })
            ->select(['transactions.id', 'transactions.document_no', 'transactions.transaction_date', 'transactions.direction', 'transactions.payment_mode', 'transactions.amount', 'transactions.cheque_status'])
            ->addSelect('additional.category as additional_payment_category')
            ->distinct();
    }
}
