<?php

namespace App\Actions;

use App\Exceptions\ApiException;
use App\Models\AccountTransaction;
use App\Models\Branch;
use App\Services\AuditService;
use App\Services\DocumentNumberGenerator;
use App\Services\PaymentModeDetails;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class PostManualAccountTransaction
{
    public function __construct(private readonly DocumentNumberGenerator $numbers) {}

    public function execute(Branch $branch, array $data, int $userId, ?string $idempotencyKey): AccountTransaction
    {
        return DB::transaction(function () use ($branch, $data, $userId, $idempotencyKey) {
            DB::table('branches')->where('id', $branch->id)->lockForUpdate()->first();
            $existing = $idempotencyKey
                ? AccountTransaction::query()->where('branch_id', $branch->id)->where('idempotency_key', $idempotencyKey)->first()
                : null;
            if ($existing) {
                if ($existing->source_type !== 'manual' || $existing->direction->value !== $data['direction'] || Money::toCents((string) $existing->amount) !== Money::toCents((string) $data['amount'])) {
                    throw new ApiException('IDEMPOTENCY_KEY_CONFLICT', 'This idempotency key was used for a different payment.', 409);
                }

                return $existing->load('party');
            }

            $details = PaymentModeDetails::normalize($data);
            $direction = $data['direction'];
            $transaction = AccountTransaction::query()->forceCreate([
                'branch_id' => $branch->id,
                'document_no' => $this->numbers->next($branch, $direction === 'inward' ? 'INWARD_RECEIPT' : 'OUTWARD_RECEIPT', (int) CarbonImmutable::parse($data['transaction_date'], $branch->timezone)->format('Y')),
                'direction' => $direction,
                'transaction_date' => $data['transaction_date'],
                'payment_mode' => $details['payment_mode'],
                'amount' => $data['amount'],
                'party_customer_id' => $data['party_customer_id'] ?? null,
                'source_type' => 'manual',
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

            app(AuditService::class)->record('accounts.transaction_posted', $transaction, null, null, ['transaction_id' => $transaction->id, 'document_number' => $transaction->document_no, 'direction' => $direction, 'amount' => $transaction->amount, 'payment_mode' => $transaction->payment_mode->value, 'source_type' => 'manual'], $branch->id, $userId);

            return $transaction->load('party');
        });
    }
}
