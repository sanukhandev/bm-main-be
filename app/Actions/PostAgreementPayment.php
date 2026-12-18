<?php

namespace App\Actions;

use App\Exceptions\ApiException;
use App\Models\AccountTransaction;
use App\Models\AccountTransactionAllocation;
use App\Models\Branch;
use App\Services\AuditService;
use App\Services\DocumentNumberGenerator;
use App\Services\PaymentModeDetails;
use App\Support\AgreementPaymentDirection;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class PostAgreementPayment
{
    public function __construct(private readonly DocumentNumberGenerator $numbers) {}

    public function execute(string $type, int $agreementId, Branch $branch, array $data, int $userId, ?string $idempotencyKey): AccountTransaction
    {
        try {
            $defaultDirection = AgreementPaymentDirection::defaultFor($type);
        } catch (InvalidArgumentException) {
            throw new ApiException('INVALID_AGREEMENT_TYPE', 'Unsupported agreement payment type.', 422);
        }

        return DB::transaction(function () use ($type, $defaultDirection, $agreementId, $branch, $data, $userId, $idempotencyKey) {
            if ($idempotencyKey) {
                $existing = AccountTransaction::query()->where('branch_id', $branch->id)->where('idempotency_key', $idempotencyKey)->first();
                if ($existing) {
                    if ($existing->source_type !== "{$type}_agreement" || $existing->source_id !== $agreementId) {
                        throw new ApiException('IDEMPOTENCY_KEY_CONFLICT', 'This idempotency key was used for a different payment.', 409);
                    }

                    return $existing->load('allocations', 'party');
                }
            }

            $agreementTable = $type === 'owner' ? 'owner_agreements' : 'tenant_agreements';
            $agreement = DB::table($agreementTable)->where('branch_id', $branch->id)->where('id', $agreementId)->lockForUpdate()->first();
            if ($idempotencyKey && ($existing = AccountTransaction::query()->where('branch_id', $branch->id)->where('idempotency_key', $idempotencyKey)->lockForUpdate()->first())) {
                if ($existing->source_type !== "{$type}_agreement" || $existing->source_id !== $agreementId) {
                    throw new ApiException('IDEMPOTENCY_KEY_CONFLICT', 'This idempotency key was used for a different payment.', 409);
                }

                return $existing->load('allocations', 'party');
            }
            if (! $agreement || ! in_array($agreement->status, ['approved', 'commenced'], true)) {
                throw new ApiException('AGREEMENT_NOT_PAYABLE', 'The agreement is not payable.', 422);
            }

            $installmentTable = $type === 'owner' ? 'owner_agreement_installments' : 'tenant_agreement_installments';
            $installmentKey = $type === 'owner' ? 'owner_agreement_id' : 'tenant_agreement_id';
            $installments = DB::table($installmentTable)->where('branch_id', $branch->id)->where($installmentKey, $agreementId)->whereIn('status', ['pending', 'partially_paid', 'defaulted'])
                ->when($data['installment_id'] ?? null, fn ($query, $installmentId) => $query->where('id', $installmentId))
                ->orderBy('installment_no')->lockForUpdate()->get();
            if ($installments->isEmpty() && ! empty($data['installment_id'])) {
                $exists = DB::table($installmentTable)->where('branch_id', $branch->id)->where($installmentKey, $agreementId)->where('id', $data['installment_id'])->exists();
                if ($exists) {
                    throw new ApiException('PAYMENT_ALREADY_POSTED', 'This installment has no outstanding balance.', 422);
                }
            }

            if (! empty($data['installment_id'])) {
                $direction = AgreementPaymentDirection::resolve($type, $installments->first()?->category ?? null);
            } else {
                $direction = $defaultDirection;
                $installments = $installments
                    ->filter(fn ($row) => AgreementPaymentDirection::resolve($type, $row->category ?? null) === $direction)
                    ->values();
            }

            $amountCents = Money::toCents($data['amount']);
            $outstandingCents = $installments->sum(fn ($row) => Money::toCents((string) $row->amount) - Money::toCents((string) $row->paid_amount));
            if ($amountCents < 1) {
                throw new ApiException('INVALID_PAYMENT_AMOUNT', 'Payment amount must be greater than zero.', 422);
            }
            if ($amountCents > $outstandingCents) {
                throw new ApiException('PAYMENT_EXCEEDS_OUTSTANDING', 'Payment exceeds the outstanding agreement balance.', 422);
            }

            $documentType = $direction === 'outward' ? 'OUTWARD_RECEIPT' : 'INWARD_RECEIPT';
            $partyId = $type === 'owner' ? $agreement->owner_customer_id : $agreement->tenant_customer_id;
            $paymentSequence = ((int) DB::table('account_transactions')->where('branch_id', $branch->id)->where('source_type', "{$type}_agreement")->where('source_id', $agreementId)->lockForUpdate()->max('payment_sequence')) + 1;
            $details = PaymentModeDetails::normalize($data, $paymentSequence);
            $transaction = AccountTransaction::query()->forceCreate([
                'branch_id' => $branch->id,
                'document_no' => $this->numbers->next($branch, $documentType, (int) CarbonImmutable::parse($data['payment_date'], $branch->timezone)->format('Y')),
                'direction' => $direction,
                'transaction_date' => $data['payment_date'],
                'payment_mode' => $details['payment_mode'],
                'amount' => Money::formatCents($amountCents),
                'party_customer_id' => $partyId,
                'source_type' => "{$type}_agreement",
                'source_id' => $agreementId,
                'payment_sequence' => $paymentSequence,
                'remarks' => $details['remarks'],
                'cheque_no' => $details['cheque_no'] ?? null,
                'cheque_date' => $details['cheque_date'] ?? null,
                'bank_name' => $details['bank_name'] ?? null,
                'bank_reference' => $details['bank_reference'] ?? null,
                'transfer_date' => $details['transfer_date'] ?? null,
                'status' => 'posted',
                'created_by' => $userId,
                'posted_by' => $userId,
                'posted_at' => now(),
                'idempotency_key' => $idempotencyKey,
            ]);

            $remaining = $amountCents;
            foreach ($installments as $installment) {
                if ($remaining === 0) {
                    break;
                }
                $balance = Money::toCents((string) $installment->amount) - Money::toCents((string) $installment->paid_amount);
                $allocated = min($remaining, $balance);
                DB::table($installmentTable)->where('branch_id', $branch->id)->where($installmentKey, $agreementId)->where('id', $installment->id)->update([
                    'paid_amount' => Money::formatCents(Money::toCents((string) $installment->paid_amount) + $allocated),
                    'status' => $allocated === $balance ? 'paid' : 'partially_paid',
                    'updated_at' => now(),
                ]);
                AccountTransactionAllocation::query()->create([
                    'branch_id' => $branch->id,
                    'account_transaction_id' => $transaction->id,
                    $type === 'owner' ? 'owner_agreement_installment_id' : 'tenant_agreement_installment_id' => $installment->id,
                    'amount' => Money::formatCents($allocated),
                ]);
                $remaining -= $allocated;
            }

            app(AuditService::class)->record('accounts.transaction_posted', $transaction, null, null, ['transaction_id' => $transaction->id, 'document_number' => $transaction->document_no, 'direction' => $transaction->direction->value, 'amount' => $transaction->amount, 'payment_mode' => $transaction->payment_mode->value, 'source_type' => $transaction->source_type, 'source_id' => $agreementId], $branch->id, $userId);

            return $transaction->load('allocations', 'party');
        });
    }
}
