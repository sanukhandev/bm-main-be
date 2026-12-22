<?php

namespace App\Http\Resources\Api\V1;

use App\Services\AgreementLifecycleService;
use App\Support\AgreementPaymentDirection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TenantAgreementResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $financial = $request->user()?->hasPermission('accounts.view', (int) $this->branch_id) ?? false;

        return [
            'id' => $this->id,
            'branch_id' => $this->branch_id,
            'agreement_no' => $this->agreement_no,
            'file_no' => $this->file_no,
            'tenant_customer_id' => $this->tenant_customer_id,
            'tenant' => new CustomerResource($this->whenLoaded('tenant')),
            'submitted_by' => new UserResource($this->whenLoaded('submittedBy')),
            'properties' => $this->whenLoaded('properties', fn () => $this->properties->map(fn ($property) => [
                'property_id' => $property->id,
                'source_owner_agreement_id' => $property->pivot->source_owner_agreement_id,
                'room_ids' => $this->whenLoaded('leasedRooms', fn () => $this->leasedRooms->where('pivot.property_id', $property->id)->pluck('id')->values()),
                'property' => new PropertyResource($property),
            ])->values()),
            'installments' => $this->when($financial, fn () => $this->whenLoaded('installments', function () {
                $rows = $this->installments->map(function ($installment) {
                    $category = $installment->category ?: 'rent';
                    $particulars = $installment->particulars ?: $installment->notes ?: 'Installment '.$installment->installment_no.' payment';
                    $direction = AgreementPaymentDirection::resolve('tenant', $category);

                    return [
                        'id' => $installment->id, 'installment_no' => $installment->installment_no, 'due_date' => $installment->due_date?->format('Y-m-d'),
                        'amount' => $installment->amount, 'paid_amount' => $installment->paid_amount, 'balance' => number_format((float) $installment->amount - (float) $installment->paid_amount, 2, '.', ''),
                        'payment_mode' => $installment->payment_mode, 'category' => $category, 'particulars' => $particulars, 'transaction_reference' => $this->reference($category, $particulars, $direction), 'direction' => $direction, 'status' => $installment->status, 'notes' => $installment->notes, 'is_extra' => false,
                        'receipt' => $this->receiptFor($installment->allocations, $installment->status),
                        'receipts' => $this->receiptsFor($installment->allocations),
                    ];
                });

                return $this->resource->relationLoaded('additionalPayments')
                    ? $rows->concat($this->additionalPayments->map(function ($line) {
                        $category = $line->category ?: 'others';
                        $particulars = $line->particulars ?: 'Additional payment';
                        $direction = AgreementPaymentDirection::resolve('tenant', $category);

                        return [
                            'id' => 'extra-'.$line->id, 'installment_no' => 'extra-'.$line->id, 'due_date' => $line->due_date?->format('Y-m-d'), 'amount' => $line->amount, 'paid_amount' => '0.00', 'balance' => $line->amount,
                            'payment_mode' => $line->payment_mode, 'category' => $category, 'particulars' => $particulars, 'transaction_reference' => $this->reference($category, $particulars, $direction), 'direction' => $direction, 'status' => $line->status, 'notes' => $particulars.' | '.$category, 'is_extra' => true,
                            'receipt' => $this->receiptForAdditional($line),
                            'receipts' => $this->receiptsForAdditional($line),
                        ];
                    }))->values()
                    : $rows;
            })),
            'disputes' => $this->whenLoaded('disputes'),
            'additional_payments' => $this->when($financial, $this->whenLoaded('additionalPayments')),
            'start_date' => $this->start_date?->format('Y-m-d'),
            'end_date' => $this->end_date?->format('Y-m-d'),
            'total_amount' => $this->when($financial, $this->total_amount),
            'currency_code' => $this->currency_code,
            'payment_count' => $this->payment_count,
            'payment_frequency' => $this->payment_frequency,
            'payment_mode' => $this->payment_mode,
            'utilities_paid_by' => $this->utilities_paid_by,
            'electricity_water_payer' => $this->electricity_water_payer,
            'sewage_payer' => $this->sewage_payer,
            'air_conditioning' => $this->air_conditioning,
            'furnishing_status' => $this->furnishing_status,
            'cheque_type' => $this->cheque_type,
            'electricity_account_no' => $this->electricity_account_no,
            'premise_id' => $this->premise_id,
            'parking_no' => $this->parking_no,
            'purpose' => $this->purpose,
            'furniture_provided' => $this->furniture_provided,
            'terms_text' => $this->terms_text,
            'notes' => $this->notes,
            'status' => $this->status,
            'available_actions' => app(AgreementLifecycleService::class)->availableActions('tenant', $this->resource, (int) $this->branch_id),
            'printable_complete' => $this->printableComplete(),
            'renewed_from_agreement_id' => $this->renewed_from_agreement_id,
            'submitted_at' => $this->submitted_at?->toIso8601String(),
            'approved_at' => $this->approved_at?->toIso8601String(),
            'approved_by_user_id' => $this->approved_by_user_id,
            'commenced_at' => $this->commenced_at?->toIso8601String(),
            'held_at' => $this->held_at?->toIso8601String(),
            'held_by_user_id' => $this->held_by_user_id,
            'hold_reason' => $this->hold_reason,
            'expired_at' => $this->expired_at?->toIso8601String(),
            'lock_version' => $this->lock_version,
            'terminated_at' => $this->terminated_at?->toIso8601String(),
            'termination_reason' => $this->termination_reason,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }

    private function reference(?string $category, ?string $particulars, ?string $direction): string
    {
        return implode('/', [$this->tenant?->customer_code ?? 'CUSTOMER', $this->agreement_no, strtoupper($direction ?: 'inward'), strtoupper($category ?: 'rent'), $particulars ?: '[particulars unavailable]']);
    }

    private function printableComplete(): bool
    {
        return filled($this->agreement_no) && filled($this->start_date) && filled($this->end_date)
            && filled($this->total_amount) && filled($this->payment_count) && filled($this->payment_mode)
            && $this->properties->isNotEmpty() && filled($this->tenant?->display_name);
    }

    private function receiptFor($allocations, string $status): ?array
    {
        if ($status !== 'paid') {
            return null;
        }
        $transaction = $allocations->map->transaction->filter(fn ($transaction) => $transaction && $transaction->status?->value === 'posted')->sortByDesc('id')->first();

        return $transaction ? ['id' => $transaction->id, 'document_no' => $transaction->document_no, 'direction' => $transaction->direction?->value] : null;
    }

    private function receiptsFor($allocations): array
    {
        return $allocations->map->transaction
            ->filter(fn ($transaction) => $transaction && in_array($transaction->status?->value, ['posted', 'void'], true))
            ->unique('id')->sortBy('id')->map(fn ($transaction) => $this->receiptDetails($transaction))->values()->all();
    }

    private function receiptsForAdditional($line): array
    {
        $transaction = $line->accountTransaction;

        return $transaction && in_array($transaction->status?->value, ['posted', 'void'], true)
            ? [$this->receiptDetails($transaction)]
            : [];
    }

    private function receiptDetails($transaction): array
    {
        return [
            'id' => $transaction->id,
            'document_no' => $transaction->document_no,
            'direction' => $transaction->direction?->value,
            'transaction_date' => $transaction->transaction_date?->format('Y-m-d'),
            'payment_mode' => $transaction->payment_mode?->value,
            'amount' => $transaction->amount,
            'remarks' => $transaction->remarks,
            'status' => $transaction->status?->value,
            'voided_at' => $transaction->voided_at?->toIso8601String(),
            'void_reason' => $transaction->void_reason,
            'cheque_no' => $transaction->cheque_no,
            'cheque_date' => $transaction->cheque_date?->format('Y-m-d'),
            'bank_name' => $transaction->bank_name,
            'bank_reference' => $transaction->bank_reference,
            'transfer_date' => $transaction->transfer_date?->format('Y-m-d'),
        ];
    }

    private function receiptForAdditional($line): ?array
    {
        $transaction = $line->status === 'paid' ? $line->accountTransaction : null;

        return $transaction && $transaction->status?->value === 'posted'
            ? ['id' => $transaction->id, 'document_no' => $transaction->document_no, 'direction' => $transaction->direction?->value]
            : null;
    }
}
