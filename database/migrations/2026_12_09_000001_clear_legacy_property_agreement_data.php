<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function (): void {
            // A normal deployment must never erase business records. This
            // historical reset is safe only when its target tables are empty.
            foreach ([
                'properties', 'owner_agreements', 'tenant_agreements',
                'agreement_additional_payments', 'owner_agreement_status_history',
                'tenant_agreement_status_history', 'tenant_agreement_properties',
                'owner_agreement_properties', 'owner_agreement_installments',
                'tenant_agreement_installments',
            ] as $table) {
                if (DB::table($table)->exists()) {
                    throw new LogicException('Legacy reset blocked because business records exist. Review and back up the database before any explicit cleanup.');
                }
            }

            $propertyIds = DB::table('properties')->pluck('id')->all();
            $propertyWorkOrderIds = DB::table('work_orders')->whereIn('property_id', $propertyIds)->pluck('id')->all();
            $workOrderPaymentIds = DB::table('work_order_payments')->whereIn('work_order_id', $propertyWorkOrderIds)->pluck('id')->all();
            $agreementAdditionalPaymentIds = DB::table('agreement_additional_payments')->pluck('id')->all();
            $ownerInstallmentIds = DB::table('owner_agreement_installments')->pluck('id')->all();
            $tenantInstallmentIds = DB::table('tenant_agreement_installments')->pluck('id')->all();
            $ownerAgreementIds = DB::table('owner_agreements')->pluck('id')->all();
            $tenantAgreementIds = DB::table('tenant_agreements')->pluck('id')->all();

            $agreementPaymentTransactionIds = DB::table('account_transactions')
                ->select('id')
                ->where(function ($query) use ($ownerAgreementIds, $tenantAgreementIds, $agreementAdditionalPaymentIds): void {
                    $query->where(fn ($query) => $query->where('source_type', 'owner_agreement')->whereIn('source_id', $ownerAgreementIds))
                        ->orWhere(fn ($query) => $query->where('source_type', 'tenant_agreement')->whereIn('source_id', $tenantAgreementIds))
                        ->orWhere(fn ($query) => $query->whereIn('source_type', [
                            'agreement_additional_payment',
                            'owner_agreement_additional_payment',
                            'tenant_agreement_additional_payment',
                        ])->whereIn('source_id', $agreementAdditionalPaymentIds));
                })
                ->pluck('id')
                ->all();
            $allocatedAgreementTransactionIds = DB::table('account_transaction_allocations')
                ->where(fn ($query) => $query->whereIn('owner_agreement_installment_id', $ownerInstallmentIds)
                    ->orWhereIn('tenant_agreement_installment_id', $tenantInstallmentIds))
                ->pluck('account_transaction_id')
                ->all();
            $workOrderPaymentTransactionIds = DB::table('account_transactions')
                ->select('id')
                ->where('source_type', 'work_order_payment')
                ->whereIn('source_id', $workOrderPaymentIds)
                ->pluck('id')
                ->all();
            $paymentTransactionIds = array_values(array_unique(array_merge(
                $agreementPaymentTransactionIds,
                $allocatedAgreementTransactionIds,
                $workOrderPaymentTransactionIds,
            )));

            DB::table('account_transaction_allocations')
                ->where(fn ($query) => $query->whereIn('account_transaction_id', $paymentTransactionIds)
                    ->orWhereIn('owner_agreement_installment_id', $ownerInstallmentIds)
                    ->orWhereIn('tenant_agreement_installment_id', $tenantInstallmentIds))
                ->delete();
            DB::table('account_transactions')->whereIn('id', $paymentTransactionIds)->delete();

            DB::table('work_order_payments')->whereIn('id', $workOrderPaymentIds)->delete();
            DB::table('work_order_lines')->whereIn('work_order_id', $propertyWorkOrderIds)->delete();
            DB::table('stock_movements')
                ->where('reference_type', 'work_order')
                ->whereIn('reference_id', $propertyWorkOrderIds)
                ->delete();
            DB::table('work_orders')->whereIn('id', $propertyWorkOrderIds)->delete();

            DB::table('agreement_dispute_comments')->whereIn(
                'agreement_dispute_id',
                DB::table('agreement_disputes')->select('id')
                    ->where(fn ($query) => $query->whereIn('owner_agreement_id', $ownerAgreementIds)
                        ->orWhereIn('tenant_agreement_id', $tenantAgreementIds)),
            )->delete();
            DB::table('agreement_disputes')
                ->where(fn ($query) => $query->whereIn('owner_agreement_id', $ownerAgreementIds)
                    ->orWhereIn('tenant_agreement_id', $tenantAgreementIds))
                ->delete();
            DB::table('agreement_additional_payments')->delete();
            DB::table('owner_agreement_status_history')->delete();
            DB::table('tenant_agreement_status_history')->delete();
            DB::table('tenant_agreement_properties')->delete();
            DB::table('owner_agreement_properties')->delete();

            DB::table('owner_agreements')->update(['renewed_from_agreement_id' => null]);
            DB::table('tenant_agreements')->update(['renewed_from_agreement_id' => null]);
            DB::table('owner_agreement_installments')->delete();
            DB::table('tenant_agreement_installments')->delete();
            DB::table('owner_agreements')->delete();
            DB::table('tenant_agreements')->delete();
            DB::table('properties')->delete();
        });
    }

    public function down(): void
    {
        throw new LogicException('This data-clearing migration cannot be rolled back because deleted business records cannot be restored.');
    }
};
