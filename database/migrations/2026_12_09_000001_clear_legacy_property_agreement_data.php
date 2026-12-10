<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function (): void {
            $propertyWorkOrderIds = DB::table('work_orders')
                ->select('id')
                ->whereIn('property_id', DB::table('properties')->select('id'));
            $workOrderPaymentIds = DB::table('work_order_payments')
                ->select('id')
                ->whereIn('work_order_id', $propertyWorkOrderIds);
            $agreementAdditionalPaymentIds = DB::table('agreement_additional_payments')->select('id');
            $ownerInstallmentIds = DB::table('owner_agreement_installments')->select('id');
            $tenantInstallmentIds = DB::table('tenant_agreement_installments')->select('id');
            $ownerAgreementIds = DB::table('owner_agreements')->select('id');
            $tenantAgreementIds = DB::table('tenant_agreements')->select('id');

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
                });
            $allocatedAgreementTransactionIds = DB::table('account_transaction_allocations')
                ->select('account_transaction_id')
                ->where(fn ($query) => $query->whereIn('owner_agreement_installment_id', $ownerInstallmentIds)
                    ->orWhereIn('tenant_agreement_installment_id', $tenantInstallmentIds));
            $workOrderPaymentTransactionIds = DB::table('account_transactions')
                ->select('id')
                ->where('source_type', 'work_order_payment')
                ->whereIn('source_id', $workOrderPaymentIds);
            $paymentTransactionIds = DB::table('account_transactions')
                ->select('id')
                ->where(fn ($query) => $query->whereIn('id', $agreementPaymentTransactionIds)
                    ->orWhereIn('id', $allocatedAgreementTransactionIds)
                    ->orWhereIn('id', $workOrderPaymentTransactionIds));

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
